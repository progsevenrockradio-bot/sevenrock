<?php

declare(strict_types=1);

namespace App\Services\ExternalPrograms;

use App\Models\ExternalProgramDelivery;
use App\Models\ExternalProgramSetting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class ExternalProgramTelegramNotifier
{
    public function resolveBotToken(): ?string
    {
        $token = trim((string) config('services.external_programs.telegram_bot_token', ''));

        return $token !== '' ? $token : null;
    }

    public function resolveAdminChatId(): ?string
    {
        $fromSetting = ExternalProgramSetting::getValue('telegram_chat_id');
        if ($fromSetting !== null && $fromSetting !== '') {
            return $fromSetting;
        }

        $fromConfig = trim((string) config('services.external_programs.telegram_chat_id', ''));

        return $fromConfig !== '' ? $fromConfig : null;
    }

    /**
     * Envía el aviso inicial por Telegram al destino administrativo confirmado.
     * Nunca usa el correo del productor como destinatario.
     * Si falla, conserva el pendiente y registra el error para mostrarlo en administración.
     *
     * @return array{ok: bool, error: ?string}
     */
    public function sendInitialAlert(ExternalProgramDelivery $delivery): array
    {
        $message = $this->formatAlertMessage($delivery, 'initial');
        $result = $this->dispatchTelegramMessage($message);

        if ($result['ok']) {
            $delivery->forceFill([
                'telegram_status' => ExternalProgramDelivery::TELEGRAM_SENT,
                'telegram_last_error' => null,
                'telegram_notified_at' => now(),
                'initial_notified_at' => $delivery->initial_notified_at ?? now(),
            ])->save();
        } else {
            $delivery->forceFill([
                'telegram_status' => ExternalProgramDelivery::TELEGRAM_FAILED,
                'telegram_last_error' => $result['error'],
            ])->save();
        }

        return $result;
    }

    /**
     * Envía un recordatorio diario o aviso de caducidad por Telegram.
     *
     * @param  'daily'|'expiry'  $type
     * @return array{ok: bool, error: ?string}
     */
    public function sendReminder(ExternalProgramDelivery $delivery, string $type = 'daily'): array
    {
        $message = $this->formatAlertMessage($delivery, $type);
        $result = $this->dispatchTelegramMessage($message);

        if ($result['ok']) {
            $updates = [
                'telegram_status' => ExternalProgramDelivery::TELEGRAM_SENT,
                'telegram_last_error' => null,
                'telegram_notified_at' => now(),
            ];

            if ($type === 'expiry') {
                $updates['expiry_alert_sent_at'] = now();
            } else {
                $updates['last_reminded_at'] = now();
                $updates['reminder_count'] = ((int) $delivery->reminder_count) + 1;
            }

            $delivery->forceFill($updates)->save();
        } else {
            $delivery->forceFill([
                'telegram_status' => ExternalProgramDelivery::TELEGRAM_FAILED,
                'telegram_last_error' => $result['error'],
            ])->save();
        }

        return $result;
    }

    /**
     * Envía un único aviso administrativo a @SevenRock_Bot cuando un productor envía
     * un episodio (o revisión) a revisión editorial. Idempotente por versión editorial.
     *
     * @return array{ok: bool, skipped?: bool, error: ?string}
     */
    public function sendConductorSubmissionAlert(
        \App\Models\RadioProgram $episode,
        \App\Models\User $submitter,
        bool $isRevision = false
    ): array {
        $version = max(1, (int) ($episode->editorial_version ?: 1));
        $meta = (array) ($episode->delivery_metadata ?? []);
        $alreadyNotifiedVersion = (int) ($meta['editorial_telegram_notified_version'] ?? 0);

        if ($alreadyNotifiedVersion >= $version) {
            return ['ok' => true, 'skipped' => true, 'error' => null];
        }

        $episode->loadMissing('masterProgram');
        $programName = e((string) ($episode->masterProgram?->nombre ?: $episode->titulo_programa ?: 'Programa'));
        $epNum = (int) ($episode->numero_episodio ?: 0);
        $title = e((string) ($episode->live_title ?: 'Sin título'));
        $producer = e((string) $submitter->name) . ' (' . e((string) $submitter->email) . ')';
        $emissionDate = $episode->fecha_emision ? $episode->fecha_emision->format('d/m/Y') : 'Sin fecha';
        $reviewUrl = route('admin.podcast-uploads.editorial.show', $episode);

        $header = $isRevision
            ? "📝 <b>Revisión de episodio enviada (v{$version})</b>"
            : "🎙️ <b>Nueva entrega de productor pendiente de revisión</b>";

        $lines = [
            $header,
            '',
            "<b>Programa:</b> {$programName}",
            "<b>Episodio:</b> #{$epNum} — {$title}",
            "<b>Fecha de emisión:</b> {$emissionDate}",
            "<b>Productor:</b> {$producer}",
            '<b>Estado:</b> Pendiente de revisión editorial (sin distribuir)',
            '',
            '🎛️ <a href="' . e($reviewUrl) . '">Abrir revisión editorial</a>',
        ];

        $result = $this->dispatchTelegramMessage(implode("\n", $lines));

        if ($result['ok']) {
            $meta['editorial_telegram_notified_version'] = $version;
            $meta['editorial_telegram_notified_at'] = now()->toIso8601String();
            $meta['editorial_telegram_last_error'] = null;
        } else {
            $meta['editorial_telegram_last_error'] = $result['error'];
        }

        $episode->forceFill(['delivery_metadata' => $meta])->saveQuietly();

        return $result;
    }

    public function formatAlertMessage(ExternalProgramDelivery $delivery, string $kind = 'initial'): string
    {
        $delivery->loadMissing('masterProgram');

        $header = match ($kind) {
            'expiry' => '⏳ <b>Caducidad próxima — Programa recibido</b>',
            'daily' => '🔔 <b>Recordatorio — Programa pendiente de descarga</b>',
            default => '📻 <b>Nuevo programa recibido</b>',
        };

        $program = e($delivery->programDisplayName());
        $sender = e($delivery->sender_email ?: ($delivery->raw_from_email ?: 'Remitente no especificado'));
        $received = e($delivery->formattedReceivedAt());
        $platform = e($delivery->platformLabel());
        $preferredLabel = $delivery->masterProgram?->preferredDeliveryPlatformLabel();
        if ($preferredLabel !== null && $delivery->masterProgram?->preferred_delivery_platform !== $delivery->platform) {
            $platform .= ' (habitual: ' . e($preferredLabel) . ')';
        }
        $expiry = e($delivery->formattedExpiresAt());
        $status = e($delivery->statusLabel());
        $url = e($delivery->delivery_url);

        $lines = [
            $header,
            '',
            "<b>Programa:</b> {$program}",
            "<b>Remitente:</b> {$sender}",
            "<b>Recibido:</b> {$received}",
            "<b>Plataforma:</b> {$platform}",
            "<b>Caducidad:</b> {$expiry}",
            "<b>Estado:</b> {$status}",
        ];

        if (filled($delivery->incident_reason)) {
            $lines[] = '<b>Observación:</b> ' . e((string) $delivery->incident_reason);
        }

        $lines[] = '';
        $lines[] = "🔗 <a href=\"{$url}\">Abrir enlace de entrega</a>";

        $adminUrl = rtrim((string) config('app.url', ''), '/') . '/admin/podcast-uploads';
        if (str_starts_with($adminUrl, 'http')) {
            $lines[] = '🎛️ <a href="' . e($adminUrl) . '">Ver en Emisiones y podcasts</a>';
        }

        return implode("\n", $lines);
    }

    /**
     * @return array{ok: bool, error: ?string}
     */
    protected function dispatchTelegramMessage(string $htmlMessage): array
    {
        $token = $this->resolveBotToken();
        $chatId = $this->resolveAdminChatId();

        if ($token === null) {
            return [
                'ok' => false,
                'error' => 'TELEGRAM_BOT_TOKEN no está configurado.',
            ];
        }

        if ($chatId === null) {
            return [
                'ok' => false,
                'error' => 'Destino administrativo de Telegram (chat_id) no configurado.',
            ];
        }

        try {
            $response = Http::timeout(10)->post("https://api.telegram.org/bot{$token}/sendMessage", [
                'chat_id' => $chatId,
                'text' => $htmlMessage,
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => true,
            ]);

            if ($response->successful() && (bool) $response->json('ok', true)) {
                return ['ok' => true, 'error' => null];
            }

            $desc = (string) ($response->json('description') ?: $response->body() ?: ('HTTP ' . $response->status()));
            $error = 'Telegram API respondió con error: ' . substr($desc, 0, 240);
            Log::warning('[ExternalProgramTelegramNotifier] ' . $error);

            return ['ok' => false, 'error' => $error];
        } catch (Throwable $e) {
            $error = 'Error de conexión con Telegram: ' . substr($e->getMessage(), 0, 240);
            Log::warning('[ExternalProgramTelegramNotifier] ' . $error);

            return ['ok' => false, 'error' => $error];
        }
    }
}

