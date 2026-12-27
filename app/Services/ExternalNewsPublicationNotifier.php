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
use Illuminate\Support\Facades\Http;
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
    public const PUBLIC_URL_CHECK_CONNECT_TIMEOUT_SECONDS = 2;
    public const PUBLIC_URL_CHECK_TIMEOUT_SECONDS = 4;

    /**
     * @param array{
     *   sender_email?: ?string,
     *   contact_name?: ?string,
     *   band_name?: ?string,
     *   topic?: ?string,
     *   source?: ?EmailSenderSource,
     *   reply_to_email?: ?string,
     *   is_authenticated?: bool,
     *   is_spoofing?: bool,
     * } $context
     * @return array{sent: bool, status: string, reason: ?string, notification_id: ?int}
     */
    public function notifyIfPublished(Post|BandNewsBrief $publishable, array $context = []): array
    {
        $settings = ThemeSetting::current();

        // 1. Verificar existencia vigente en BD, publicación pública real y ruta enrutable
        $freshPublishable = $publishable->fresh();
        if (! $freshPublishable) {
            return ['sent' => false, 'status' => 'not_published', 'reason' => 'La publicación ya no existe.', 'notification_id' => null];
        }

        $isBrief = $freshPublishable instanceof BandNewsBrief;
        if ($isBrief) {
            $isActuallyPublished = filled($freshPublishable->slug) && $freshPublishable->isPubliclyVisible();
            $expectedRouteName = 'band-news-briefs.show';
        } else {
            $isActuallyPublished = $freshPublishable->status === 'published'
                && (bool) $freshPublishable->is_published
                && $freshPublishable->published_at !== null
                && $freshPublishable->published_at->lessThanOrEqualTo(now())
                && filled($freshPublishable->slug)
                && Post::query()
                    ->published()
                    ->whereKey($freshPublishable->id)
                    ->where('slug', $freshPublishable->slug)
                    ->whereDate('published_at', $freshPublishable->published_at->toDateString())
                    ->exists();
            $expectedRouteName = 'posts.single';
        }

        if (! $isActuallyPublished) {
            return ['sent' => false, 'status' => 'not_published', 'reason' => 'La pieza no está publicada o aún no es accesible.', 'notification_id' => null];
        }

        $publicUrl = $isBrief
            ? route('band-news-briefs.show', ['slug' => $freshPublishable->slug])
            : $freshPublishable->url;

        if (! $this->isPublicUrlAccessible($publicUrl, $expectedRouteName)) {
            return ['sent' => false, 'status' => 'invalid_url', 'reason' => 'La URL pública no es válida ni enrutable.', 'notification_id' => null];
        }

        // 2. Validar destinatario editorial y relación legítima de Reply-To (nunca direcciones no verificadas ni spoofing)
        $senderEmail = strtolower(trim((string) ($context['sender_email'] ?? ($isBrief ? $freshPublishable->sender_email : $freshPublishable->author_email))));
        $replyToEmail = strtolower(trim((string) ($context['reply_to_email'] ?? '')));
        $source = $context['source'] ?? null;
        $isAuthenticated = (bool) ($context['is_authenticated'] ?? false);
        $isSpoofing = (bool) ($context['is_spoofing'] ?? false);

        if ($isSpoofing) {
            $resolvedTarget = [
                'email'  => $replyToEmail !== '' ? $replyToEmail : $senderEmail,
                'status' => ExternalNewsNotification::STATUS_SKIPPED_UNVERIFIED_REPLY_TO,
                'reason' => 'Sospecha de suplantación (SPF/DKIM/DMARC); notificación externa omitida sin afectar la publicación.',
            ];
        } else {
            $resolvedTarget = $this->resolveVerifiedRecipient($replyToEmail, $senderEmail, $source, $isAuthenticated);
        }

        $candidateEmail = $resolvedTarget['email'] ?? '';
        $contactName = $this->resolveCleanContactName($context['contact_name'] ?? ($isBrief ? $freshPublishable->contact_name : null));
        $bandName = $this->resolveCleanBandName($context['band_name'] ?? ($isBrief ? $freshPublishable->artist_name : null));
        $topic = $this->resolveCleanTopic($context['topic'] ?? null, $isBrief ? $freshPublishable->headline : $freshPublishable->title, $bandName);
        $recipientType = $this->resolveRecipientType($source, $candidateEmail, $contactName, $bandName);

        $publishableType = $freshPublishable::class;
        $publishableId = (int) $freshPublishable->id;

        // 2b. Adquirir bloqueo por publicación ANTES de cualquier escritura y proteger estados terminales/en curso
        $lockKey = 'enn:' . hash('sha256', "{$publishableType}|{$publishableId}");

        return Cache::lock($lockKey, 20)->block(5, function () use (
            $publishableType,
            $publishableId,
            $candidateEmail,
            $replyToEmail,
            $senderEmail,
            $resolvedTarget,
            $recipientType,
            $contactName,
            $bandName,
            $topic,
            $publicUrl,
            $isBrief,
            $freshPublishable,
            $source,
            $settings
        ): array {
            $deliveryRecipient = trim((string) ($settings->external_news_notification_test_recipient ?? ''));
            $testRecipientError = $deliveryRecipient !== '' ? $this->validateTestRecipientEmail($deliveryRecipient) : null;

            $alreadyForPublishable = ExternalNewsNotification::query()
                ->where('publishable_type', $publishableType)
                ->where('publishable_id', $publishableId)
                ->whereIn('status', [
                    ExternalNewsNotification::STATUS_SENT,
                    ExternalNewsNotification::STATUS_SENDING,
                    ExternalNewsNotification::STATUS_REQUIRES_REVIEW,
                    ExternalNewsNotification::STATUS_SENT_TEST,
                ])
                ->first();

            if ($alreadyForPublishable) {
                if ($testRecipientError !== null) {
                    Log::warning('ExternalNewsPublicationNotifier: destinatario de prueba inválido bloqueado sin sobrescribir estado protegido.', [
                        'notification_id' => $alreadyForPublishable->id,
                        'existing_status' => $alreadyForPublishable->status,
                        'block_reason'    => $testRecipientError,
                    ]);
                }

                if ($alreadyForPublishable->status === ExternalNewsNotification::STATUS_SENT_TEST) {
                    $reason = 'Confirmación ya enviada en modo prueba; no se duplica ni se convierte automáticamente en envío real a la agencia.';
                    if ($testRecipientError !== null) {
                        $reason .= ' ' . $testRecipientError;
                    }

                    return [
                        'sent'            => false,
                        'status'          => 'already_notified_test',
                        'reason'          => $reason,
                        'notification_id' => $alreadyForPublishable->id,
                    ];
                }

                $reason = 'Notificación ya enviada, en curso o retenida para revisión editorial.';
                if ($testRecipientError !== null) {
                    $reason .= ' ' . $testRecipientError;
                }

                return [
                    'sent'            => false,
                    'status'          => 'already_notified',
                    'reason'          => $reason,
                    'notification_id' => $alreadyForPublishable->id,
                ];
            }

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

            // 3b. Validar destinatario de pruebas si está configurado (si es inválido, bloquear envío y NUNCA caer a la agencia)
            $isTestOverride = false;
            if ($deliveryRecipient !== '') {
                if ($testRecipientError !== null) {
                    $record = ExternalNewsNotification::updateOrCreate(
                        [
                            'publishable_type' => $publishableType,
                            'publishable_id'   => $publishableId,
                            'recipient_email'  => mb_substr($candidateEmail, 0, 191),
                        ],
                        [
                            'recipient_type' => $recipientType,
                            'contact_name'   => $contactName,
                            'band_name'      => $bandName,
                            'public_url'     => $publicUrl,
                            'status'         => ExternalNewsNotification::STATUS_SKIPPED_INVALID_TEST_RECIPIENT,
                            'failure_reason' => $testRecipientError,
                        ]
                    );

                    return [
                        'sent'            => false,
                        'status'          => ExternalNewsNotification::STATUS_SKIPPED_INVALID_TEST_RECIPIENT,
                        'reason'          => $testRecipientError,
                        'notification_id' => $record->id,
                    ];
                }

                $isTestOverride = true;
            }

            $existing = ExternalNewsNotification::query()
                ->where('publishable_type', $publishableType)
                ->where('publishable_id', $publishableId)
                ->where('recipient_email', $candidateEmail)
                ->first();

            // Comprobación real de accesibilidad HTTP de la URL pública antes de enviar
            if ($this->shouldProbePublicUrlOverHttp()) {
                $probe = $this->probePublicUrl($publicUrl);
                if (! $probe['accessible']) {
                    $pendingRecord = $existing ?: new ExternalNewsNotification([
                        'publishable_type' => $publishableType,
                        'publishable_id'   => $publishableId,
                        'recipient_email'  => $candidateEmail,
                    ]);

                    $pendingRecord->fill([
                        'recipient_type' => $recipientType,
                        'contact_name'   => $contactName,
                        'band_name'      => $bandName,
                        'public_url'     => $publicUrl,
                        'status'         => ExternalNewsNotification::STATUS_PENDING,
                        'attempts'       => (int) ($pendingRecord->attempts ?? 0) + 1,
                        'failure_reason' => $probe['reason'],
                    ]);
                    $pendingRecord->save();

                    return [
                        'sent'            => false,
                        'status'          => ExternalNewsNotification::STATUS_PENDING,
                        'reason'          => $probe['reason'],
                        'notification_id' => $pendingRecord->id,
                    ];
                }
            }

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

            $copy = $this->composeMessage($freshPublishable, $isBrief, $recipientType, $contactName, $bandName, $source, $publicUrl, $topic);

            // Invitaciones promocionales y códigos desactivados por defecto (no activar en esta preparación)
            $promoInviteBlock = null;
            $promoIncluded = false;

            $actualTarget = $isTestOverride ? $deliveryRecipient : $candidateEmail;

            try {
                $mailable = new ExternalNewsPublishedMail(
                    mailSubject: ($isTestOverride ? '[PRUEBA] ' : '') . $copy['subject'],
                    greeting: $copy['greeting'],
                    bodyLine: $copy['body'],
                    publicUrl: $publicUrl,
                    ctaLabel: $copy['cta_label'],
                    isBriefNotice: $isBrief,
                    promoInviteBlock: $promoInviteBlock,
                    readShareLine: $copy['read_share_line'],
                    closingLine: $copy['closing_line'],
                );

                $isFakeMail = Mail::getFacadeRoot() instanceof \Illuminate\Support\Testing\Fakes\MailFake;
                if ($isFakeMail) {
                    $sentMessage = Mail::to($actualTarget)->send($mailable->from('press.sevenrockradio@gmail.com', 'Seven Rock Radio'));
                } else {
                    $pressAccount = \App\Models\MarketingMailAccount::query()
                        ->where('email', 'press.sevenrockradio@gmail.com')
                        ->where('is_active', true)
                        ->first();
                    if (! $pressAccount || empty($pressAccount->smtp_password)) {
                        throw new \RuntimeException('Cuenta SMTP exclusiva press.sevenrockradio@gmail.com no disponible; nunca se usa el correo global del robot.');
                    }
                    config([
                        'mail.mailers.press_notices' => [
                            'transport' => 'smtp',
                            'scheme'    => 'smtps',
                            'host'      => $pressAccount->smtp_host ?: 'smtp.gmail.com',
                            'port'      => (int) ($pressAccount->smtp_port ?: 465),
                            'username'  => $pressAccount->email,
                            'password'  => $pressAccount->smtp_password,
                            'timeout'   => 15,
                        ],
                    ]);
                    $sentMessage = Mail::mailer('press_notices')
                        ->to($actualTarget)
                        ->send($mailable->from($pressAccount->email, 'Seven Rock Radio'));
                }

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
            ->whereIn('status', [
                ExternalNewsNotification::STATUS_FAILED,
                ExternalNewsNotification::STATUS_PENDING,
            ])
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

    public function isPublicUrlAccessible(string $url, ?string $expectedRouteName = null): bool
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

        $urlHost = strtolower((string) $parts['host']);
        $appHost = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $allowedHosts = array_values(array_filter(array_unique([
            $appHost,
            'sevenrockradio.com',
            'www.sevenrockradio.com',
        ])));
        if (! in_array($urlHost, $allowedHosts, true)) {
            return false;
        }

        try {
            $matched = Route::getRoutes()->match(HttpRequest::create($parts['path'], 'GET'));
            if ($matched === null) {
                return false;
            }

            if ($expectedRouteName !== null && $matched->getName() !== $expectedRouteName) {
                return false;
            }

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Comprueba mediante petición HTTP GET acotada que la página pública responda 2xx.
     *
     * @return array{accessible: bool, status_code: ?int, reason: ?string}
     */
    public function probePublicUrl(string $url): array
    {
        try {
            $response = Http::connectTimeout(self::PUBLIC_URL_CHECK_CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::PUBLIC_URL_CHECK_TIMEOUT_SECONDS)
                ->withOptions(['allow_redirects' => ['max' => 3]])
                ->get($url);

            $code = $response->status();
            if ($code >= 200 && $code < 300) {
                return ['accessible' => true, 'status_code' => $code, 'reason' => null];
            }

            return [
                'accessible'  => false,
                'status_code' => $code,
                'reason'      => "La página pública respondió HTTP {$code}; aviso registrado como pendiente sin afectar la publicación.",
            ];
        } catch (\Throwable $e) {
            return [
                'accessible'  => false,
                'status_code' => null,
                'reason'      => 'No se pudo confirmar acceso público (' . mb_substr($e->getMessage(), 0, 140) . '); aviso registrado como pendiente.',
            ];
        }
    }

    protected function shouldProbePublicUrlOverHttp(): bool
    {
        if (! app()->runningUnitTests()) {
            return true;
        }

        return (bool) config('services.external_news.verify_public_url_http', false);
    }

    public function validateTestRecipientEmail(string $email): ?string
    {
        if ($email === '' || preg_match('/[\r\n]/', $email) || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return "Destinatario de prueba inválido ({$email}); envío bloqueado sin recurrir al contacto de la agencia.";
        }

        $lower = strtolower($email);
        foreach (self::BLOCKED_RECIPIENT_PATTERNS as $pattern) {
            if (str_contains($lower, $pattern)) {
                return "Destinatario de prueba bloqueado ({$email}); envío bloqueado sin recurrir al contacto de la agencia.";
            }
        }

        if ($lower === Post::DARTH_VADER_EMAIL) {
            return "Destinatario de prueba no permitido ({$email}); envío bloqueado sin recurrir al contacto de la agencia.";
        }

        return null;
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
     * Genera una vista previa exacta (solo lectura, sin guardar ni enviar) del correo editorial.
     *
     * @return array{subject: string, greeting: string, body: string, read_share_line: string, public_url: string, cta_label: string, closing_line: string, recipient_type: string}
     */
    public function previewMessage(Post|BandNewsBrief $publishable, array $context = []): array
    {
        $isBrief = $publishable instanceof BandNewsBrief;
        $publicUrl = $isBrief
            ? route('band-news-briefs.show', ['slug' => $publishable->slug])
            : $publishable->url;

        $source = $context['source'] ?? null;
        $candidateEmail = strtolower(trim((string) ($context['reply_to_email'] ?? $context['sender_email'] ?? '')));
        $contactName = $this->resolveCleanContactName($context['contact_name'] ?? ($isBrief ? $publishable->contact_name : null));
        $bandName = $this->resolveCleanBandName($context['band_name'] ?? ($isBrief ? $publishable->artist_name : null));
        $topic = $this->resolveCleanTopic($context['topic'] ?? null, $isBrief ? $publishable->headline : $publishable->title, $bandName);
        $recipientType = $this->resolveRecipientType($source, $candidateEmail, $contactName, $bandName);

        $copy = $this->composeMessage($publishable, $isBrief, $recipientType, $contactName, $bandName, $source, $publicUrl, $topic);

        return array_merge($copy, [
            'public_url'     => $publicUrl,
            'recipient_type' => $recipientType,
        ]);
    }

    /**
     * @return array{subject: string, greeting: string, body: string, read_share_line: string, closing_line: string, cta_label: string}
     */
    protected function composeMessage(
        Post|BandNewsBrief $publishable,
        bool $isBrief,
        string $recipientType,
        ?string $contactName,
        ?string $bandName,
        ?EmailSenderSource $source,
        string $publicUrl,
        ?string $topic = null
    ): array {
        $title = trim((string) ($isBrief ? $publishable->headline : $publishable->title));
        $resolvedTopic = $this->resolveCleanTopic($topic, $title, $bandName);

        if ($contactName !== null) {
            $greeting = "Hola, {$contactName}:";
        } elseif ($source instanceof EmailSenderSource) {
            $greeting = "Hola, equipo de {$source->name}:";
        } elseif ($bandName !== null) {
            $greeting = "Hola, {$bandName}:";
        } else {
            $greeting = 'Hola:';
        }

        if ($isBrief) {
            if ($bandName !== null && $resolvedTopic !== null) {
                $body = "La novedad de {$bandName} sobre {$resolvedTopic} ya está publicada en Seven Rock Radio.";
            } elseif ($bandName !== null) {
                $body = "La novedad de {$bandName} («{$title}») ya está publicada en Seven Rock Radio.";
            } else {
                $body = "La novedad sobre «{$title}» ya está publicada en Seven Rock Radio.";
            }
        } else {
            if ($bandName !== null && $resolvedTopic !== null) {
                $body = "La noticia de {$bandName} sobre {$resolvedTopic} ya está publicada en Seven Rock Radio.";
            } elseif ($bandName !== null) {
                $body = "La noticia de {$bandName} («{$title}») ya está publicada en Seven Rock Radio.";
            } else {
                $body = "La noticia sobre «{$title}» ya está publicada en Seven Rock Radio.";
            }
        }

        if ($recipientType === 'person') {
            $closingLine = 'Gracias por compartir este material con nuestra radio. Seguimos atentos a tus novedades.';
        } elseif ($recipientType === 'agency' && $contactName !== null) {
            $closingLine = 'Gracias por compartir este material con nuestra radio. Seguimos atentos a vuestras novedades.';
        } else {
            $closingLine = 'Gracias por compartir vuestro trabajo con nuestra radio. Seguimos atentos a vuestras novedades.';
        }

        return [
            'subject'         => $isBrief
                ? "Novedad publicada en Seven Rock Radio: {$title}"
                : "Noticia publicada en Seven Rock Radio: {$title}",
            'greeting'        => $greeting,
            'body'            => $body,
            'read_share_line' => 'Puedes leerla y compartirla aquí:',
            'closing_line'    => $closingLine,
            'cta_label'       => $isBrief ? 'Leer novedad' : 'Leer noticia',
        ];
    }

    protected function resolveRecipientType(
        mixed $source,
        string $candidateEmail,
        ?string $contactName,
        ?string $bandName
    ): string {
        if ($source instanceof EmailSenderSource) {
            return 'agency';
        }

        if ($contactName !== null && ($bandName === null || mb_strtolower($contactName) !== mb_strtolower($bandName))) {
            return 'person';
        }

        return $candidateEmail !== '' ? 'band' : 'neutral';
    }

    protected function resolveCleanTopic(?string $rawTopic, string $title, ?string $bandName): ?string
    {
        $candidate = trim((string) $rawTopic);
        if ($candidate !== '' && ! str_contains($candidate, '@')) {
            return '«' . trim($candidate, " \t\n\r\0\x0B«»\"'") . '»';
        }

        $cleanTitle = trim($title);
        if ($cleanTitle === '') {
            return null;
        }

        if ($bandName !== null && preg_match('/^' . preg_quote($bandName, '/') . '\s*(?::|-|–|—|\|)?\s+(.+)$/iu', $cleanTitle, $m)) {
            $rest = trim((string) ($m[1] ?? ''));
            if ($rest !== '' && mb_strlen($rest) >= 4) {
                return $rest;
            }
        }

        return null;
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
