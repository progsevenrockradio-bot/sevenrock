<?php

declare(strict_types=1);

namespace App\Services;

use App\Mail\ExternalNewsPublishedMail;
use App\Models\BandNewsBrief;
use App\Models\EmailSenderSource;
use App\Models\ExternalNewsNotification;
use App\Models\Post;
use App\Models\ThemeSetting;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;

/**
 * Envía una única confirmación editorial personalizada cuando un artículo o un aviso
 * breve queda realmente publicado y su URL pública es verificable y enrutable.
 */
class ExternalNewsPublicationNotifier
{
    private const BLOCKED_RECIPIENT_PATTERNS = [
        'noreply',
        'no-reply',
        'no_reply',
        'donotreply',
        'do-not-reply',
        'bounce',
        'bounces',
        'mailer-daemon',
        'postmaster',
        'unsubscribe',
        'notifications@',
    ];

    private const GENERIC_WEBMAIL_DOMAINS = [
        'gmail.com',
        'googlemail.com',
        'yahoo.com',
        'yahoo.gr',
        'yahoo.es',
        'hotmail.com',
        'outlook.com',
        'live.com',
        'icloud.com',
        'proton.me',
        'protonmail.com',
        'mailchimpapp.com',
        'brevosend.com',
        'haulix.com',
    ];

    public const MAX_RETRY_ATTEMPTS = 3;
    public const STALE_SENDING_MINUTES = 15;

    /**
     * @param array{
     *   sender_email?: ?string,
     *   contact_name?: ?string,
     *   band_name?: ?string,
     *   source?: ?EmailSenderSource,
     *   reply_to_email?: ?string,
     *   is_authenticated?: bool,
     * } $context
     * @return array{sent: bool, status: string, reason: ?string, notification_id: ?int}
     */
    public function notifyIfPublished(Post|BandNewsBrief $publishable, array $context = []): array
    {
        $settings = ThemeSetting::current();

        // 1. Verificar existencia vigente en BD, publicación real y enrutamiento público
        $freshPublishable = $publishable->fresh();
        if (! $freshPublishable) {
            return ['sent' => false, 'status' => 'not_published', 'reason' => 'La publicación ya no existe.', 'notification_id' => null];
        }

        $isBrief = $freshPublishable instanceof BandNewsBrief;
        $isActuallyPublished = $isBrief
            ? $freshPublishable->isPubliclyVisible()
            : ($freshPublishable->status === 'published'
                && (bool) $freshPublishable->is_published
                && ($freshPublishable->published_at === null || $freshPublishable->published_at->lessThanOrEqualTo(now())));

        if (! $isActuallyPublished) {
            return ['sent' => false, 'status' => 'not_published', 'reason' => 'La pieza no está publicada o aún no es accesible.', 'notification_id' => null];
        }

        $publicUrl = $isBrief
            ? route('band-news-briefs.show', ['slug' => $freshPublishable->slug])
            : $freshPublishable->url;

        if (! $this->isPublicUrlAccessible($publicUrl)) {
            return ['sent' => false, 'status' => 'invalid_url', 'reason' => 'La URL pública no es válida ni enrutable.', 'notification_id' => null];
        }

        // 2. Validar destinatario editorial y relación legítima de Reply-To
        $senderEmail = strtolower(trim((string) ($context['sender_email'] ?? ($isBrief ? $freshPublishable->sender_email : $freshPublishable->author_email))));
        $replyToEmail = strtolower(trim((string) ($context['reply_to_email'] ?? '')));
        $source = $context['source'] ?? null;
        $isAuthenticated = (bool) ($context['is_authenticated'] ?? false);

        $resolvedTarget = $this->resolveVerifiedRecipient($replyToEmail, $senderEmail, $source, $isAuthenticated);
        $candidateEmail = $resolvedTarget['email'] ?? '';
        $recipientType = $source instanceof EmailSenderSource ? 'agency' : ($candidateEmail !== '' ? 'band' : 'neutral');
        $contactName = $this->resolveCleanContactName($context['contact_name'] ?? ($isBrief ? $freshPublishable->contact_name : null));
        $bandName = $this->resolveCleanBandName($context['band_name'] ?? ($isBrief ? $freshPublishable->artist_name : null));

        $publishableType = $freshPublishable::class;
        $publishableId = (int) $freshPublishable->id;

        if ($resolvedTarget['status'] !== 'valid') {
            $storedKeyEmail = $candidateEmail !== ''
                ? $candidateEmail
                : ($replyToEmail !== '' ? $replyToEmail : ($senderEmail !== '' ? $senderEmail : 'invalid@local.invalid'));

            $record = ExternalNewsNotification::updateOrCreate(
                [
                    'publishable_type' => $publishableType,
                    'publishable_id'   => $publishableId,
                    'recipient_email'  => mb_substr($storedKeyEmail, 0, 191),
                ],
                [
                    'recipient_type' => $recipientType,
                    'contact_name'   => $contactName,
                    'band_name'      => $bandName,
                    'public_url'     => $publicUrl,
                    'status'         => $resolvedTarget['status'],
                    'failure_reason' => $resolvedTarget['reason'],
                ]
            );

            return [
                'sent'            => false,
                'status'          => $resolvedTarget['status'],
                'reason'          => $resolvedTarget['reason'],
                'notification_id' => $record->id,
            ];
        }

        // 3. Interruptor de envíos reales
        if (! (bool) ($settings->external_news_notifications_enabled ?? false)) {
            $record = ExternalNewsNotification::firstOrCreate(
                [
                    'publishable_type' => $publishableType,
                    'publishable_id'   => $publishableId,
                    'recipient_email'  => $candidateEmail,
                ],
                [
                    'recipient_type' => $recipientType,
                    'contact_name'   => $contactName,
                    'band_name'      => $bandName,
                    'public_url'     => $publicUrl,
                    'status'         => ExternalNewsNotification::STATUS_SKIPPED_DISABLED,
                    'failure_reason' => 'Notificaciones automáticas desactivadas por configuración (external_news_notifications_enabled=false).',
                ]
            );

            return [
                'sent'            => false,
                'status'          => ExternalNewsNotification::STATUS_SKIPPED_DISABLED,
                'reason'          => 'Envíos automáticos desactivados por configuración.',
                'notification_id' => $record->id,
            ];
        }

        // 4. Protección atómica anti-duplicados por publicación y contacto
        $lockKey = 'enn:' . hash('sha256', "{$publishableType}|{$publishableId}|{$candidateEmail}");

        return Cache::lock($lockKey, 20)->block(5, function () use (
            $publishableType,
            $publishableId,
            $candidateEmail,
            $recipientType,
            $contactName,
            $bandName,
            $publicUrl,
            $isBrief,
            $freshPublishable,
            $source,
            $settings
        ): array {
            $existing = ExternalNewsNotification::query()
                ->where('publishable_type', $publishableType)
                ->where('publishable_id', $publishableId)
                ->where('recipient_email', $candidateEmail)
                ->first();

            if ($existing && in_array($existing->status, [
                ExternalNewsNotification::STATUS_SENT,
                ExternalNewsNotification::STATUS_SENDING,
                ExternalNewsNotification::STATUS_REQUIRES_REVIEW,
            ], true)) {
                return [
                    'sent'            => false,
                    'status'          => 'already_notified',
                    'reason'          => 'Notificación ya enviada, en curso o retenida para revisión editorial.',
                    'notification_id' => $existing->id,
                ];
            }

            $deliveryRecipient = trim((string) ($settings->external_news_notification_test_recipient ?? ''));
            $isTestOverride = $deliveryRecipient !== '' && filter_var($deliveryRecipient, FILTER_VALIDATE_EMAIL);

            $record = $existing ?: ExternalNewsNotification::create([
                'publishable_type' => $publishableType,
                'publishable_id'   => $publishableId,
                'recipient_email'  => $candidateEmail,
                'recipient_type'   => $recipientType,
                'contact_name'     => $contactName,
                'band_name'        => $bandName,
                'public_url'       => $publicUrl,
                'status'           => ExternalNewsNotification::STATUS_SENDING,
                'attempts'         => 1,
            ]);

            if ($existing) {
                $record->update([
                    'status'         => ExternalNewsNotification::STATUS_SENDING,
                    'attempts'       => $record->attempts + 1,
                    'failure_reason' => null,
                ]);
            }

            $copy = $this->composeMessage($freshPublishable, $isBrief, $recipientType, $contactName, $bandName, $source, $publicUrl);

            // Gancho para invitación promocional a Talentos (App\Models\Talent), desactivado por defecto.
            $promoInviteBlock = null;
            $promoIncluded = false;
            if ((bool) ($settings->external_news_promo_invite_enabled ?? false)) {
                $promoInviteBlock = $this->buildApprovedTalentInviteBlock();
                $promoIncluded = $promoInviteBlock !== null;
            }

            $actualTarget = $isTestOverride ? $deliveryRecipient : $candidateEmail;

            try {
                $sentMessage = Mail::to($actualTarget)->send(new ExternalNewsPublishedMail(
                    mailSubject: ($isTestOverride ? '[PRUEBA] ' : '') . $copy['subject'],
                    greeting: $copy['greeting'],
                    bodyLine: $copy['body'],
                    publicUrl: $publicUrl,
                    ctaLabel: $copy['cta_label'],
                    isBriefNotice: $isBrief,
                    promoInviteBlock: $promoInviteBlock,
                ));

                $finalStatus = $isTestOverride
                    ? ExternalNewsNotification::STATUS_SENT_TEST
                    : ExternalNewsNotification::STATUS_SENT;

                $record->update([
                    'status'                => $finalStatus,
                    'promo_invite_included' => $promoIncluded,
                    'message_id'            => is_object($sentMessage) && method_exists($sentMessage, 'getMessageId') ? $sentMessage->getMessageId() : null,
                    'sent_at'               => $isTestOverride ? null : now(),
                    'failure_reason'        => $isTestOverride
                        ? "Envío de prueba controlado dirigido a {$deliveryRecipient}; pendiente envío real a {$candidateEmail}."
                        : null,
                ]);

                return [
                    'sent'            => true,
                    'status'          => $finalStatus,
                    'reason'          => null,
                    'notification_id' => $record->id,
                ];
            } catch (\Throwable $e) {
                // Incertidumbre post-SMTP vs fallo temprano: distinguir si el mensaje podría haberse entregado
                $msg = $e->getMessage();
                $ambiguousAfterAccept = str_contains(strtolower($msg), 'timeout') || str_contains(strtolower($msg), 'broken pipe');
                $nextStatus = $ambiguousAfterAccept
                    ? ExternalNewsNotification::STATUS_REQUIRES_REVIEW
                    : ExternalNewsNotification::STATUS_FAILED;

                $record->update([
                    'status'         => $nextStatus,
                    'failure_reason' => ($ambiguousAfterAccept ? 'Incertidumbre tras posible aceptación SMTP: ' : 'Error SMTP: ') . mb_substr($msg, 0, 220),
                ]);

                Log::warning('ExternalNewsPublicationNotifier: fallo al enviar confirmación sin afectar publicación.', [
                    'notification_id' => $record->id,
                    'status'          => $nextStatus,
                    'error'           => $msg,
                ]);

                return [
                    'sent'            => false,
                    'status'          => $nextStatus,
                    'reason'          => $record->failure_reason,
                    'notification_id' => $record->id,
                ];
            }
        });
    }

    /**
     * Reintenta notificaciones fallidas elegibles y marca estados `sending` abandonados
     * como `requires_review` para evitar duplicados tras una caída en medio de SMTP.
     *
     * @return array{stale_marked_review: int, retried: int, sent: int, failed: int}
     */
    public function retryPendingOrStaleNotifications(int $limit = 20): array
    {
        $cutoff = now()->subMinutes(self::STALE_SENDING_MINUTES);
        $staleMarked = ExternalNewsNotification::query()
            ->where('status', ExternalNewsNotification::STATUS_SENDING)
            ->where('updated_at', '<=', $cutoff)
            ->update([
                'status'         => ExternalNewsNotification::STATUS_REQUIRES_REVIEW,
                'failure_reason' => 'Envío interrumpido en estado sending; requiere revisión manual para confirmar si SMTP ya entregó el correo.',
            ]);

        $retried = 0;
        $sent = 0;
        $failed = 0;

        $pendingFailures = ExternalNewsNotification::query()
            ->where('status', ExternalNewsNotification::STATUS_FAILED)
            ->where('attempts', '<', self::MAX_RETRY_ATTEMPTS)
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($pendingFailures as $notification) {
            /** @var Post|BandNewsBrief|null $publishable */
            $publishable = match ($notification->publishable_type) {
                Post::class          => Post::find($notification->publishable_id),
                BandNewsBrief::class => BandNewsBrief::find($notification->publishable_id),
                default              => null,
            };

            if (! $publishable) {
                continue;
            }

            $retried++;
            $res = $this->notifyIfPublished($publishable, [
                'sender_email' => $notification->recipient_email,
                'contact_name' => $notification->contact_name,
                'band_name'    => $notification->band_name,
            ]);

            if ($res['sent']) {
                $sent++;
            } else {
                $failed++;
            }
        }

        return [
            'stale_marked_review' => (int) $staleMarked,
            'retried'             => $retried,
            'sent'                => $sent,
            'failed'              => $failed,
        ];
    }

    /**
     * Valida la relación editorial de Reply-To respecto al remitente / fuente autorizada.
     *
     * @return array{email: ?string, status: string, reason: ?string}
     */
    public function resolveVerifiedRecipient(
        string $replyToEmail,
        string $senderEmail,
        ?EmailSenderSource $source,
        bool $isAuthenticated
    ): array {
        $replyTo = strtolower(trim($replyToEmail));
        $sender = strtolower(trim($senderEmail));

        if ($replyTo !== '') {
            $replyValidationError = $this->validateRecipientEmail($replyTo);
            if ($replyValidationError === null && $this->isReplyToAuthorizedRelation($replyTo, $sender, $source)) {
                return ['email' => $replyTo, 'status' => 'valid', 'reason' => null];
            }

            // Reply-To no verificable o no editorial: intentar caer al remitente autenticado/fuente válida; si no, retener solo el aviso
            $senderValidationError = $this->validateRecipientEmail($sender);
            $canFallbackToSender = $senderValidationError === null
                && ($isAuthenticated || ($source instanceof EmailSenderSource && $source->matchesEmail($sender)));

            if ($canFallbackToSender) {
                return ['email' => $sender, 'status' => 'valid', 'reason' => null];
            }

            return [
                'email'  => $replyTo,
                'status' => ExternalNewsNotification::STATUS_SKIPPED_UNVERIFIED_REPLY_TO,
                'reason' => "Reply-To ({$replyTo}) sin relación editorial verificada con el remitente autenticado ({$sender}). Notificación retenida sin afectar la publicación.",
            ];
        }

        $senderValidationError = $this->validateRecipientEmail($sender);
        if ($senderValidationError !== null) {
            return [
                'email'  => $sender,
                'status' => ExternalNewsNotification::STATUS_SKIPPED_INVALID_RECIPIENT,
                'reason' => $senderValidationError,
            ];
        }

        return ['email' => $sender, 'status' => 'valid', 'reason' => null];
    }

    protected function isReplyToAuthorizedRelation(string $replyTo, string $sender, ?EmailSenderSource $source): bool
    {
        if ($sender !== '' && $replyTo === $sender) {
            return true;
        }

        if ($source instanceof EmailSenderSource && $source->matchesEmail($replyTo)) {
            return true;
        }

        $replyDomain = substr(strrchr($replyTo, '@') ?: '', 1);
        $senderDomain = substr(strrchr($sender, '@') ?: '', 1);

        if ($replyDomain !== ''
            && $replyDomain === $senderDomain
            && ! in_array($replyDomain, self::GENERIC_WEBMAIL_DOMAINS, true)
        ) {
            return true;
        }

        if ($source instanceof EmailSenderSource && $replyDomain !== '' && $source->matchesDomain($replyDomain)) {
            return true;
        }

        return false;
    }

    public function isPublicUrlAccessible(string $url): bool
    {
        $url = trim($url);
        if ($url === '' || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['host']) || empty($parts['path'])) {
            return false;
        }

        if (! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            return false;
        }

        try {
            $matched = Route::getRoutes()->match(HttpRequest::create($parts['path'], 'GET'));

            return $matched !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    public function validateRecipientEmail(string $email): ?string
    {
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return 'Sin dirección de correo válida para notificar.';
        }

        $lower = strtolower($email);
        foreach (self::BLOCKED_RECIPIENT_PATTERNS as $pattern) {
            if (str_contains($lower, $pattern)) {
                return "Destino automático o de no respuesta bloqueado ({$email}).";
            }
        }

        if (str_ends_with($lower, '@sevenrockradio.com') || $lower === Post::DARTH_VADER_EMAIL) {
            return 'Dirección interna excluida de notificaciones externas.';
        }

        return null;
    }

    /**
     * @return array{subject: string, greeting: string, body: string, cta_label: string}
     */
    protected function composeMessage(
        Post|BandNewsBrief $publishable,
        bool $isBrief,
        string $recipientType,
        ?string $contactName,
        ?string $bandName,
        ?EmailSenderSource $source,
        string $publicUrl
    ): array {
        $title = $isBrief ? $publishable->headline : $publishable->title;
        $bandRef = $bandName ? " sobre {$bandName}" : '';

        if ($recipientType === 'agency') {
            $greeting = $contactName
                ? "Hola {$contactName},"
                : ($source ? "Hola equipo de {$source->name}," : 'Hola,');

            $body = $isBrief
                ? "Hemos publicado el aviso breve{$bandRef} en la franja «Novedades de bandas» de Seven Rock Radio."
                : "Hemos publicado la noticia{$bandRef} («{$title}») en Seven Rock Radio.";
        } elseif ($recipientType === 'band') {
            $targetGreeting = $contactName ?: $bandName;
            $greeting = $targetGreeting ? "Hola {$targetGreeting}," : 'Hola,';

            $body = $isBrief
                ? 'Hemos compartido tu novedad en la franja «Novedades de bandas» de Seven Rock Radio.'
                : "Hemos publicado vuestra noticia («{$title}») en Seven Rock Radio.";
        } else {
            $greeting = 'Hola,';
            $body = $isBrief
                ? 'Hemos publicado vuestra novedad en la franja «Novedades de bandas» de Seven Rock Radio.'
                : "Hemos publicado la noticia («{$title}») en Seven Rock Radio.";
        }

        return [
            'subject'   => $isBrief
                ? "Novedad publicada en Seven Rock Radio: {$title}"
                : "Noticia publicada en Seven Rock Radio: {$title}",
            'greeting'  => $greeting,
            'body'      => $body,
            'cta_label' => $isBrief ? 'Consultar aviso' : 'Leer noticia',
        ];
    }

    protected function resolveCleanContactName(?string $raw): ?string
    {
        $name = trim(preg_replace('/["\'<>]/', '', (string) $raw) ?? '');
        if ($name === '' || str_contains($name, '@')) {
            return null;
        }
        if (preg_match('/^(?:info|press|prensa|contacto|contact|noreply|no-reply|admin|team|newsletter)$/i', $name)) {
            return null;
        }

        return mb_substr($name, 0, 100);
    }

    protected function resolveCleanBandName(?string $raw): ?string
    {
        $name = trim((string) $raw);

        return $name !== '' ? mb_substr($name, 0, 120) : null;
    }

    /**
     * Reservado para la futura invitación al servicio de alojamiento musical de Talentos
     * (`App\Models\Talent`), inactivo hasta definición y aprobación de José.
     */
    protected function buildApprovedTalentInviteBlock(): ?string
    {
        return null;
    }
}
