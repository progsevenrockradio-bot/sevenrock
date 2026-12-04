<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\MasterProgram;
use App\Models\ProducerTelegramLink;
use App\Models\ProducerTelegramLinkToken;
use App\Models\ProducerTelegramNotification;
use App\Models\RadioProgram;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Gestión de vinculación privada de Telegram y notificaciones de transición
 * para productores autorizados mediante @SevenRock_Bot.
 */
class ProducerTelegramNotificationService
{
    public const BOT_USERNAME = 'SevenRock_Bot';
    public const TOKEN_TTL_MINUTES = 15;
    public const MAX_RETRY_ATTEMPTS = 3;
    public const STALE_SENDING_MINUTES = 15;

    public function resolveWebhookSecret(): string
    {
        return trim((string) config('services.external_programs.telegram_webhook_secret', ''));
    }

    public function resolveBotToken(): string
    {
        $fromConfig = trim((string) config('services.external_programs.telegram_bot_token', ''));
        if ($fromConfig !== '') {
            return $fromConfig;
        }

        return trim((string) env('TELEGRAM_BOT_TOKEN', ''));
    }

    public function resolveBotUsername(): string
    {
        $configured = trim((string) config('services.external_programs.telegram_bot_username', self::BOT_USERNAME), '@ ');

        return $configured !== '' ? $configured : self::BOT_USERNAME;
    }

    public function getLinkForUser(User $user): ?ProducerTelegramLink
    {
        if (! Schema::hasTable('producer_telegram_links')) {
            return null;
        }

        return ProducerTelegramLink::query()->where('user_id', $user->id)->first();
    }

    /**
     * Genera un enlace profundo y código de un solo uso con caducidad de 15 minutos
     * asociado exclusivamente a la cuenta autenticada del productor.
     *
     * @return array{token: string, deep_link: string, command: string, expires_at: \Illuminate\Support\Carbon}
     */
    public function createSingleUseLinkToken(User $user): array
    {
        // Invalidar tokens previos no usados del mismo productor
        ProducerTelegramLinkToken::query()
            ->where('user_id', $user->id)
            ->whereNull('used_at')
            ->update(['used_at' => now()]);

        $plainToken = Str::random(32);
        $expiresAt = now()->addMinutes(self::TOKEN_TTL_MINUTES);

        ProducerTelegramLinkToken::create([
            'user_id'    => $user->id,
            'token'      => hash('sha256', $plainToken),
            'expires_at' => $expiresAt,
        ]);

        $botUsername = $this->resolveBotUsername();
        $payload = 'link_' . $plainToken;

        return [
            'token'      => $plainToken,
            'deep_link'  => "https://t.me/{$botUsername}?start={$payload}",
            'command'    => "/start {$payload}",
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * Completa la vinculación desde el webhook cuando el productor inicia @SevenRock_Bot
     * con `/start link_<token>`.
     *
     * @return array{ok: bool, message: string, user_id?: int}
     */
    public function completeLinkFromWebhook(
        string $plainToken,
        string $chatId,
        ?string $username = null,
        ?string $fromId = null,
        string $chatType = 'private'
    ): array {
        $plainToken = trim($plainToken);
        $chatId = trim($chatId);
        $fromId = $fromId !== null ? trim($fromId) : null;

        if ($chatType !== 'private') {
            return [
                'ok'      => false,
                'reason'  => 'non_private_chat',
                'message' => 'Por seguridad, la vinculación solo se admite en una conversación privada directa con @' . $this->resolveBotUsername() . '.',
            ];
        }

        if ($plainToken === '' || $chatId === '' || ($fromId !== null && $fromId !== $chatId)) {
            return ['ok' => false, 'reason' => 'invalid_sender_or_chat', 'message' => 'Identidad de remitente o chat inválida.'];
        }

        $hashed = hash('sha256', $plainToken);

        return DB::transaction(function () use ($hashed, $chatId, $username): array {
            /** @var ProducerTelegramLinkToken|null $tokenRow */
            $tokenRow = ProducerTelegramLinkToken::query()
                ->where('token', $hashed)
                ->lockForUpdate()
                ->first();

            if (! $tokenRow || ! $tokenRow->isUsable()) {
                return [
                    'ok'      => false,
                    'reason'  => 'invalid_or_expired_token',
                    'message' => 'Este código ya fue utilizado o ha caducado. Genera un nuevo enlace desde tu sesión en el Portal de Productores.',
                ];
            }

            // No desvincular silenciosamente otra cuenta si el chat ya está asociado: exigir desvinculación explícita
            $existingOtherOwner = ProducerTelegramLink::query()
                ->where('telegram_chat_id', $chatId)
                ->where('user_id', '!=', $tokenRow->user_id)
                ->whereNull('unlinked_at')
                ->lockForUpdate()
                ->exists();

            if ($existingOtherOwner) {
                return [
                    'ok'      => false,
                    'reason'  => 'chat_already_linked',
                    'message' => 'Este chat de Telegram ya está vinculado a otra cuenta de productor. Desvincula primero la cuenta anterior desde el Portal de Productores antes de asociar una nueva.',
                ];
            }

            $tokenRow->used_at = now();
            $tokenRow->save();

            ProducerTelegramLink::query()->updateOrCreate(
                ['user_id' => $tokenRow->user_id],
                [
                    'telegram_chat_id'      => $chatId,
                    'telegram_username'     => $username ? ltrim(trim($username), '@') : null,
                    'notifications_enabled' => true,
                    'linked_at'             => now(),
                    'unlinked_at'           => null,
                ]
            );

            return [
                'ok'      => true,
                'user_id' => (int) $tokenRow->user_id,
                'message' => 'Cuenta de Seven Rock Radio vinculada correctamente. Recibirás aquí avisos privados sobre el estado de tus entregas.',
            ];
        });
    }

    public function unlink(User $user): void
    {
        ProducerTelegramLink::query()
            ->where('user_id', $user->id)
            ->update([
                'telegram_chat_id'  => null,
                'telegram_username' => null,
                'unlinked_at'       => now(),
            ]);

        ProducerTelegramLinkToken::query()
            ->where('user_id', $user->id)
            ->whereNull('used_at')
            ->update(['used_at' => now()]);
    }

    public function toggleNotifications(User $user, bool $enabled): void
    {
        $link = $this->getLinkForUser($user);
        if ($link) {
            $link->notifications_enabled = $enabled;
            $link->save();
        }
    }

    /**
     * Envía una única notificación privada por transición confirmada al productor propietario.
     *
     * @return array{sent: bool, reason: string}
     */
    public function notifyTransition(RadioProgram $episode, string $eventType): array
    {
        if (! Schema::hasTable('producer_telegram_links') || ! Schema::hasTable('producer_telegram_notifications')) {
            return ['sent' => false, 'reason' => 'tables_missing'];
        }

        if (! $this->isValidEventForEpisode($episode, $eventType)) {
            return ['sent' => false, 'reason' => 'transition_not_confirmed'];
        }

        $userId = (int) ($episode->submitted_by_user_id ?? 0);
        if ($userId <= 0) {
            return ['sent' => false, 'reason' => 'no_submitter'];
        }

        /** @var ProducerTelegramLink|null $link */
        $link = ProducerTelegramLink::query()->where('user_id', $userId)->first();
        if (! $link || ! $link->canReceiveNotifications()) {
            return ['sent' => false, 'reason' => 'not_linked_or_disabled'];
        }

        $token = $this->resolveBotToken();
        if ($token === '') {
            return ['sent' => false, 'reason' => 'missing_bot_token'];
        }

        $lockKey = "ptn:{$episode->id}:{$userId}:{$eventType}";

        try {
            return Cache::lock($lockKey, 30)->block(5, function () use ($episode, $userId, $eventType, $link, $token): array {
                $payload = $this->composeTransitionPayload($episode, $eventType);

                // Reserva atómica previa a la llamada HTTP para evitar doble envío concurrente
                $reservation = DB::transaction(function () use ($episode, $userId, $eventType, $payload): array {
                    /** @var ProducerTelegramNotification|null $existing */
                    $existing = ProducerTelegramNotification::query()
                        ->where('radio_program_id', $episode->id)
                        ->where('user_id', $userId)
                        ->where('event_type', $eventType)
                        ->lockForUpdate()
                        ->first();

                    if ($existing && in_array($existing->status, [
                        ProducerTelegramNotification::STATUS_SENT,
                        ProducerTelegramNotification::STATUS_SENDING,
                        ProducerTelegramNotification::STATUS_REQUIRES_REVIEW,
                    ], true)) {
                        return [
                            'proceed' => false,
                            'reason'  => 'already_' . $existing->status,
                            'record'  => $existing,
                        ];
                    }

                    $record = $existing ?: new ProducerTelegramNotification([
                        'radio_program_id' => $episode->id,
                        'user_id'          => $userId,
                        'event_type'       => $eventType,
                    ]);

                    $record->fill([
                        'public_url'    => $payload['public_url'],
                        'status'        => ProducerTelegramNotification::STATUS_SENDING,
                        'attempts'      => (int) ($record->attempts ?? 0) + 1,
                        'error_message' => null,
                    ]);
                    $record->save();

                    return [
                        'proceed' => true,
                        'reason'  => 'reserved',
                        'record'  => $record,
                    ];
                });

                if (! $reservation['proceed']) {
                    return ['sent' => false, 'reason' => (string) $reservation['reason']];
                }

                /** @var ProducerTelegramNotification $record */
                $record = $reservation['record'];

                try {
                    $requestBody = [
                        'chat_id'                  => $link->telegram_chat_id,
                        'text'                     => $payload['text'],
                        'parse_mode'               => 'HTML',
                        'disable_web_page_preview' => true,
                    ];
                    if (! empty($payload['reply_markup'])) {
                        $requestBody['reply_markup'] = json_encode($payload['reply_markup']);
                    }

                    $response = Http::timeout(10)->post("https://api.telegram.org/bot{$token}/sendMessage", $requestBody);
                    $body = $response->json();

                    if ($response->successful() && is_array($body) && ($body['ok'] ?? false) === true) {
                        $messageId = data_get($body, 'result.message_id');
                        $record->update([
                            'status'              => ProducerTelegramNotification::STATUS_SENT,
                            'telegram_message_id' => $messageId !== null ? (string) $messageId : null,
                            'sent_at'             => now(),
                            'error_message'       => null,
                        ]);

                        return ['sent' => true, 'reason' => 'sent'];
                    }

                    // 5xx o respuesta 2xx ilegible -> resultado incierto tras posible aceptación en Telegram
                    $isAmbiguous = $response->status() >= 500 || ($response->successful() && ! is_array($body));
                    $nextStatus = $isAmbiguous
                        ? ProducerTelegramNotification::STATUS_REQUIRES_REVIEW
                        : ProducerTelegramNotification::STATUS_FAILED;

                    $apiDesc = is_array($body) ? (string) ($body['description'] ?? '') : '';
                    $errMsg = trim('HTTP ' . $response->status() . ($apiDesc !== '' ? " - {$apiDesc}" : ''));

                    $record->update([
                        'status'        => $nextStatus,
                        'error_message' => mb_substr($errMsg, 0, 500),
                    ]);

                    return [
                        'sent'   => false,
                        'reason' => $isAmbiguous ? 'ambiguous_response' : 'telegram_rejected',
                    ];
                } catch (\Throwable $e) {
                    // Timeout / error de red tras iniciar POST -> incertidumbre: marcar requires_review, nunca reenviar a ciegas
                    $record->update([
                        'status'        => ProducerTelegramNotification::STATUS_REQUIRES_REVIEW,
                        'error_message' => mb_substr('Incertidumbre de red tras intento de envío: ' . $e->getMessage(), 0, 500),
                    ]);

                    Log::warning('ProducerTelegramNotificationService: fallo con incertidumbre enviando aviso privado.', [
                        'notification_id' => $record->id,
                        'episode_id'      => $episode->id,
                        'event_type'      => $eventType,
                        'error'           => $e->getMessage(),
                    ]);

                    return ['sent' => false, 'reason' => 'exception_requires_review'];
                }
            });
        } catch (LockTimeoutException) {
            return ['sent' => false, 'reason' => 'lock_busy'];
        }
    }

    /**
     * Marca envíos `sending` atascados (>15 min) como `requires_review` y reintenta solo los `failed` elegibles.
     *
     * @return array{stale_marked_review: int, retried: int, sent: int, failed: int}
     */
    public function retryFailedNotifications(int $limit = 20): array
    {
        if (! Schema::hasTable('producer_telegram_notifications')) {
            return ['stale_marked_review' => 0, 'retried' => 0, 'sent' => 0, 'failed' => 0];
        }

        $cutoff = now()->subMinutes(self::STALE_SENDING_MINUTES);
        $staleMarked = ProducerTelegramNotification::query()
            ->where('status', ProducerTelegramNotification::STATUS_SENDING)
            ->where('updated_at', '<=', $cutoff)
            ->update([
                'status'        => ProducerTelegramNotification::STATUS_REQUIRES_REVIEW,
                'error_message' => 'Envío interrumpido en estado sending; requiere revisión antes de reintentar.',
            ]);

        $retried = 0;
        $sent = 0;
        $failed = 0;

        $candidates = ProducerTelegramNotification::query()
            ->where('status', ProducerTelegramNotification::STATUS_FAILED)
            ->where('attempts', '<', self::MAX_RETRY_ATTEMPTS)
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($candidates as $notif) {
            $episode = RadioProgram::find($notif->radio_program_id);
            if (! $episode) {
                continue;
            }

            $retried++;
            $res = $this->notifyTransition($episode, $notif->event_type);
            if ($res['sent']) {
                $sent++;
            } else {
                $failed++;
            }
        }

        return [
            'stale_marked_review' => $staleMarked,
            'retried'             => $retried,
            'sent'                => $sent,
            'failed'              => $failed,
        ];
    }

    protected function isValidEventForEpisode(RadioProgram $episode, string $eventType): bool
    {
        return match ($eventType) {
            ProducerTelegramNotification::EVENT_DELIVERY_RECEIVED => $episode->editorial_status !== RadioProgram::EDITORIAL_STATUS_DRAFT
                && filled($episode->archivo_mp3),
            ProducerTelegramNotification::EVENT_FINAL_AUDIO_READY => $episode->isProcessedInR2(),
            ProducerTelegramNotification::EVENT_EPISODE_PUBLISHED => $episode->isApproved() && $episode->isProcessedInR2(),
            ProducerTelegramNotification::EVENT_RADIOBOSS_INCLUDED => in_array(
                (string) $episode->schedule_inclusion_status,
                ['scheduled_verified', 'scheduled_in_radioboss'],
                true
            ),
            default => false,
        };
    }

    /**
     * @return array{text: string, public_url: ?string, reply_markup: ?array<string, mixed>}
     */
    protected function composeTransitionPayload(RadioProgram $episode, string $eventType): array
    {
        $episode->loadMissing('masterProgram');
        $programName = e((string) ($episode->masterProgram?->nombre ?: $episode->titulo_programa ?: 'Tu programa'));
        $epNum = (int) ($episode->numero_episodio ?? 1);
        $epTitle = e((string) ($episode->live_title ?: "Episodio #{$epNum}"));

        if ($eventType === ProducerTelegramNotification::EVENT_DELIVERY_RECEIVED) {
            return [
                'text' => "🎙️ <b>Entrega recibida</b>\n"
                    . "Programa: <b>{$programName}</b> (Ep. #{$epNum})\n"
                    . "Título: {$epTitle}\n"
                    . "Tu archivo MP3 se ha subido correctamente y ha quedado pendiente de revisión editorial.",
                'public_url'   => null,
                'reply_markup' => null,
            ];
        }

        if ($eventType === ProducerTelegramNotification::EVENT_FINAL_AUDIO_READY) {
            return [
                'text' => "🎚️ <b>Archivo definitivo preparado</b>\n"
                    . "Programa: <b>{$programName}</b> (Ep. #{$epNum})\n"
                    . "El procesamiento técnico y almacenamiento definitivo del episodio se han completado.",
                'public_url'   => null,
                'reply_markup' => null,
            ];
        }

        if ($eventType === ProducerTelegramNotification::EVENT_EPISODE_PUBLISHED) {
            $slug = $episode->masterProgram?->publicSlug() ?: MasterProgram::normalizeStorageFolder((string) $episode->titulo_programa);
            $relative = route('public.podcasts.episode', ['programSlug' => $slug, 'episodeNumber' => $epNum], false);
            $publicUrl = 'https://sevenrockradio.com' . $relative;

            return [
                'text' => "🚀 <b>Episodio publicado</b>\n"
                    . "Programa: <b>{$programName}</b> (Ep. #{$epNum})\n"
                    . "Título: {$epTitle}\n"
                    . "La ficha pública ya está accesible y el audio se encuentra disponible para escucha.\n\n"
                    . "👉 <a href=\"{$publicUrl}\">Ver y compartir mi programa</a>\n{$publicUrl}",
                'public_url'   => $publicUrl,
                'reply_markup' => [
                    'inline_keyboard' => [
                        [
                            ['text' => 'Ver y compartir mi programa', 'url' => $publicUrl],
                        ],
                    ],
                ],
            ];
        }

        return [
            'text' => "📻 <b>Incluido en programación RadioBOSS</b>\n"
                . "Programa: <b>{$programName}</b> (Ep. #{$epNum})\n"
                . "Se ha confirmado la inclusión del episodio en la parrilla de programación de RadioBOSS.",
            'public_url'   => null,
            'reply_markup' => null,
        ];
    }
}

