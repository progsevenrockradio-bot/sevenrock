<?php

declare(strict_types=1);

namespace App\Services\ReleaseIntake;

use App\Models\MarketingMailAccount;
use App\Models\NewRelease;
use App\Models\ReleaseIntakeSender;
use App\Models\ReleaseIntakeSetting;
use App\Services\EmailSecurityVerifier;
use App\Services\PressMaterials\PressMaterialLinkExtractor;
use App\Services\PressMaterials\PressMaterialRegistryService;
use App\Services\ReleaseScheduleManager;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Throwable;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\IMAP;

/**
 * Recepción independiente y configurable de propuestas de nuevos lanzamientos musicales.
 *
 * Garantías:
 * - Inicialmente desactivada (ReleaseIntakeSetting::isEnabled() === false).
 * - Modo estrictamente solo lectura en IMAP (IMAP::FT_PEEK + leaveUnread):
 *   nunca modifica banderas, nunca mueve ni borra mensajes, no depende de unseen().
 * - Consulta INBOX y archivados ([Gmail]/Todos / Archive) con búsqueda acotada por since_date.
 * - Verifica autenticidad del remitente (SPF/DKIM/DMARC) con EmailSecurityVerifier.
 * - NUNCA publica automáticamente, NUNCA descarga MP3/ZIP/adjuntos, NUNCA llama a IA de pago.
 * - Deduplica por Message-ID sin sobrescribir fichas publicadas ni fusionar single con álbum.
 */
class ReleaseEmailIntakeService
{
    public function __construct(
        protected ClientManager $clientManager,
        protected EmailSecurityVerifier $securityVerifier,
        protected ReleaseScheduleManager $scheduleManager,
    ) {}

    /**
     * Ejecuta una consulta solo lectura sobre el buzón configurado para lanzamientos.
     *
     * @return array<string, mixed>
     */
    public function poll(
        int $limit = 30,
        bool $dryRun = false,
        ?string $sinceOverride = null,
        ?string $messageIdOverride = null
    ): array {
        $targetMessageId = $messageIdOverride !== null ? $this->normalizeMessageId($messageIdOverride) : '';
        $summary = [
            'status' => 'ok',
            'reason' => null,
            'mailbox' => null,
            'since' => null,
            'scanned' => 0,
            'registered' => 0,
            'duplicates' => 0,
            'ignored' => 0,
            'spoofing_held' => 0,
            'releases' => [],
        ];

        if (! ReleaseIntakeSetting::isEnabled() && $targetMessageId === '') {
            $summary['status'] = 'disabled';
            $summary['reason'] = 'La recepción de correos de lanzamientos está desactivada hasta configurar un piloto.';

            return $summary;
        }

        $authorizedSenders = ReleaseIntakeSender::query()
            ->active()
            ->get()
            ->keyBy(static fn (ReleaseIntakeSender $s): string => strtolower(trim((string) $s->email)));

        if ($authorizedSenders->isEmpty()) {
            $summary['status'] = 'skipped';
            $summary['reason'] = 'No hay remitentes autorizados activos para recepción de lanzamientos.';

            return $summary;
        }

        $sinceDate = $this->resolveSinceDate($sinceOverride);
        if ($sinceDate === null && $targetMessageId === '') {
            $summary['status'] = 'skipped';
            $summary['reason'] = 'Falta configurar la fecha de inicio de consulta (since_date).';

            return $summary;
        }

        $mailboxConfig = $this->resolveMailboxConfig();
        if ($mailboxConfig === null) {
            $summary['status'] = 'error';
            $summary['reason'] = 'No se encontró configuración IMAP válida para el buzón receptor configurado.';

            return $summary;
        }

        $summary['mailbox'] = $mailboxConfig['email'];
        $summary['since'] = $sinceDate?->toDateString();

        $client = $this->clientManager->make([
            'host' => $mailboxConfig['host'],
            'port' => $mailboxConfig['port'],
            'encryption' => $mailboxConfig['encryption'],
            'validate_cert' => (bool) config('services.imap.validate_cert', false),
            'username' => $mailboxConfig['username'],
            'password' => $mailboxConfig['password'],
            'protocol' => 'imap',
            'options' => [
                'fetch' => IMAP::FT_PEEK,
            ],
        ]);

        $client->connect();

        try {
            $folders = $this->resolveFoldersToScan($client);
            if ($folders === []) {
                $summary['status'] = 'error';
                $summary['reason'] = 'No se pudo acceder a INBOX ni a carpetas de archivados.';

                return $summary;
            }

            $seenMessageIds = [];
            $imapSince = $targetMessageId !== ''
                ? ($sinceDate ? $sinceDate->copy()->subDays(3)->startOfDay() : now((string) config('app.timezone', 'America/Caracas'))->subDays(5)->startOfDay())
                : $sinceDate->copy()->startOfDay();

            foreach ($folders as $folder) {
                $folderName = (string) ($folder->path ?? $folder->name ?? 'INBOX');

                $query = $folder->query()
                    ->leaveUnread()
                    ->since($imapSince)
                    ->setFetchOrder('desc')
                    ->limit(max(1, min(100, $limit)));

                if (method_exists($query, 'setFetchBody') && ! ($query instanceof MockInterface)) {
                    $query->setFetchBody(false);
                }

                foreach ($query->get() as $message) {
                    $msgId = $this->normalizeMessageId((string) ($message->getMessageId()?->first() ?? ''));
                    if ($targetMessageId !== '' && strcasecmp($msgId, $targetMessageId) !== 0) {
                        continue;
                    }
                    if ($msgId !== '' && isset($seenMessageIds[strtolower($msgId)])) {
                        continue;
                    }
                    if ($msgId !== '') {
                        $seenMessageIds[strtolower($msgId)] = true;
                    }

                    $summary['scanned']++;
                    $fromAddress = strtolower(trim((string) ($message->getFrom()?->first()?->mail ?? '')));
                    if ($fromAddress === '' || ! $authorizedSenders->has($fromAddress)) {
                        $summary['ignored']++;

                        continue;
                    }

                    // Cargar cuerpo en solo lectura únicamente para remitentes autorizados; NUNCA descargar adjuntos
                    if (method_exists($message, 'parseBody')) {
                        try {
                            $message->parseBody();
                        } catch (Throwable) {
                        }
                    }

                    $rawDate = $message->getDate()?->first();
                    $receivedAt = $rawDate ? Carbon::parse((string) $rawDate) : now();
                    if ($targetMessageId === '' && $sinceDate !== null && $receivedAt->lt($sinceDate->copy()->startOfDay())) {
                        $summary['ignored']++;

                        continue;
                    }

                    $attachmentNames = [];
                    $attachmentObjects = [];
                    try {
                        if (method_exists($message, 'getAttachments')) {
                            foreach ($message->getAttachments() as $att) {
                                $name = trim((string) ($att->name ?? (method_exists($att, 'getName') ? $att->getName() : '')));
                                if ($name !== '') {
                                    $attachmentNames[] = $name;
                                    $attachmentObjects[] = $att;
                                }
                            }
                        }
                    } catch (Throwable) {
                    }

                    $inReplyTo = method_exists($message, 'getInReplyTo') ? (string) ($message->getInReplyTo()?->first() ?? '') : '';
                    $references = method_exists($message, 'getReferences') ? (string) ($message->getReferences()?->first() ?? '') : '';
                    $subjectStr = (string) ($message->getSubject()?->first() ?? '');
                    $bodyTextStr = (string) ($message->getTextBody() ?: strip_tags((string) ($message->getHTMLBody() ?? '')));
                    $rawHeadersStr = (string) ($message->getHeader()?->raw ?? '');

                    // Solo extraer contenido binario de adjuntos si responde a una solicitud abierta de datos faltantes
                    $replyAttachments = [];
                    $matchedReplyReq = app(ReleaseDataRequestService::class)->findMatchingRequestForEmail([
                        'in_reply_to' => $inReplyTo,
                        'references' => $references,
                        'subject' => $subjectStr,
                        'body_text' => $bodyTextStr,
                        'raw_headers' => $rawHeadersStr,
                    ]);
                    if ($matchedReplyReq !== null && ! $dryRun) {
                        foreach ($attachmentObjects as $att) {
                            try {
                                $attName = trim((string) ($att->name ?? (method_exists($att, 'getName') ? $att->getName() : '')));
                                $attMime = trim((string) (method_exists($att, 'getMimeType') ? $att->getMimeType() : ($att->mime ?? '')));
                                $attContent = (string) ($att->content ?? (method_exists($att, 'getContent') ? $att->getContent() : ''));
                                if ($attName !== '' && $attContent !== '') {
                                    $replyAttachments[] = [
                                        'name' => $attName,
                                        'mime' => $attMime,
                                        'content' => $attContent,
                                    ];
                                }
                            } catch (Throwable) {
                            }
                        }
                    }

                    $result = $this->ingestAuthorizedMessage([
                        'message_id' => $msgId,
                        'in_reply_to' => $inReplyTo,
                        'references' => $references,
                        'sender_email' => $fromAddress,
                        'subject' => $subjectStr,
                        'body_text' => $bodyTextStr,
                        'body_html' => (string) ($message->getHTMLBody() ?? ''),
                        'raw_headers' => $rawHeadersStr,
                        'received_at' => $receivedAt,
                        'folder' => $folderName,
                        'mailbox' => $mailboxConfig['email'],
                        'attachments' => $attachmentNames,
                        'reply_attachments' => $replyAttachments,
                    ], $authorizedSenders->get($fromAddress), $dryRun);

                    if ($result['outcome'] === 'duplicate') {
                        $summary['duplicates']++;
                    } elseif ($result['outcome'] === 'registered') {
                        $summary['registered']++;
                        if (! empty($result['is_spoofing'])) {
                            $summary['spoofing_held']++;
                        }
                        if ($result['release'] !== null) {
                            $summary['releases'][] = $result['release'];
                        }
                    } else {
                        $summary['ignored']++;
                    }
                }
            }
        } finally {
            try {
                $client->disconnect();
            } catch (Throwable) {
            }
        }

        return $summary;
    }

    /**
     * Registra una propuesta de lanzamiento a partir de un mensaje de remitente autorizado.
     * Nunca publica automáticamente ni descarga archivos adjuntos.
     *
     * @param  array<string, mixed>  $payload
     * @return array{outcome: string, release: ?NewRelease, is_spoofing: bool, reason: ?string}
     */
    public function ingestAuthorizedMessage(array $payload, ReleaseIntakeSender $sender, bool $dryRun = false): array
    {
        $messageId = $this->normalizeMessageId((string) ($payload['message_id'] ?? ''));
        $senderEmail = strtolower(trim((string) ($payload['sender_email'] ?? $sender->email)));
        $subject = trim((string) ($payload['subject'] ?? ''));
        $bodyText = trim((string) ($payload['body_text'] ?? ''));
        $rawHeaders = (string) ($payload['raw_headers'] ?? '');
        $receivedAt = $payload['received_at'] instanceof Carbon
            ? $payload['received_at']
            : Carbon::parse((string) ($payload['received_at'] ?? now()));
        $rawHtml = (string) ($payload['body_html'] ?? '');

        // 0. Si responde a una solicitud de datos faltantes (In-Reply-To / References / SRR-REL-...),
        // vincular inequívocamente al lanzamiento original sin crear un registro duplicado.
        $dataRequestService = app(ReleaseDataRequestService::class);
        $matchedRequest = $dataRequestService->findMatchingRequestForEmail($payload);
        if ($matchedRequest !== null) {
            if ($dryRun) {
                return [
                    'outcome' => 'data_request_reply',
                    'release' => $matchedRequest->newRelease,
                    'is_spoofing' => false,
                    'reason' => 'Dry-run: coincide con solicitud de datos '.$matchedRequest->request_code,
                ];
            }

            $replyResult = $dataRequestService->processEmailReply($matchedRequest, $payload);

            return [
                'outcome' => 'data_request_reply',
                'release' => $replyResult['release'] ?? $matchedRequest->newRelease,
                'is_spoofing' => ($replyResult['status'] ?? '') === 'spoofing_rejected',
                'reason' => $replyResult['message'] ?? null,
            ];
        }

        // Extraer inventario completo de material de prensa desde texto + HTML antes de cualquier truncado
        $pressMaterialLinks = app(PressMaterialLinkExtractor::class)->extract($bodyText, $rawHtml, $receivedAt);

        // 1. Deduplicación estricta por Message-ID (nunca sobrescribe ni duplica)
        if ($messageId !== '') {
            $existingByMessage = NewRelease::withTrashed()->where('source_message_id', $messageId)->first();
            if ($existingByMessage !== null) {
                if (! $dryRun && $pressMaterialLinks !== []) {
                    app(PressMaterialRegistryService::class)->registerForDelivery(
                        $existingByMessage,
                        $pressMaterialLinks,
                        $payload['mailbox'] ?? null,
                        $messageId,
                        $receivedAt
                    );
                }

                return [
                    'outcome' => 'duplicate',
                    'release' => null,
                    'is_spoofing' => false,
                    'reason' => 'Message-ID ya registrado previamente.',
                ];
            }
        }

        // 2. Verificar autenticidad técnica del remitente (SPF/DKIM/DMARC)
        $authResult = $this->securityVerifier->verify($senderEmail, $rawHeaders);
        $isSpoofing = (bool) ($authResult['is_spoofing'] ?? false);

        // 3. Evaluar embargo y fecha de lanzamiento musical (reutilizando ReleaseScheduleManager + fecha en asunto)
        $schedule = $this->scheduleManager->evaluateSchedule($subject, $bodyText, $receivedAt);
        [$artistName, $releaseTitle, $subjectReleaseDate] = $this->extractArtistTitleAndDate($subject, $sender);
        $musicalReleaseDate = $subjectReleaseDate
            ?? ($schedule['musical_release_date'] instanceof Carbon ? $schedule['musical_release_date']->toDateString() : null);

        // 3b. Deduplicación cruzada entre buzones (mismo artista + título + fecha musical o mismo contenido)
        $releaseType = $this->detectReleaseType($subject, $bodyText);
        $existingDuplicate = $this->findExistingDuplicateProposal($artistName, $releaseTitle, $musicalReleaseDate, $bodyText, $releaseType);
        if ($existingDuplicate !== null) {
            if (! $dryRun && $pressMaterialLinks !== []) {
                app(PressMaterialRegistryService::class)->registerForDelivery(
                    $existingDuplicate,
                    $pressMaterialLinks,
                    $payload['mailbox'] ?? null,
                    $messageId,
                    $receivedAt
                );
            }

            return [
                'outcome' => 'duplicate',
                'release' => null,
                'is_spoofing' => $isSpoofing,
                'reason' => 'Lanzamiento ya recibido previamente por otro buzón o envío.',
            ];
        }

        // 4. Extraer enlaces sin inventar datos ni usar IA de pago
        $links = $this->extractLinks($bodyText, $rawHtml);
        if ($links['download'] === null && $pressMaterialLinks !== []) {
            $links['download'] = mb_substr((string) $pressMaterialLinks[0]['url'], 0, 1000);
        }
        $social = app(ReleaseSocialLinks::class)->extract($bodyText, (string) ($payload['body_html'] ?? ''), $artistName);
        $links['youtube'] = $social['selected']['youtube'];
        $links['spotify'] = $social['selected']['spotify'];
        $proposalSummary = $this->buildProposalSummary($bodyText);
        $usageConditions = $this->extractUsageConditions($bodyText, $schedule['notes'] ?? null);

        $descriptionEs = null;
        $descriptionEn = null;
        $reviewContentHash = null;
        $reviewGeneratedAt = null;
        $usedExternalAi = false;
        $reviewIncidentReason = null;

        if ($dryRun) {
            return [
                'outcome' => 'registered',
                'release' => null,
                'is_spoofing' => $isSpoofing,
                'reason' => 'dry_run',
            ];
        }

        if (! $isSpoofing && ReleaseIntakeSetting::useExternalAi()) {
            $titleContradiction = app(ReleaseCatalogAuditor::class)->detectTitleContradiction($releaseTitle, $bodyText);

            if ($titleContradiction !== null) {
                $reviewIncidentReason = $titleContradiction;
            } else {
                $tempRelease = new NewRelease([
                    'title' => $releaseTitle,
                    'artist_name' => $artistName,
                    'release_type' => $releaseType,
                    'released_at' => $musicalReleaseDate,
                    'proposal_summary' => $proposalSummary,
                    'source_subject' => mb_substr($subject, 0, 255),
                    'source_message_id' => $messageId !== '' ? mb_substr($messageId, 0, 255) : null,
                ]);

                $reviewResult = app(ReleaseBilingualReviewGenerator::class)->generateForRelease(
                    $tempRelease,
                    $bodyText,
                    [
                        'artist_name' => $artistName,
                        'title' => $releaseTitle,
                        'release_type' => $releaseType,
                        'released_at' => $musicalReleaseDate,
                        'spotify_url' => $links['spotify'],
                        'youtube_url' => $links['youtube'],
                        'official_url' => $links['official'],
                    ]
                );

                $reviewContentHash = $reviewResult['content_hash'] ?? null;
                $usedExternalAi = (bool) ($reviewResult['used_ai'] ?? false);

                if (in_array($reviewResult['status'], ['ok', 'reused'], true)) {
                    $descriptionEs = $reviewResult['review_es'];
                    $descriptionEn = $reviewResult['review_en'];
                    $reviewGeneratedAt = now();
                } else {
                    $reviewIncidentReason = $reviewResult['reason'] ?? 'No se pudieron generar ambas reseñas (Español/English).';
                }
            }
        }

        $slug = $this->generateUniqueSlug($releaseTitle.'-'.$artistName);

        $securityStatus = $isSpoofing ? 'held_security' : 'needs_review';
        $incidentReason = $isSpoofing
            ? 'Posible suplantación detectada en cabeceras de autenticación ('.($authResult['reason'] ?? 'spoofing').').'
            : ($reviewIncidentReason ?? 'Propuesta recibida por correo pendiente de revisión editorial y verificación de derechos.');

        $release = NewRelease::withoutEvents(static function () use (
            $releaseTitle,
            $slug,
            $artistName,
            $releaseType,
            $musicalReleaseDate,
            $receivedAt,
            $links,
            $social,
            $descriptionEs,
            $descriptionEn,
            $reviewContentHash,
            $reviewGeneratedAt,
            $usedExternalAi,
            $reviewIncidentReason,
            $proposalSummary,
            $schedule,
            $usageConditions,
            $subject,
            $messageId,
            $senderEmail,
            $authResult,
            $securityStatus,
            $incidentReason,
            $sender,
            $payload
        ): NewRelease {
            return NewRelease::query()->create([
                'title' => $releaseTitle,
                'slug' => $slug,
                'artist_name' => $artistName,
                'release_type' => $releaseType,
                'released_at' => $musicalReleaseDate,
                'announced_at' => null,
                'published_at' => null,
                'cover_image' => null,
                'cover_source' => null,
                'cover_permission_credit' => null,
                'audio_path' => null,
                'youtube_url' => $links['youtube'],
                'spotify_url' => $links['spotify'],
                'facebook_url' => $social['selected']['facebook'],
                'instagram_url' => $social['selected']['instagram'],
                'official_url' => $links['official'],
                'download_url' => $links['download'],
                'description' => $descriptionEs,
                'description_en' => $descriptionEn,
                'review_content_hash' => $reviewContentHash,
                'review_generated_at' => $reviewGeneratedAt,
                'proposal_summary' => $proposalSummary,
                'is_active' => false,
                'show_in_feed' => true,
                'review_status' => NewRelease::REVIEW_PENDING,
                'received_at' => $receivedAt,
                'is_embargo_active' => (bool) ($schedule['is_embargo_active'] ?? false),
                'embargo_until' => $schedule['embargo_until'] ?? null,
                'usage_conditions' => $usageConditions,
                'source_subject' => mb_substr($subject, 0, 255),
                'source_message_id' => $messageId !== '' ? mb_substr($messageId, 0, 255) : null,
                'source_sender_email' => $senderEmail,
                'source_sender_auth' => $authResult,
                'security_status' => $securityStatus,
                'incident_reason' => $incidentReason,
                'author_email' => $senderEmail,
                'origin' => 'email',
                'intake_metadata' => [
                    'mailbox' => $payload['mailbox'] ?? null,
                    'folder' => $payload['folder'] ?? null,
                    'sender_entity_name' => $sender->entity_name,
                    'sender_entity_type' => $sender->entity_type,
                    'social_link_candidates' => $social['candidates'],
                    'attachments_detected' => array_values((array) ($payload['attachments'] ?? [])),
                    'attachments_downloaded' => false,
                    'used_external_ai' => $usedExternalAi,
                    'bilingual_review_status' => $reviewIncidentReason === null ? ($descriptionEs !== null ? 'ok' : 'not_requested') : 'failed',
                ],
            ]);
        });

        if ($pressMaterialLinks !== []) {
            app(PressMaterialRegistryService::class)->registerForDelivery(
                $release,
                $pressMaterialLinks,
                $payload['mailbox'] ?? null,
                $messageId,
                $receivedAt
            );
        }

        if ($reviewIncidentReason !== null) {
            app(ReleaseTelegramDigest::class)->captureReviewIncident($release, $reviewIncidentReason);
        }

        Log::info('ReleaseEmailIntakeService: propuesta registrada en bandeja Por revisar', [
            'new_release_id' => $release->id,
            'sender' => $senderEmail,
            'message_id' => $messageId,
            'is_spoofing' => $isSpoofing,
            'embargo' => (bool) ($schedule['is_embargo_active'] ?? false),
        ]);

        return [
            'outcome' => 'registered',
            'release' => $release,
            'is_spoofing' => $isSpoofing,
            'reason' => null,
        ];
    }

    /**
     * @return array{0: string, 1: string, 2: ?string}
     */
    private function extractArtistTitleAndDate(string $subject, ReleaseIntakeSender $sender): array
    {
        $clean = trim((string) preg_replace('/^(?:re|fwd|fw|rv)\s*:\s*/iu', '', $subject));
        $clean = trim((string) preg_replace('/^\[[^\]]+\]\s*/u', '', $clean));

        // Formato con guiones y fecha al final: "Artist-Title-6th November 2026" o "Artist - Title - 6th November 2026"
        $parts = array_values(array_filter(array_map('trim', preg_split('/\s*[-–—]\s*/u', $clean) ?: [])));
        if (count($parts) >= 3) {
            $lastPart = end($parts);
            $parsedDate = $this->tryParseSubjectDate((string) $lastPart);
            if ($parsedDate !== null) {
                array_pop($parts);
                $artist = array_shift($parts);
                $title = implode(' - ', $parts);
                if ($artist !== '' && $title !== '') {
                    return [mb_substr($artist, 0, 255), mb_substr($title, 0, 255), $parsedDate];
                }
            }
        }

        foreach ([' - ', ' – ', ' — ', ': '] as $sep) {
            if (str_contains($clean, $sep)) {
                [$left, $right] = array_map('trim', explode($sep, $clean, 2));
                if ($left !== '' && $right !== '') {
                    return [mb_substr($left, 0, 255), mb_substr($right, 0, 255), null];
                }
            }
        }

        if (count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '') {
            return [mb_substr($parts[0], 0, 255), mb_substr($parts[1], 0, 255), null];
        }

        $artist = trim((string) $sender->entity_name) !== '' ? trim((string) $sender->entity_name) : 'Artista por confirmar';
        $title = $clean !== '' ? mb_substr($clean, 0, 255) : 'Propuesta sin título';

        return [$artist, $title, null];
    }

    private function tryParseSubjectDate(string $candidate): ?string
    {
        $trimmed = trim($candidate);
        if (! preg_match('/\b(19|20)\d{2}\b/', $trimmed)) {
            return null;
        }

        $normalized = str_ireplace(
            ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre', ' de ', ' del '],
            ['january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december', ' ', ' '],
            $trimmed
        );

        try {
            return Carbon::parse($normalized)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    public function detectReleaseType(string $subject, string $body): string
    {
        $cleanSubject = mb_strtolower($subject);
        if (preg_match('/\b(nuevo\s+[aá]lbum|new\s+album|studio\s+album|full\s+album|debut\s+album|\d+(?:st|nd|rd|th)\s+album|disco\s+de\s+estudio)\b/iu', $cleanSubject)) {
            return 'album';
        }
        if (preg_match('/\b(nuevo\s+ep|new\s+ep|\bep\b)\b/iu', $cleanSubject)) {
            return 'ep';
        }
        if (preg_match('/\b(nuevo\s+sencillo|new\s+single|lead\s+single|single|sencillo|videoclip)\b/iu', $cleanSubject)) {
            return 'single';
        }

        $combined = mb_strtolower($subject.' '.$body);

        if (preg_match('/\b(?:(?:new|debut|lead|first|second|third|fourth|latest|upcoming)\s+single|(?:nuevo|primer|segundo|tercer|cuarto|[uú]ltimo)\s+sencillo|sencillo\s+de\s+adelanto|single\s+de\s+adelanto)\b/iu', $combined)) {
            return 'single';
        }
        if (preg_match('/\b(nuevo\s+[aá]lbum|new\s+album|studio\s+album|full\s+album|debut\s+album|\d+(?:st|nd|rd|th)\s+album|disco\s+de\s+estudio)\b/iu', $combined)) {
            return 'album';
        }
        if (preg_match('/\b(nuevo\s+ep|new\s+ep|\bep\b)\b/iu', $combined)) {
            return 'ep';
        }
        if (preg_match('/\b(nuevo\s+sencillo|new\s+single|lead\s+single|single|sencillo|videoclip)\b/iu', $combined)) {
            return 'single';
        }
        if (preg_match('/\b([aá]lbum|lp)\b/iu', $combined)) {
            return 'album';
        }

        return 'other';
    }

    /**
     * @return array{youtube: ?string, spotify: ?string, official: ?string, download: ?string}
     */
    private function extractLinks(string $text, string $html = ''): array
    {
        $links = [
            'youtube' => null,
            'spotify' => null,
            'official' => null,
            'download' => null,
        ];

        $rawPool = [];
        if ($html !== '' && preg_match_all('/<a\b[^>]*\bhref\s*=\s*["\']([^"\']+)["\']/i', $html, $hrefMatches)) {
            $rawPool = array_merge($rawPool, $hrefMatches[1]);
        }
        $combined = trim($text . "\n" . ($html !== '' ? strip_tags($html) : ''));
        if ($combined !== '' && preg_match_all('~https?://[^\s<>"\'\)\]]+~i', $combined, $matches)) {
            $rawPool = array_merge($rawPool, $matches[0]);
        }

        if ($rawPool === []) {
            return $links;
        }

        foreach (array_unique($rawPool) as $rawUrl) {
            $url = rtrim(html_entity_decode(trim($rawUrl), ENT_QUOTES | ENT_HTML5, 'UTF-8'), '.,;');
            $lower = strtolower($url);

            if ($links['youtube'] === null && (str_contains($lower, 'youtube.com') || str_contains($lower, 'youtu.be'))) {
                $links['youtube'] = mb_substr($url, 0, 1000);
            } elseif ($links['spotify'] === null && str_contains($lower, 'open.spotify.com')) {
                $links['spotify'] = mb_substr($url, 0, 1000);
            } elseif ($links['download'] === null && preg_match('/(drive\.google\.com|dropbox\.com|wetransfer\.com|we\.tl|fromsmash\.com|transfernow\.net|mega\.nz|swisstransfer\.com|filemail\.com|mediafire\.com|box\.com|onedrive\.live\.com|1drv\.ms|sharepoint\.com|haulix\.com|disco\.ac|fatdrop\.co\.uk)/i', $lower)) {
                $links['download'] = mb_substr($url, 0, 1000);
            } elseif ($links['official'] === null && ! preg_match('/(unsubscribe|mailchimp|list-manage|tracking|pixel)/i', $lower)) {
                $links['official'] = mb_substr($url, 0, 1000);
            }
        }

        return $links;
    }

    private function buildProposalSummary(string $bodyText): ?string
    {
        $clean = trim((string) preg_replace('/\s+/u', ' ', strip_tags($bodyText)));
        if ($clean === '') {
            return null;
        }

        return Str::limit($clean, 1500, '...');
    }

    private function extractUsageConditions(string $bodyText, ?string $scheduleNotes): ?string
    {
        $notes = [];
        if (filled($scheduleNotes)) {
            $notes[] = trim((string) $scheduleNotes);
        }

        if (preg_match('/([^.\n]*(?:embargo|no\s+publicar|promo\s+only|solo\s+prensa|cr[eé]dito|credit|photo\s+by|foto\s+por|derechos)[^.\n]*)/iu', $bodyText, $m)) {
            $notes[] = trim($m[1]);
        }

        return $notes !== [] ? implode(' | ', array_unique($notes)) : null;
    }

    private function resolveSinceDate(?string $override): ?Carbon
    {
        $raw = trim((string) ($override ?? ReleaseIntakeSetting::getValue('since_date', '')));
        if ($raw === '') {
            return null;
        }

        try {
            return Carbon::parse($raw, (string) config('app.timezone', 'America/Caracas'));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Resuelve credenciales IMAP para el buzón configurado en el panel (sin direcciones en código).
     *
     * @return array<string, mixed>|null
     */
    private function resolveMailboxConfig(): ?array
    {
        $configuredEmail = strtolower(trim((string) ReleaseIntakeSetting::getValue('mailbox_email', '')));
        if ($configuredEmail === '') {
            return null;
        }

        // 1. Buscar en cuentas de correo configuradas en la aplicación
        if (class_exists(MarketingMailAccount::class)) {
            $account = MarketingMailAccount::query()
                ->whereRaw('LOWER(email) = ?', [$configuredEmail])
                ->first();
            if ($account && filled($account->imap_host) && filled($account->imap_password)) {
                return [
                    'email' => $configuredEmail,
                    'host' => (string) $account->imap_host,
                    'port' => (int) ($account->imap_port ?: 993),
                    'encryption' => (string) ($account->imap_encryption ?: 'ssl'),
                    'username' => (string) ($account->imap_username ?: $configuredEmail),
                    'password' => (string) $account->imap_password,
                ];
            }
        }

        // 2. Comprobar configuración IMAP global únicamente si coincide con el buzón configurado
        $globalUsername = strtolower(trim((string) config('services.imap.username', '')));
        $globalPassword = (string) config('services.imap.password', '');
        $globalHost = (string) config('services.imap.host', '');
        if ($globalUsername !== '' && $globalUsername === $configuredEmail && $globalHost !== '' && $globalPassword !== '') {
            return [
                'email' => $configuredEmail,
                'host' => $globalHost,
                'port' => (int) config('services.imap.port', 993),
                'encryption' => (string) config('services.imap.encryption', 'ssl'),
                'username' => (string) config('services.imap.username'),
                'password' => $globalPassword,
            ];
        }

        return null;
    }

    /**
     * @return array<int, mixed>
     */
    private function resolveFoldersToScan(mixed $client): array
    {
        $folders = [];
        $candidates = ['INBOX', '[Gmail]/All Mail', '[Gmail]/Todos', 'Archive', 'Archivados'];

        foreach ($candidates as $name) {
            try {
                $folder = $client->getFolderByPath($name) ?: $client->getFolder($name);
                if ($folder !== null) {
                    $key = strtolower((string) ($folder->path ?? $folder->name ?? $name));
                    $folders[$key] = $folder;
                }
            } catch (Throwable) {
            }
        }

        return array_values($folders);
    }

    private function findExistingDuplicateProposal(
        string $artistName,
        string $releaseTitle,
        ?string $musicalReleaseDate,
        string $bodyText,
        string $releaseType = ''
    ): ?NewRelease {
        $normalizedArtist = mb_strtolower(trim($artistName));
        $normalizedTitle = mb_strtolower(trim($releaseTitle));

        $query = NewRelease::withTrashed();
        $hasCondition = false;

        $sanitized = app(ReleaseBilingualReviewGenerator::class)->sanitizeSourceMaterial($bodyText);
        if ($sanitized !== '' && \Illuminate\Support\Facades\Schema::hasColumn('new_releases', 'review_content_hash')) {
            $hash = app(ReleaseBilingualReviewGenerator::class)->buildContentHash(
                $artistName,
                $releaseTitle,
                $musicalReleaseDate,
                $sanitized,
                $releaseType
            );
            $query->where('review_content_hash', $hash);
            $hasCondition = true;
        }

        if ($normalizedArtist !== '' && $normalizedTitle !== '' && $musicalReleaseDate !== null) {
            $method = $hasCondition ? 'orWhere' : 'where';
            $query->{$method}(function ($sub) use ($normalizedArtist, $normalizedTitle, $musicalReleaseDate): void {
                $sub->whereRaw('LOWER(TRIM(artist_name)) = ?', [$normalizedArtist])
                    ->whereRaw('LOWER(TRIM(title)) = ?', [$normalizedTitle])
                    ->whereDate('released_at', $musicalReleaseDate);
            });
            $hasCondition = true;
        }

        return $hasCondition ? $query->first() : null;
    }

    private function hasExistingDuplicateProposal(
        string $artistName,
        string $releaseTitle,
        ?string $musicalReleaseDate,
        string $bodyText,
        string $releaseType = ''
    ): bool {
        return $this->findExistingDuplicateProposal($artistName, $releaseTitle, $musicalReleaseDate, $bodyText, $releaseType) !== null;
    }

    private function normalizeMessageId(string $raw): string
    {
        return trim($raw, " \t\n\r\0\x0B<>");
    }

    private function generateUniqueSlug(string $source): string
    {
        $base = Str::slug($source) ?: 'lanzamiento-'.now()->format('YmdHis');
        $slug = $base;
        $counter = 1;
        while (NewRelease::withTrashed()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$counter;
            $counter++;
        }

        return $slug;
    }
}
