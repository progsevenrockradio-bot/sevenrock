<?php

namespace App\Services;

use App\Mail\PressSubmissionNotice;
use App\Models\{NewRelease, Post, PressSubmission};
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\{Cache, Http, Log, Mail, URL};
use Illuminate\Support\Str;

class PressSubmissionNotifications
{
    public const ALLOWED_TEST_RECIPIENT = 'prog.sevenrockradio@gmail.com';
    public const PRESS_SENDER = 'press.sevenrockradio@gmail.com';

    public function createTestFixture(
        Post|NewRelease $target,
        string $contactName = 'José Font',
        ?string $artist = null,
        ?string $title = null,
        ?int $createdByAdminId = null
    ): PressSubmission {
        $id = (string) Str::uuid();
        $cleanContact = $this->sanitizeInlineText($contactName, 120);
        if ($cleanContact === '') {
            $cleanContact = 'Equipo Seven Rock Radio';
        }

        $defaultArtist = $target instanceof NewRelease
            ? (string) ($target->artist_name ?: 'Artista de prueba')
            : 'Seven Rock Radio';
        $defaultTitle = (string) ($target->title ?: 'Publicación de prueba');

        $resolvedArtist = $this->sanitizeInlineText($artist ?? $defaultArtist, 120);
        if ($resolvedArtist === '') {
            $resolvedArtist = $this->sanitizeInlineText($defaultArtist, 120) ?: 'Seven Rock Radio';
        }

        $resolvedTitle = $this->sanitizeInlineText($title ?? $defaultTitle, 140);
        if ($resolvedTitle === '') {
            $resolvedTitle = $this->sanitizeInlineText($defaultTitle, 140) ?: 'Publicación de prueba';
        }

        $fixture = PressSubmission::create([
            'id' => $id,
            'fingerprint' => hash('sha256', 'press-test-fixture:'.$id),
            'kind' => $target instanceof NewRelease ? 'release' : 'news',
            'artist' => $resolvedArtist,
            'title' => $resolvedTitle,
            'payload' => [
                'contact_name' => $cleanContact,
                'email' => self::ALLOWED_TEST_RECIPIENT,
                'artist' => $resolvedArtist,
                'title' => $resolvedTitle,
                'private_links' => 'https://www.dropbox.com/scl/fi/ensayo-aislado/kit-privado.zip?rlkey=no-exponer',
                '_test_fixture' => true,
                '_created_by_admin_id' => $createdByAdminId,
            ],
            'files' => [],
            'storage_disk' => PressSubmission::TEST_FIXTURE_DISK,
            'storage_prefix' => PressSubmission::TEST_FIXTURE_PREFIX.$id,
            'status' => 'draft',
            'is_test_fixture' => true,
            'target_type' => $target->getMorphClass(),
            'target_id' => $target->getKey(),
        ]);

        $fixture->setRelation('target', $target);

        return $fixture;
    }

    public function process(PressSubmission $submission): string
    {
        if (! config('press_submissions.notifications_enabled')) {
            return 'disabled';
        }

        try {
            $result = Cache::lock('press-mail:'.$submission->id, 120)->block(2, function () use ($submission): array {
                $s = $submission->fresh();
                if (! $s) {
                    return ['status' => 'not_found'];
                }

                return $this->executePipeline($s, forceTestMode: false, requestedTestRecipient: null, requestedStage: null);
            });
        } catch (LockTimeoutException) {
            return 'locked';
        }

        return $result['status'];
    }

    public function processControlledTest(PressSubmission $submission, string $requestedRecipient, string $stage): array
    {
        if (! in_array($stage, ['verification', 'publication'], true)) {
            return [
                'status' => 'invalid_stage',
                'recipient' => null,
                'mail_state' => $submission->mail_state,
                'url' => null,
            ];
        }

        if ($this->resolveTestRecipient($requestedRecipient) === null) {
            return [
                'status' => 'invalid_test_recipient',
                'recipient' => null,
                'mail_state' => $submission->mail_state,
                'url' => null,
            ];
        }

        if (! $submission->isTestFixture()) {
            return [
                'status' => 'not_test_fixture',
                'recipient' => null,
                'mail_state' => $submission->mail_state,
                'url' => null,
            ];
        }

        try {
            return Cache::lock('press-mail:'.$submission->id, 120)->block(2, function () use ($submission, $requestedRecipient, $stage): array {
                $s = $submission->fresh();
                if (! $s) {
                    return [
                        'status' => 'not_found',
                        'recipient' => null,
                        'mail_state' => null,
                        'url' => null,
                    ];
                }

                if (! $s->isTestFixture()) {
                    return [
                        'status' => 'not_test_fixture',
                        'recipient' => null,
                        'mail_state' => $s->mail_state,
                        'url' => null,
                    ];
                }

                return $this->executePipeline($s, forceTestMode: true, requestedTestRecipient: $requestedRecipient, requestedStage: $stage);
            });
        } catch (LockTimeoutException) {
            return [
                'status' => 'locked',
                'recipient' => null,
                'mail_state' => $submission->mail_state,
                'url' => null,
            ];
        }
    }

    public function resolveTestRecipient(?string $requestedRecipient = null): ?string
    {
        $configured = config('press_submissions.notifications_test_recipient');

        if ($configured !== null) {
            if (! is_string($configured)) {
                return null;
            }
            $normalizedConfigured = $this->normalizeAndValidateEmail($configured);
            if ($normalizedConfigured !== self::ALLOWED_TEST_RECIPIENT) {
                return null;
            }
        }

        if ($requestedRecipient !== null) {
            $normalizedRequested = $this->normalizeAndValidateEmail($requestedRecipient);
            if ($normalizedRequested !== self::ALLOWED_TEST_RECIPIENT) {
                return null;
            }

            return self::ALLOWED_TEST_RECIPIENT;
        }

        if ($configured !== null) {
            return self::ALLOWED_TEST_RECIPIENT;
        }

        return null;
    }

    public function previewVerification(PressSubmission $submission, string $requestedRecipient = self::ALLOWED_TEST_RECIPIENT): array
    {
        $recipient = $this->resolveTestRecipient($requestedRecipient);
        if ($recipient === null) {
            return [
                'stage' => 'verification',
                'status' => 'invalid_test_recipient',
                'recipient' => null,
                'reference' => (string) $submission->id,
                'subject' => null,
                'text' => null,
                'link' => null,
                'private_links_clean' => true,
                'leak_reason' => null,
            ];
        }

        if (! $submission->isTestFixture()) {
            return [
                'stage' => 'verification',
                'status' => 'not_test_fixture',
                'recipient' => null,
                'reference' => (string) $submission->id,
                'subject' => null,
                'text' => null,
                'link' => null,
                'private_links_clean' => true,
                'leak_reason' => null,
            ];
        }

        $payload = is_array($submission->payload) ? $submission->payload : [];
        if ($this->normalizeAndValidateEmail($payload['email'] ?? null) !== self::ALLOWED_TEST_RECIPIENT) {
            return [
                'stage' => 'verification',
                'status' => 'invalid_test_fixture_recipient',
                'recipient' => null,
                'reference' => (string) $submission->id,
                'subject' => null,
                'text' => null,
                'link' => null,
                'private_links_clean' => true,
                'leak_reason' => null,
            ];
        }

        $message = $this->buildVerificationMessage($submission, isTest: true);
        $leakReason = $this->containsForbiddenPrivateContent($submission, $message['subject'], $message['text'], $message['link']);

        return [
            'stage' => 'verification',
            'status' => $leakReason !== null ? 'private_content_blocked' : 'ready',
            'recipient' => $recipient,
            'reference' => (string) $submission->id,
            'subject' => $message['subject'],
            'text' => $message['text'],
            'link' => $message['link'],
            'private_links_clean' => $leakReason === null,
            'leak_reason' => $leakReason,
        ];
    }

    public function previewPublication(PressSubmission $submission, string $requestedRecipient = self::ALLOWED_TEST_RECIPIENT, bool $verifyHttp = false): array
    {
        $recipient = $this->resolveTestRecipient($requestedRecipient);
        if ($recipient === null) {
            return [
                'stage' => 'publication',
                'status' => 'invalid_test_recipient',
                'recipient' => null,
                'reference' => (string) $submission->id,
                'subject' => null,
                'text' => null,
                'link' => null,
                'http_ok' => null,
                'private_links_clean' => true,
                'leak_reason' => null,
            ];
        }

        if (! $submission->isTestFixture()) {
            return [
                'stage' => 'publication',
                'status' => 'not_test_fixture',
                'recipient' => null,
                'reference' => (string) $submission->id,
                'subject' => null,
                'text' => null,
                'link' => null,
                'http_ok' => null,
                'private_links_clean' => true,
                'leak_reason' => null,
            ];
        }

        $payload = is_array($submission->payload) ? $submission->payload : [];
        if ($this->normalizeAndValidateEmail($payload['email'] ?? null) !== self::ALLOWED_TEST_RECIPIENT) {
            return [
                'stage' => 'publication',
                'status' => 'invalid_test_fixture_recipient',
                'recipient' => null,
                'reference' => (string) $submission->id,
                'subject' => null,
                'text' => null,
                'link' => null,
                'http_ok' => null,
                'private_links_clean' => true,
                'leak_reason' => null,
            ];
        }

        $embargoBlocked = ! empty($payload['embargo']) && $submission->status !== 'embargo_cleared';
        $publicUrl = $this->resolvePublishedPublicUrl($submission);

        if ($embargoBlocked) {
            return [
                'stage' => 'publication',
                'status' => 'embargo_requires_review',
                'recipient' => $recipient,
                'reference' => (string) $submission->id,
                'subject' => null,
                'text' => null,
                'link' => $publicUrl,
                'http_ok' => null,
                'private_links_clean' => true,
                'leak_reason' => null,
            ];
        }

        if (! $publicUrl) {
            return [
                'stage' => 'publication',
                'status' => 'not_published',
                'recipient' => $recipient,
                'reference' => (string) $submission->id,
                'subject' => null,
                'text' => null,
                'link' => null,
                'http_ok' => null,
                'private_links_clean' => true,
                'leak_reason' => null,
            ];
        }

        $httpOk = $verifyHttp ? $this->verifyPublicUrlResponds($publicUrl) : null;
        $message = $this->buildPublicationMessage($submission, $publicUrl, isTest: true);
        $leakReason = $this->containsForbiddenPrivateContent($submission, $message['subject'], $message['text'], $publicUrl);

        $status = $leakReason !== null
            ? 'private_content_blocked'
            : ($httpOk === false ? 'public_link_pending' : 'ready');

        return [
            'stage' => 'publication',
            'status' => $status,
            'recipient' => $recipient,
            'reference' => (string) $submission->id,
            'subject' => $message['subject'],
            'text' => $message['text'],
            'link' => $publicUrl,
            'http_ok' => $httpOk,
            'private_links_clean' => $leakReason === null,
            'leak_reason' => $leakReason,
        ];
    }

    public function buildVerificationMessage(PressSubmission $s, ?string $verificationUrl = null, bool $isTest = false): array
    {
        $payload = is_array($s->payload) ? $s->payload : [];
        if ($verificationUrl !== null) {
            $link = $verificationUrl;
        } elseif ($isTest) {
            $link = URL::temporarySignedRoute('press-submissions.verify', now()->addDays(3), [
                'submission' => $s->id,
                'mode' => 'test',
                'email_hash' => hash('sha256', self::ALLOWED_TEST_RECIPIENT),
            ]);
        } else {
            $realEmail = $this->normalizeAndValidateEmail($payload['email'] ?? null);
            $link = URL::temporarySignedRoute('press-submissions.verify', now()->addDays(3), array_filter([
                'submission' => $s->id,
                'email_hash' => $realEmail ? hash('sha256', $realEmail) : null,
            ]));
        }

        $summary = $this->materialSummary($s);

        $lines = [
            $this->greeting($payload),
            '',
            $summary !== ''
                ? "Hemos recibido tu envío ({$summary}) en la redacción de Seven Rock Radio."
                : 'Hemos recibido tu material en la redacción de Seven Rock Radio.',
            'Referencia del envío: '.$s->id,
            '',
            'Estado actual: el material está pendiente de revisión por parte del equipo editorial. La recepción no garantiza publicación ni emisión.',
            '',
            'Para confirmar tu dirección de correo y que podamos avisarte si finalmente se publica, abre este enlace temporal (válido durante 72 horas):',
            $link,
            '',
            'Si no realizaste este envío, puedes ignorar este mensaje.',
            '',
            'Un saludo,',
            'Equipo editorial de Seven Rock Radio',
        ];

        $subject = 'Recepción de material y confirmación de correo — Seven Rock Radio';
        if ($isTest) {
            $subject = '[PRUEBA] '.$subject;
        }

        return [
            'subject' => $subject,
            'text' => implode("\n", $lines),
            'link' => $link,
        ];
    }

    public function buildPublicationMessage(PressSubmission $s, string $publicUrl, bool $isTest = false): array
    {
        $payload = is_array($s->payload) ? $s->payload : [];
        $summary = $this->materialSummary($s);

        $lines = [
            $this->greeting($payload),
            '',
            $summary !== ''
                ? "Tu material ({$summary}) ya ha sido publicado en Seven Rock Radio."
                : 'Tu material ya ha sido publicado en Seven Rock Radio.',
            'Referencia del envío: '.$s->id,
            '',
            'Puedes consultar y compartir la publicación en el siguiente enlace:',
            $publicUrl,
            '',
            'Gracias por compartir tu material con nosotros.',
            '',
            'Un saludo,',
            'Equipo editorial de Seven Rock Radio',
        ];

        $subject = 'Publicación confirmada en Seven Rock Radio';
        if ($isTest) {
            $subject = '[PRUEBA] '.$subject;
        }

        return [
            'subject' => $subject,
            'text' => implode("\n", $lines),
            'link' => $publicUrl,
        ];
    }

    public function resolvePublishedPublicUrl(PressSubmission $s): ?string
    {
        $target = $s->target;
        $url = null;

        if ($target instanceof NewRelease) {
            if (! $target->trashed() && ! empty($target->slug) && $target->isPubliclyAccessible()) {
                $url = $target->url;
            }
        } elseif ($target instanceof Post) {
            $isPublished = ! $target->trashed()
                && $target->status !== 'draft'
                && ! empty($target->slug)
                && $target->published_at !== null
                && ! $target->published_at->isFuture()
                && Post::published()->whereKey($target->id)->exists();

            if ($isPublished) {
                $url = $target->url;
            }
        }

        return $this->isCanonicalPublicUrl($url) ? $url : null;
    }

    public function verifyPublicUrlResponds(string $url): bool
    {
        try {
            $response = Http::connectTimeout(2)->timeout(5)->withoutRedirecting()->get($url);

            return $response->status() === 200;
        } catch (\Throwable) {
            return false;
        }
    }

    public function resolveLiveCutoff(): array
    {
        $raw = config('press_submissions.notifications_since');
        if (! is_string($raw) || trim($raw) === '') {
            return [
                'ok' => false,
                'status' => 'missing_notifications_since',
                'message' => 'Falta PRESS_SUBMISSIONS_NOTIFICATIONS_SINCE; el circuito real permanece bloqueado.',
            ];
        }

        $trimmed = trim($raw);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/', $trimmed)) {
            return [
                'ok' => false,
                'status' => 'invalid_notifications_since',
                'message' => 'PRESS_SUBMISSIONS_NOTIFICATIONS_SINCE debe ser una fecha ISO 8601 completa con zona horaria (ej. 2026-12-11T14:00:00+01:00).',
            ];
        }

        try {
            $tz = (string) (config('app.timezone') ?: 'UTC');
            $cutoff = \Carbon\CarbonImmutable::parse($trimmed)->setTimezone($tz);
        } catch (\Throwable) {
            return [
                'ok' => false,
                'status' => 'invalid_notifications_since',
                'message' => 'PRESS_SUBMISSIONS_NOTIFICATIONS_SINCE no pudo interpretarse como fecha ISO 8601 válida.',
            ];
        }

        return [
            'ok' => true,
            'cutoff' => $cutoff,
        ];
    }

    private function isTestModeActive(bool $forceTestMode = false, ?string $requestedTestRecipient = null): bool
    {
        $configuredRecipient = config('press_submissions.notifications_test_recipient');
        $hasConfiguredRecipient = is_string($configuredRecipient)
            ? trim($configuredRecipient) !== ''
            : $configuredRecipient !== null;

        return $forceTestMode
            || (bool) config('press_submissions.notifications_test_mode', false)
            || $hasConfiguredRecipient
            || ($requestedTestRecipient !== null && trim($requestedTestRecipient) !== '');
    }

    private function executePipeline(PressSubmission $s, bool $forceTestMode, ?string $requestedTestRecipient, ?string $requestedStage): array
    {
        $isTestMode = $this->isTestModeActive($forceTestMode, $requestedTestRecipient);
        $payload = is_array($s->payload) ? $s->payload : [];

        // Aislamiento estricto antes de tocar ningún estado, fecha o correo:
        // - Un ensayo solo puede operar sobre un fixture persistente dirigido al buzón autorizado.
        // - El circuito real jamás procesa ningún fixture o registro marcado como prueba.
        if ($isTestMode) {
            if (! $s->isTestFixture()) {
                return [
                    'status' => 'not_test_fixture',
                    'recipient' => null,
                    'mail_state' => $s->mail_state,
                    'url' => null,
                ];
            }

            if ($this->normalizeAndValidateEmail($payload['email'] ?? null) !== self::ALLOWED_TEST_RECIPIENT) {
                return [
                    'status' => 'invalid_test_fixture_recipient',
                    'recipient' => null,
                    'mail_state' => $s->mail_state,
                    'url' => null,
                ];
            }
        } elseif ($s->isExcludedFromLiveNotifications()) {
            return [
                'status' => 'test_fixture_excluded_from_live',
                'recipient' => null,
                'mail_state' => $s->mail_state,
                'url' => null,
            ];
        } else {
            $cutoffResult = $this->resolveLiveCutoff();
            if (! $cutoffResult['ok']) {
                return [
                    'status' => $cutoffResult['status'],
                    'recipient' => null,
                    'mail_state' => $s->mail_state,
                    'url' => null,
                ];
            }

            if ($s->created_at === null || $s->created_at->lt($cutoffResult['cutoff'])) {
                return [
                    'status' => 'before_notifications_cutoff',
                    'recipient' => null,
                    'mail_state' => $s->mail_state,
                    'url' => null,
                ];
            }
        }

        // Ambiguous SMTP outcomes require review, never a blind resend.
        if (in_array($s->mail_state, ['sending', 'requires_review'], true)) {
            return [
                'status' => 'requires_review',
                'recipient' => null,
                'mail_state' => $s->mail_state,
                'url' => null,
            ];
        }

        $recipientResolution = $this->resolveRecipient($s, $isTestMode, $requestedTestRecipient);
        if (! $recipientResolution['ok']) {
            return [
                'status' => $recipientResolution['status'],
                'recipient' => null,
                'mail_state' => $s->mail_state,
                'url' => null,
            ];
        }

        $recipient = $recipientResolution['recipient'];

        if ($requestedStage === 'verification' || ($requestedStage === null && ! $s->verification_sent_at)) {
            if ($s->verification_sent_at) {
                return [
                    'status' => 'already_sent',
                    'recipient' => $recipient,
                    'mail_state' => $s->mail_state,
                    'url' => null,
                ];
            }

            $message = $this->buildVerificationMessage($s, isTest: $isTestMode);
            $status = $this->send($s, $recipient, $message['subject'], $message['text'], 'verification_sent_at', $message['link']);

            return [
                'status' => $status,
                'recipient' => $recipient,
                'mail_state' => $s->fresh()?->mail_state,
                'url' => $message['link'],
                'subject' => $message['subject'],
            ];
        }

        if (! $s->email_verified_at) {
            return [
                'status' => $requestedStage === 'publication' ? 'email_not_verified' : 'waiting_or_already_notified',
                'recipient' => $recipient,
                'mail_state' => $s->mail_state,
                'url' => null,
            ];
        }

        if ($s->publication_notified_at) {
            return [
                'status' => $requestedStage === 'publication' ? 'already_sent' : 'waiting_or_already_notified',
                'recipient' => $recipient,
                'mail_state' => $s->mail_state,
                'url' => null,
            ];
        }

        if (! empty($payload['embargo']) && $s->status !== 'embargo_cleared') {
            // Free-text embargo cannot be interpreted safely: editor must confirm it has been resolved.
            return [
                'status' => 'embargo_requires_review',
                'recipient' => $recipient,
                'mail_state' => $s->mail_state,
                'url' => null,
            ];
        }

        $url = $this->resolvePublishedPublicUrl($s);
        if (! $url) {
            return [
                'status' => 'not_published',
                'recipient' => $recipient,
                'mail_state' => $s->mail_state,
                'url' => null,
            ];
        }

        if (! $this->verifyPublicUrlResponds($url)) {
            return [
                'status' => 'public_link_pending',
                'recipient' => $recipient,
                'mail_state' => $s->mail_state,
                'url' => $url,
            ];
        }

        $message = $this->buildPublicationMessage($s, $url, isTest: $isTestMode);
        $status = $this->send($s, $recipient, $message['subject'], $message['text'], 'publication_notified_at', $url);

        return [
            'status' => $status,
            'recipient' => $recipient,
            'mail_state' => $s->fresh()?->mail_state,
            'url' => $url,
            'subject' => $message['subject'],
        ];
    }

    private function resolveRecipient(PressSubmission $submission, bool $isTestMode, ?string $requestedTestRecipient): array
    {
        if ($isTestMode) {
            $testRecipient = $this->resolveTestRecipient($requestedTestRecipient);
            if ($testRecipient === null) {
                return ['ok' => false, 'recipient' => null, 'status' => 'invalid_test_recipient'];
            }

            return ['ok' => true, 'recipient' => $testRecipient, 'status' => 'ok'];
        }

        $payload = is_array($submission->payload) ? $submission->payload : [];
        $email = $this->normalizeAndValidateEmail($payload['email'] ?? null);
        if ($email === null) {
            return ['ok' => false, 'recipient' => null, 'status' => 'invalid_recipient'];
        }

        return ['ok' => true, 'recipient' => $email, 'status' => 'ok'];
    }

    private function normalizeAndValidateEmail(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        if (preg_match('/[\r\n]/', $value)) {
            return null;
        }

        $normalized = strtolower(trim($value));
        if ($normalized === '' || ! filter_var($normalized, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return $normalized;
    }

    private function sanitizeInlineText(mixed $value, int $maxLength = 160): string
    {
        if (! is_string($value)) {
            return '';
        }

        $clean = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '';
        $clean = preg_replace('/(?:https?|ftp):\/\/\S+|\bwww\.\S+/iu', '', $clean) ?? '';
        $clean = preg_replace('/\s+/u', ' ', trim($clean)) ?? '';

        return Str::limit($clean, $maxLength, '');
    }

    private function greeting(array $payload): string
    {
        $name = $this->sanitizeInlineText($payload['contact_name'] ?? null, 120);

        return $name !== '' ? 'Hola '.$name.',' : 'Hola,';
    }

    private function materialSummary(PressSubmission $s): string
    {
        $artist = $this->sanitizeInlineText($s->artist ?? null, 120);
        $title = $this->sanitizeInlineText($s->title ?? null, 140);

        if ($artist !== '' && $title !== '') {
            return $artist.' — '.$title;
        }

        return $artist !== '' ? $artist : $title;
    }

    private function isCanonicalPublicUrl(?string $url): bool
    {
        if (! is_string($url) || $url === '' || $url === '#') {
            return false;
        }

        $parts = parse_url($url);
        if (! is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $expectedHost = strtolower((string) (parse_url(url('/'), PHP_URL_HOST) ?? ''));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '' || $expectedHost === '') {
            return false;
        }

        if (isset($parts['user']) || isset($parts['pass']) || $host !== $expectedHost) {
            return false;
        }

        $path = strtolower((string) ($parts['path'] ?? '/'));
        foreach (['/admin', '/enviar-noticias/verificar', '/storage/', '/prensa/'] as $forbiddenPrefix) {
            if (str_starts_with($path, $forbiddenPrefix)) {
                return false;
            }
        }

        if (preg_match('/(rlkey=|signature=|x-amz-signature)/i', $url)) {
            return false;
        }

        return true;
    }

    private function containsForbiddenPrivateContent(PressSubmission $s, string $subject, string $text, ?string $allowedUrl): ?string
    {
        $haystack = $subject."\n".$text;

        if (preg_match_all('/https?:\/\/[^\s<>()"\']+/i', $haystack, $matches)) {
            foreach ($matches[0] as $foundUrl) {
                if ($allowedUrl === null || $foundUrl !== $allowedUrl) {
                    return 'unexpected_url_detected';
                }
            }
        }

        if (is_string($s->storage_prefix) && $s->storage_prefix !== '' && stripos($haystack, $s->storage_prefix) !== false) {
            return 'storage_prefix_leak';
        }

        foreach ((array) ($s->files ?? []) as $file) {
            $path = is_array($file) ? ($file['path'] ?? '') : '';
            if (is_string($path) && $path !== '' && stripos($haystack, $path) !== false) {
                return 'file_path_leak';
            }
        }

        $payload = is_array($s->payload) ? $s->payload : [];
        $privateLinksRaw = $payload['private_links'] ?? '';
        if (is_string($privateLinksRaw) && trim($privateLinksRaw) !== '') {
            if ($this->haystackContainsPrivateTokens($haystack, $privateLinksRaw, $allowedUrl)) {
                return 'private_links_leak';
            }
        }

        $forbiddenMarkers = [
            'r2.cloudflarestorage.com',
            '.r2.dev',
            'dropbox.com',
            'drive.google.com',
            'wetransfer.com',
            'mega.nz',
            'prensa/envios/',
            'prensa/materiales/',
        ];

        foreach ($forbiddenMarkers as $marker) {
            if (stripos($haystack, $marker) !== false) {
                return 'forbidden_private_marker';
            }
        }

        return null;
    }

    private function haystackContainsPrivateTokens(string $haystack, string $privateLinksRaw, ?string $allowedUrl): bool
    {
        $lines = preg_split('/\r\n|\r|\n/', $privateLinksRaw) ?: [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed !== '' && mb_strlen($trimmed) >= 8 && $trimmed !== $allowedUrl && stripos($haystack, $trimmed) !== false) {
                return true;
            }
        }

        if (preg_match_all('/(?:https?|ftp):\/\/[^\s<>()"\']+/i', $privateLinksRaw, $urlMatches)) {
            foreach ($urlMatches[0] as $privateUrl) {
                if ($privateUrl !== $allowedUrl && stripos($haystack, $privateUrl) !== false) {
                    return true;
                }

                $parts = parse_url($privateUrl);
                if (! is_array($parts)) {
                    continue;
                }

                $path = trim((string) ($parts['path'] ?? ''), '/');
                if (mb_strlen($path) >= 6 && stripos($haystack, $path) !== false) {
                    return true;
                }

                if (! empty($parts['query'])) {
                    parse_str($parts['query'], $queryParams);
                    foreach ($queryParams as $k => $v) {
                        if (is_string($v) && mb_strlen($v) >= 6 && stripos($haystack, $v) !== false) {
                            return true;
                        }
                        if (is_string($k) && mb_strlen($k) >= 4 && stripos($haystack, $k.'=') !== false) {
                            return true;
                        }
                    }
                }
            }
        }

        return false;
    }

    private function send(PressSubmission $s, string $recipient, string $subject, string $text, string $timestamp, ?string $allowedUrl): string
    {
        $leakReason = $this->containsForbiddenPrivateContent($s, $subject, $text, $allowedUrl);
        if ($leakReason !== null) {
            Log::warning('Press submission notification blocked due to private content check', [
                'submission_id' => $s->id,
                'reason' => $leakReason,
            ]);

            return 'private_content_blocked';
        }

        $dedicated = config('press_submissions.mailer') === 'press_notices';
        $from = strtolower(trim((string) config('press_submissions.from_address', self::PRESS_SENDER)));
        if ($dedicated) {
            $smtp = (array) config('press_submissions.smtp', []);
            if ($from === self::PRESS_SENDER && empty($smtp['password'])) {
                $account = \App\Models\MarketingMailAccount::query()->where('email', self::PRESS_SENDER)->where('is_active', true)->first();
                if ($account && filled($account->smtp_password)) {
                    $smtp = ['host' => $account->smtp_host, 'port' => (int) $account->smtp_port,
                        'username' => $account->email, 'password' => $account->smtp_password];
                }
            }
            if ($from !== self::PRESS_SENDER
                || strtolower(trim((string) ($smtp['username'] ?? ''))) !== $from
                || empty($smtp['password'])
                || ($smtp['host'] ?? '') !== 'smtp.gmail.com'
                || (int) ($smtp['port'] ?? 0) !== 465) {
                return 'mailer_identity_mismatch';
            }
            config(['mail.mailers.press_notices' => [
                'transport' => 'smtp', 'scheme' => 'smtps',
                'host' => $smtp['host'], 'port' => (int) $smtp['port'],
                'username' => $smtp['username'], 'password' => $smtp['password'],
                'timeout' => 15,
            ]]);
        } elseif (strtolower(trim((string) config('mail.mailers.'.config('mail.default').'.username'))) === Post::DARTH_VADER_EMAIL) {
            // Never borrow the robot identity when the press transport is missing.
            return 'mailer_identity_mismatch';
        }

        $s->update(['mail_state' => 'sending', 'mail_attempted_at' => now()]);

        try {
            $notice = new PressSubmissionNotice($subject, $text);
            if ($dedicated) {
                $notice->from($from, 'Seven Rock Radio');
                Mail::mailer('press_notices')->to($recipient)->send($notice);
            } else {
                Mail::to($recipient)->send($notice);
            }
        } catch (\Throwable $e) {
            $s->update(['mail_state' => 'requires_review']);
            Log::warning('Press submission notification failed', [
                'submission_id' => $s->id,
                'stage' => $timestamp,
                'exception_type' => get_class($e),
            ]);

            return 'requires_review';
        }

        $s->update([$timestamp => now(), 'mail_state' => 'sent']);

        return 'sent';
    }
}
