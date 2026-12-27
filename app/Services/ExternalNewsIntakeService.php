<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\BandNewsBrief;
use App\Models\EmailPostSanitizedMeta;
use App\Models\EmailSenderSource;
use App\Models\ExternalNewsIngestion;
use App\Models\ExternalNewsMailboxCursor;
use App\Models\MarketingMailAccount;
use App\Models\Post;
use App\Models\PostTaxonomy;
use App\Models\ThemeSetting;
use App\Services\PressMaterials\PressMaterialLinkExtractor;
use App\Services\PressMaterials\PressMaterialRegistryService;
use App\Support\EditorialStyleGuide;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Webklex\PHPIMAP\ClientManager;

/**
 * Orquestador único e independiente para noticias externas recibidas en los buzones
 * editoriales (sevenrockradio@gmail.com y press.sevenrockradio@gmail.com).
 *
 * Mantiene estrictamente separados el circuito de Darth Vader (--only-dv1),
 * programas externos/podcasts (external-programs:poll) y lanzamientos (NewRelease).
 */
class ExternalNewsIntakeService
{
    public const EDITORIAL_MAILBOXES = [
        'press.sevenrockradio@gmail.com',
        'sevenrockradio@gmail.com',
    ];

    public const DEFAULT_EFFECTIVE_DAILY_POSTS_LIMIT = 8;

    public function __construct(
        protected EmailContentSanitizer $sanitizer,
        protected EmailSenderSourceResolver $sourceResolver,
        protected EmailSecurityVerifier $securityVerifier,
        protected ExternalNewsMessageEvaluator $evaluator,
        protected ExternalNewsDeduplicator $deduplicator,
        protected EditorialCorrectionClassifier $correctionClassifier,
        protected EditorialCorrelator $correlator,
        protected EditorialIncidentManager $incidentManager,
        protected ReleaseScheduleManager $scheduleManager,
        protected EditorialAiPipeline $aiPipeline,
        protected PostImageResolver $imageResolver,
        protected EmailSafetyValidator $safetyValidator,
        protected PromotionalAutoPublishPolicy $promoPolicy,
        protected ExternalNewsPublicationNotifier $notifier,
        protected EditorialTelegramDigestService $telegramDigest,
        protected AiUsageTracker $usageTracker
    ) {}

    /**
     * Audita el estado de conexión de los buzones sin exponer contraseñas ni tokens.
     *
     * @return array<string, array{email: string, connected: bool, source: string, has_imap: bool, has_smtp: bool, last_uid: int}>
     */
    public function inspectMailboxConfiguration(?ThemeSetting $settings = null): array
    {
        $settings ??= ThemeSetting::current();
        $accounts = MarketingMailAccount::query()
            ->where('is_active', true)
            ->get()
            ->keyBy(fn (MarketingMailAccount $a): string => strtolower(trim($a->email)));

        $cursors = Schema::hasTable('external_news_mailbox_cursors')
            ? ExternalNewsMailboxCursor::query()->get()->keyBy('mailbox')
            : collect();

        $themeImapUser = strtolower(trim((string) ($settings->imap_username ?: config('services.imap.username') ?: '')));
        $themeHasImapPass = trim((string) ($settings->imap_password ?: config('services.imap.password') ?: '')) !== '';

        $result = [];
        foreach (self::EDITORIAL_MAILBOXES as $mailbox) {
            $lastUid = (int) ($cursors->get($mailbox)?->last_uid ?? 0);

            if ($accounts->has($mailbox)) {
                /** @var MarketingMailAccount $acc */
                $acc = $accounts->get($mailbox);
                $hasImap = ! empty($acc->imap_password);
                $hasSmtp = ! empty($acc->smtp_password);
                $result[$mailbox] = [
                    'email'     => $mailbox,
                    'connected' => $hasImap,
                    'source'    => 'marketing_mail_accounts',
                    'has_imap'  => $hasImap,
                    'has_smtp'  => $hasSmtp,
                    'last_uid'  => $lastUid,
                    'host'      => $acc->imap_host ?: config('services.imap.host', 'imap.gmail.com'),
                    'port'      => (int) ($acc->imap_port ?: config('services.imap.port', 993)),
                    'encryption'=> $acc->imap_encryption ?: config('services.imap.encryption', 'ssl'),
                    'password'  => $acc->imap_password,
                ];
            } elseif ($themeImapUser === $mailbox && $themeHasImapPass) {
                $result[$mailbox] = [
                    'email'     => $mailbox,
                    'connected' => true,
                    'source'    => 'theme_settings_fallback',
                    'has_imap'  => true,
                    'has_smtp'  => false,
                    'last_uid'  => $lastUid,
                    'host'      => config('services.imap.host', 'imap.gmail.com'),
                    'port'      => (int) config('services.imap.port', 993),
                    'encryption'=> config('services.imap.encryption', 'ssl'),
                    'password'  => trim((string) ($settings->imap_password ?: config('services.imap.password'))),
                ];
            } else {
                $result[$mailbox] = [
                    'email'     => $mailbox,
                    'connected' => false,
                    'source'    => 'missing',
                    'has_imap'  => false,
                    'has_smtp'  => false,
                    'last_uid'  => $lastUid,
                    'host'      => 'imap.gmail.com',
                    'port'      => 993,
                    'encryption'=> 'ssl',
                    'password'  => null,
                ];
            }
        }

        return $result;
    }

    /**
     * Consulta los buzones conectados vía IMAP mediante recorrido incremental por cursor/UID,
     * recuperando pendientes de rondas anteriores de forma independiente.
     *
     * @return array{
     *   mailboxes_checked: int,
     *   missing_mailboxes: array<int, string>,
     *   results: array<string, int>,
     *   published: array<int, array<string, mixed>>,
     *   incidents: array<int, array<string, mixed>>,
     *   dry_run_items: array<int, array<string, mixed>>,
     *   pending_recovery: array<string, int>,
     * }
     */
    public function pollMailboxes(bool $dryRun = false, ?int $batchSize = 25, ?string $onlyMailbox = null): array
    {
        $settings = ThemeSetting::current();
        $startedAt = $settings->external_news_intake_started_at;
        $sinceDate = $startedAt ? $startedAt->copy()->startOfDay() : now()->startOfDay();
        $chunkSize = max(1, (int) ($batchSize ?? 25));

        $summaryCounts = [
            'processed'   => 0,
            'published'   => 0,
            'briefs'      => 0,
            'duplicates'  => 0,
            'incidents'   => 0,
            'held'        => 0,
            'deferred'    => 0,
            'historical'  => 0,
        ];
        $tgPublished = [];
        $tgPending = [];
        $dryRunItems = [];

        $pendingRecovery = [
            'retried'             => 0,
            'resolved'            => 0,
            'still_deferred'      => 0,
            'notifications_retry' => 0,
        ];

        if (! $dryRun) {
            if (Schema::hasTable('band_news_briefs')) {
                BandNewsBrief::expireElapsed();
            }

            $recovered = $this->retryPendingIngestions($settings);
            $pendingRecovery['retried'] = $recovered['retried'];
            $pendingRecovery['resolved'] = $recovered['resolved'];
            $pendingRecovery['still_deferred'] = $recovered['still_deferred'];
            foreach ($recovered['outcomes'] as $res) {
                $this->accumulateOutcome($res, $summaryCounts, $tgPublished, $tgPending);
            }

            $notifRetry = $this->notifier->retryPendingOrStaleNotifications();
            $pendingRecovery['notifications_retry'] = $notifRetry['retried'];
        }

        $configs = $this->inspectMailboxConfiguration($settings);
        $missing = [];
        $checked = 0;

        foreach ($configs as $mailbox => $cfg) {
            if ($onlyMailbox !== null && strtolower($onlyMailbox) !== $mailbox) {
                continue;
            }
            if (! $cfg['connected'] || empty($cfg['password'])) {
                $missing[] = $mailbox;
                continue;
            }

            $checked++;

            try {
                $cm = app(ClientManager::class);
                $client = $cm->make([
                    'host'          => $cfg['host'],
                    'port'          => $cfg['port'],
                    'encryption'    => $cfg['encryption'],
                    'validate_cert' => config('services.imap.validate_cert', false),
                    'username'      => $mailbox,
                    'password'      => $cfg['password'],
                    'protocol'      => 'imap',
                ]);
                $client->connect();

                $inbox = $client->getFolder('INBOX');
                if (! $inbox) {
                    continue;
                }

                $cursor = null;
                if (Schema::hasTable('external_news_mailbox_cursors')) {
                    $cursor = $dryRun
                        ? (ExternalNewsMailboxCursor::query()->where('mailbox', $mailbox)->first()
                            ?? new ExternalNewsMailboxCursor(['mailbox' => $mailbox, 'last_uid' => 0, 'uid_validity' => null]))
                        : ExternalNewsMailboxCursor::query()->firstOrCreate(['mailbox' => $mailbox], ['last_uid' => 0]);
                }

                // Leer UIDVALIDITY del buzón sin alterar flags UNSEEN/SEEN
                $currentUidValidity = null;
                try {
                    if (is_callable([$inbox, 'status'])) {
                        $folderStatus = $inbox->status();
                        if (is_array($folderStatus) && isset($folderStatus['uidvalidity'])) {
                            $currentUidValidity = (int) $folderStatus['uidvalidity'];
                        }
                    } elseif (is_callable([$inbox, 'examine'])) {
                        $examine = $inbox->examine();
                        if (is_array($examine) && isset($examine['uidvalidity'])) {
                            $currentUidValidity = (int) $examine['uidvalidity'];
                        }
                    }
                } catch (\Throwable) {
                    $currentUidValidity = null;
                }

                $effectiveLastUid = (int) ($cursor?->last_uid ?? 0);
                $storedUidValidity = $cursor?->uid_validity !== null ? (int) $cursor->uid_validity : null;
                if ($currentUidValidity !== null && $storedUidValidity !== null && $currentUidValidity !== $storedUidValidity) {
                    // Reinicio de numeración IMAP detectado: empezar desde UID 0 para no perder correos
                    $effectiveLastUid = 0;
                    if ($cursor && ! $dryRun && $cursor->exists) {
                        $cursor->forceFill([
                            'last_uid'     => 0,
                            'uid_validity' => $currentUidValidity,
                        ])->save();
                    }
                } elseif ($cursor && ! $dryRun && $currentUidValidity !== null && $storedUidValidity === null && $cursor->exists) {
                    $cursor->forceFill(['uid_validity' => $currentUidValidity])->save();
                }

                // Consulta incremental real en servidor IMAP acotada a $chunkSize por ronda (conservar leídos)
                $query = $inbox->query()->since($sinceDate);
                $query = $this->applyIncrementalUidFilter($query, $effectiveLastUid);
                if (is_callable([$query, 'setFetchOrder'])) {
                    $query = $query->setFetchOrder('asc');
                }
                if (is_callable([$query, 'limit'])) {
                    $query = $query->limit($chunkSize, 1);
                }
                $allMessages = $query->get();

                $orderedPayloads = [];
                foreach ($allMessages as $message) {
                    $mapped = $this->mapImapMessage($mailbox, $message);
                    $uid = (int) ($mapped['uid'] ?? 0);
                    if ($effectiveLastUid > 0 && $uid > 0 && $uid <= $effectiveLastUid) {
                        continue;
                    }
                    $orderedPayloads[] = $mapped;
                }

                usort($orderedPayloads, static function (array $a, array $b): int {
                    $ua = (int) ($a['uid'] ?? 0);
                    $ub = (int) ($b['uid'] ?? 0);
                    if ($ua > 0 && $ub > 0 && $ua !== $ub) {
                        return $ua <=> $ub;
                    }

                    $ta = $a['received_at'] instanceof Carbon ? $a['received_at']->getTimestamp() : 0;
                    $tb = $b['received_at'] instanceof Carbon ? $b['received_at']->getTimestamp() : 0;

                    return $ta <=> $tb;
                });

                // Procesar estrictamente hasta $chunkSize en esta ronda para acotar el trabajo por ejecución
                $roundPayloads = array_slice($orderedPayloads, 0, $chunkSize);
                foreach ($roundPayloads as $payload) {
                    if ($dryRun) {
                        $dryRes = $this->processIncomingMessage($payload, $settings, dryRun: true);
                        $dryRunItems[] = $dryRes;
                        $summaryCounts['processed']++;
                        continue;
                    }

                    $res = $this->processIncomingMessage($payload, $settings, dryRun: false);
                    $this->accumulateOutcome($res, $summaryCounts, $tgPublished, $tgPending);

                    if ($cursor) {
                        $uid = (int) ($payload['uid'] ?? 0);
                        if ($uid > (int) $cursor->last_uid) {
                            $cursor->last_uid = $uid;
                        }
                        if ($currentUidValidity !== null) {
                            $cursor->uid_validity = $currentUidValidity;
                        }
                        if ($payload['received_at'] instanceof Carbon) {
                            $cursor->last_internal_date = $this->parseDate($payload['received_at']);
                        }
                        $cursor->last_polled_at = now();
                        $cursor->save();
                    }
                }

                if ($cursor && ! $dryRun && $roundPayloads === []) {
                    $cursor->forceFill([
                        'uid_validity'   => $currentUidValidity ?? $cursor->uid_validity,
                        'last_polled_at' => now(),
                    ])->save();
                }
            } catch (\Throwable $e) {
                $queryRejected = $e instanceof \Webklex\PHPIMAP\Exceptions\ImapBadRequestException;
                Log::error("ExternalNewsIntakeService: fallo consultando {$mailbox}.", ['error' => $e->getMessage()]);
                $tgPending[] = [
                    'title'  => $queryRejected ? "Consulta IMAP rechazada en buzón {$mailbox}" : "Error de conexión en buzón {$mailbox}",
                    'reason' => Str::limit($e->getMessage(), 180),
                    'action' => $queryRejected
                        ? 'Revisar la sintaxis de la consulta IMAP del importador; este error no indica una contraseña incorrecta.'
                        : 'Revisar conexión y credenciales IMAP en MarketingMailAccount.',
                ];
            }
        }

        if (! $dryRun && ($tgPublished !== [] || $tgPending !== [])) {
            $this->telegramDigest->notifyPromotionalSummary([
                'run_key'   => 'external_news:' . now()->format('Y-m-d-H'),
                'published' => $tgPublished,
                'pending'   => $tgPending,
            ]);
        }

        return [
            'mailboxes_checked' => $checked,
            'missing_mailboxes' => $missing,
            'results'           => $summaryCounts,
            'published'         => $tgPublished,
            'incidents'         => $tgPending,
            'dry_run_items'     => $dryRunItems,
            'pending_recovery'  => $pendingRecovery,
        ];
    }

    /**
     * Recupera de forma independiente ingestas pendientes por límite, contención de bloqueo o
     * embargos cuyo plazo ya ha vencido (incluso varios días después de la recepción original).
     *
     * @return array{retried: int, resolved: int, still_deferred: int, outcomes: array<int, array<string, mixed>>}
     */
    public function retryPendingIngestions(?ThemeSetting $settings = null, int $limit = 30): array
    {
        $settings ??= ThemeSetting::current();
        $cutoff = $settings->external_news_intake_started_at?->copy()->setTimezone(config('app.timezone', 'UTC'));
        $retried = 0;
        $resolved = 0;
        $stillDeferred = 0;
        $outcomes = [];

        $candidates = ExternalNewsIngestion::query()
            ->whereIn('result_status', ['deferred_limit', 'deferred_lock', 'held_embargo'])
            ->when($cutoff !== null, function ($q) use ($cutoff) {
                $q->where(function ($inner) use ($cutoff) {
                    $inner->where('received_at', '>=', $cutoff)
                          ->orWhere(function ($noRec) use ($cutoff) {
                              $noRec->whereNull('received_at')->where('created_at', '>=', $cutoff);
                          });
                });
            })
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($candidates as $ingestion) {
            if ($ingestion->result_status === 'held_embargo' && ! $this->deduplicator->isEmbargoElapsedForIngestion($ingestion)) {
                continue;
            }

            $payload = data_get($ingestion->details, 'retry_payload');
            if (! is_array($payload) || empty($payload)) {
                continue;
            }

            $cachedStage1 = data_get($ingestion->details, 'stage1_result');
            if (is_array($cachedStage1)) {
                $payload['cached_stage1'] = $cachedStage1;
            }
            $retried++;
            $res = $this->processIncomingMessage($payload, $settings, dryRun: false);
            $outcomes[] = $res;

            $status = (string) ($res['status'] ?? '');
            if (in_array($status, ['deferred_limit', 'deferred_lock', 'held_embargo'], true)) {
                $stillDeferred++;
            } else {
                $resolved++;
            }
        }

        return [
            'retried'        => $retried,
            'resolved'       => $resolved,
            'still_deferred' => $stillDeferred,
            'outcomes'       => $outcomes,
        ];
    }

    /**
     * Procesa (o simula con dryRun=true) un mensaje individual en el circuito unificado de noticias externas.
     *
     * @param array<string, mixed> $messageData
     * @return array<string, mixed>
     */
    public function processIncomingMessage(array $messageData, ?ThemeSetting $settings = null, bool $dryRun = false): array
    {
        $settings ??= ThemeSetting::current();

        $mailbox = strtolower(trim((string) ($messageData['mailbox'] ?? 'sevenrockradio@gmail.com')));
        $rawMessageId = trim((string) ($messageData['message_id'] ?? Str::uuid()->toString()));
        $normalizedMessageId = Str::limit(trim($rawMessageId, '<> '), 185, '');
        if ($normalizedMessageId === '') {
            $normalizedMessageId = Str::uuid()->toString();
        }

        $subject = EditorialStyleGuide::cleanPlainText((string) ($messageData['subject'] ?? ''));
        $rawBody = (string) ($messageData['body'] ?? '');
        $senderEmail = strtolower(trim((string) ($messageData['sender_email'] ?? '')));
        $senderName = isset($messageData['sender_name']) ? trim((string) $messageData['sender_name']) : null;
        $replyToEmail = isset($messageData['reply_to_email']) ? strtolower(trim((string) $messageData['reply_to_email'])) : null;
        $rawHeaders = (string) ($messageData['raw_headers'] ?? '');
        $isSeenInMailbox = (bool) ($messageData['is_seen_in_mailbox'] ?? false);

        $receivedAt = $this->parseDate($messageData['received_at'] ?? null);
        $declaredAt = $this->parseDate($messageData['declared_at'] ?? null);

        // Si no existe fecha fiable del servidor IMAP (INTERNALDATE / cabecera Received válida), NO asignar now()
        if ($receivedAt === null) {
            if ($dryRun) {
                return [
                    'status'         => 'dry_run',
                    'would_result'   => 'held_review',
                    'classification' => 'incident',
                    'subject'        => $subject,
                    'block_reason'   => 'Fecha de recepción del servidor IMAP ausente o inválida.',
                ];
            }

            $ingestion = $this->recordIngestion($mailbox, $normalizedMessageId, [
                'raw_message_id'     => $rawMessageId,
                'received_at'        => null,
                'declared_at'        => $declaredAt,
                'is_seen_in_mailbox' => $isSeenInMailbox,
                'sender_email'       => $senderEmail,
                'sender_name'        => $senderName,
                'sender_type'        => 'unknown',
                'subject'            => Str::limit($subject, 480, ''),
                'classification'     => 'incident',
                'result_status'      => 'held_review',
                'block_reason'       => 'Fecha de recepción IMAP (INTERNALDATE/Received) ausente o inválida; no se convierte en correo reciente.',
                'required_action'    => 'Revisar la fecha real del correo en buzón antes de decidir su publicación.',
            ]);

            return [
                'status'       => 'held_review',
                'block_reason' => $ingestion->block_reason,
                'ingestion_id' => $ingestion->id,
            ];
        }

        // 1. Corte estricto por fecha de inicio (comparación instantánea independiente de zona horaria)
        $startedAt = $settings->external_news_intake_started_at;
        if ($startedAt !== null && $receivedAt->getTimestamp() < $startedAt->getTimestamp()) {
            if ($dryRun) {
                return [
                    'status'         => 'dry_run',
                    'would_result'   => 'skipped_historical',
                    'classification' => 'unknown',
                    'subject'        => $subject,
                    'received_at'    => $receivedAt->toIso8601String(),
                ];
            }

            $ingestion = $this->recordIngestion($mailbox, $normalizedMessageId, [
                'raw_message_id'     => $rawMessageId,
                'received_at'        => $receivedAt,
                'declared_at'        => $declaredAt,
                'is_seen_in_mailbox' => $isSeenInMailbox,
                'sender_email'       => $senderEmail,
                'sender_name'        => $senderName,
                'sender_type'        => 'unknown',
                'subject'            => Str::limit($subject, 480, ''),
                'classification'     => 'unknown',
                'result_status'      => 'skipped_historical',
                'block_reason'       => 'Correo anterior a la fecha de inicio del circuito (' . $startedAt->toIso8601String() . ').',
                'required_action'    => 'Archivo histórico excluido automáticamente sin publicar ni notificar.',
            ]);

            return [
                'status'       => 'skipped_historical',
                'ingestion_id' => $ingestion->id,
            ];
        }

        // 2. Aislamiento estricto de Darth Vader
        if ($senderEmail === Post::DARTH_VADER_EMAIL) {
            return [
                'status'       => $dryRun ? 'dry_run' : 'isolated_darth_vader',
                'would_result' => 'isolated_darth_vader',
                'ingestion_id' => null,
            ];
        }

        // 3. Saneamiento externo (nunca confiar en instrucciones del cuerpo)
        $sanitized = $this->sanitizer->sanitize($rawBody);
        $cleanHtml = (string) ($sanitized['clean_html'] ?? '');
        $cleanText = (string) ($sanitized['clean_text'] ?? '');

        // 4. Resolución de fuente exacta y verificación técnica (SPF/DKIM/DMARC)
        $resolvedSource = $this->sourceResolver->resolve($senderEmail);
        /** @var EmailSenderSource|null $sourceEntity */
        $sourceEntity = $resolvedSource['source'];
        $isAuthorizedSource = $sourceEntity instanceof EmailSenderSource && $sourceEntity->isAuthorized();

        $securityResult = $rawHeaders !== '' && $senderEmail !== ''
            ? $this->securityVerifier->verify($senderEmail, $rawHeaders, $sourceEntity)
            : ['is_authenticated' => false, 'is_spoofing' => false, 'status' => 'unverified'];

        $isSpoofing = (bool) ($securityResult['is_spoofing'] ?? false);
        $isAuthenticated = (bool) ($securityResult['is_authenticated'] ?? false);

        // 4b. Enrutar respuestas a solicitudes de materiales pendientes ANTES de clasificar como noticia,
        // evitando que el asunto citado de un comunicado genere un anuncio duplicado.
        $inReplyTo = (string) ($messageData['in_reply_to'] ?? '');
        $references = (string) ($messageData['references'] ?? '');
        $isMaterialReplySubject = (bool) preg_match('/^(?:re|fwd|fw|rv|aw)\s*:\s*.*solicitud\s+de\s+material\s+pendiente/iu', $subject)
            || ((bool) preg_match('/^(?:re|fwd|fw|rv|aw)\s*:/iu', $subject) && (bool) preg_match('/\[#\d+\]/', $subject));

        $outreachService = app(RadioMaterialOutreachService::class);
        $matchedMaterialItem = ! $isSpoofing
            ? $outreachService->linkReplyToMissingRequest($senderEmail, $subject, $inReplyTo, $references)
            : null;

        if ($matchedMaterialItem !== null || $isMaterialReplySubject) {
            if ($dryRun) {
                return [
                    'status'         => 'dry_run',
                    'would_result'   => $matchedMaterialItem ? 'material_request_reply' : 'held_review',
                    'classification' => 'material_reply',
                    'subject'        => $subject,
                ];
            }

            if ($matchedMaterialItem !== null) {
                $replyRes = $outreachService->processIncomingReplyForMissingRequest([
                    'sender_email' => $senderEmail,
                    'subject'      => $subject,
                    'in_reply_to'  => $inReplyTo,
                    'references'   => $references,
                    'body_text'    => $cleanText,
                    'attachments'  => (array) ($messageData['attachments'] ?? []),
                ]);

                $ingestion = $this->recordIngestion($mailbox, $normalizedMessageId, [
                    'raw_message_id'     => $rawMessageId,
                    'received_at'        => $receivedAt,
                    'declared_at'        => $declaredAt,
                    'is_seen_in_mailbox' => $isSeenInMailbox,
                    'sender_email'       => $senderEmail,
                    'sender_name'        => $senderName,
                    'sender_type'        => 'authorized_reply',
                    'subject'            => Str::limit($subject, 480, ''),
                    'classification'     => 'material_reply',
                    'result_status'      => 'duplicate',
                    'post_id'            => $matchedMaterialItem->post_id,
                    'duplicate_of_id'    => $matchedMaterialItem->ingestion_id,
                    'block_reason'       => 'Respuesta de materiales vinculada al caso #' . $matchedMaterialItem->id . '; no se crea nueva noticia.',
                ]);

                return [
                    'status'       => 'material_request_reply',
                    'item_id'      => $matchedMaterialItem->id,
                    'post_id'      => $matchedMaterialItem->post_id,
                    'ingestion_id' => $ingestion->id,
                    'reply_result' => $replyRes,
                ];
            }

            $ingestion = $this->recordIngestion($mailbox, $normalizedMessageId, [
                'raw_message_id'     => $rawMessageId,
                'received_at'        => $receivedAt,
                'declared_at'        => $declaredAt,
                'is_seen_in_mailbox' => $isSeenInMailbox,
                'sender_email'       => $senderEmail,
                'sender_name'        => $senderName,
                'sender_type'        => 'unknown',
                'subject'            => Str::limit($subject, 480, ''),
                'classification'     => 'material_reply',
                'result_status'      => 'held_review',
                'block_reason'       => 'Respuesta técnica a solicitud de material sin caso activo coincidente; retenida para evitar anuncio duplicado.',
            ]);

            return [
                'status'       => 'held_review',
                'block_reason' => $ingestion->block_reason,
                'ingestion_id' => $ingestion->id,
            ];
        }

        $entities = $this->evaluator->extractBandAndRelease($subject, $cleanText, $senderName);
        $bandName = $entities['band_name'];
        $releaseTitle = $entities['release_title'];

        // 5. Detección de fe de erratas / rectificaciones explícitas O contradicciones no anunciadas
        $correctionClass = $this->correctionClassifier->classify($subject, $cleanText);
        $isExplicitCorrection = (bool) ($correctionClass['is_correction'] ?? false)
            || $this->scheduleManager->isRectification($subject, $cleanText);

        if ($isExplicitCorrection) {
            if ($dryRun) {
                return [
                    'status'         => 'dry_run',
                    'would_result'   => 'rectification_incident',
                    'classification' => 'rectification',
                    'subject'        => $subject,
                ];
            }

            return $this->handleRectificationOrContradiction(
                mailbox: $mailbox,
                normalizedMessageId: $normalizedMessageId,
                rawMessageId: $rawMessageId,
                receivedAt: $receivedAt,
                declaredAt: $declaredAt,
                isSeenInMailbox: $isSeenInMailbox,
                senderEmail: $senderEmail,
                senderName: $senderName,
                sourceEntity: $sourceEntity,
                subject: $subject,
                cleanText: $cleanText,
                rawHeaders: $rawHeaders,
                bandName: $bandName,
                classificationData: $correctionClass
            );
        }

        $contradiction = $this->correlator->detectUnannouncedContradiction([
            'sender'        => $senderEmail,
            'subject'       => $subject,
            'body'          => $cleanText,
            'artist_name'   => $bandName,
            'release_title' => $releaseTitle,
            'mailbox'       => $mailbox,
        ]);

        if (! empty($contradiction['has_contradiction'])) {
            if ($dryRun) {
                return [
                    'status'         => 'dry_run',
                    'would_result'   => 'rectification_incident',
                    'classification' => 'rectification',
                    'subject'        => $subject,
                    'diff'           => $contradiction['detected_diff'],
                ];
            }

            $contradictionCorrelation = [
                'has_match'         => true,
                'is_confident'      => true,
                'is_ambiguous'      => false,
                'is_spoofed'        => $isSpoofing,
                'target_post'       => $contradiction['target_post'],
                'target_brief'      => $contradiction['target_brief'],
                'correlation_score' => $contradiction['correlation_score'],
                'evidences'         => $contradiction['evidences'],
                'detected_diff'     => $contradiction['detected_diff'],
            ];

            $incidentResult = $this->incidentManager->handleIncident([
                'incident_type' => 'unannounced_contradiction',
                'priority'      => 'high',
                'notes'         => 'Contradicción factual no anunciada entre comunicados.',
            ], $contradictionCorrelation, [
                'message_id' => $rawMessageId,
                'sender'     => $senderEmail,
                'subject'    => $subject,
            ]);

            $ingestion = $this->recordIngestion($mailbox, $normalizedMessageId, [
                'raw_message_id'     => $rawMessageId,
                'received_at'        => $receivedAt,
                'declared_at'        => $declaredAt,
                'is_seen_in_mailbox' => $isSeenInMailbox,
                'sender_email'       => $senderEmail,
                'sender_name'        => $senderName,
                'sender_type'        => $isAuthorizedSource ? 'authorized_source' : 'first_time_band',
                'sender_source_id'   => $sourceEntity?->id,
                'subject'            => Str::limit($subject, 480, ''),
                'classification'     => 'rectification',
                'result_status'      => 'rectification_incident',
                'post_id'            => $contradiction['target_post']?->id,
                'band_news_brief_id' => $contradiction['target_brief']?->id,
                'incident_id'        => $incidentResult['incident_id'] ?? null,
                'block_reason'       => 'Cambio de datos relevante no anunciado respecto a publicación o aviso previo.',
                'required_action'    => 'Revisar comparativa anterior/nuevo en Incidencias antes de actualizar la pieza.',
                'details'            => ['diff' => $contradiction['detected_diff']],
            ]);

            return [
                'status'       => 'rectification_incident',
                'incident_id'  => $incidentResult['incident_id'] ?? null,
                'ingestion_id' => $ingestion->id,
                'diff'         => $contradiction['detected_diff'],
                'reason'       => 'Contradicción factual no anunciada.',
            ];
        }

        // 6. Evaluación del mensaje
        $eval = $this->evaluator->evaluate([
            'sender_email'         => $senderEmail,
            'sender_name'          => $senderName,
            'subject'              => $subject,
            'clean_text'           => $cleanText,
            'clean_html'           => $cleanHtml,
            'raw_body'             => $rawBody,
            'raw_headers'          => $rawHeaders,
            'source'               => $sourceEntity,
            'is_authorized_source' => $isAuthorizedSource,
            'is_spoofing'          => $isSpoofing,
            'is_authenticated'     => $isAuthenticated,
        ]);

        $classification = $eval['classification'];
        $bandName = $eval['band_name'] ?? $bandName;
        $releaseTitle = $eval['release_title'] ?? $releaseTitle;
        $primaryUrl = $eval['primary_link']['url'] ?? null;

        $schedule = $this->scheduleManager->evaluateSchedule($subject, $rawBody, now());
        $eventDate = $schedule['musical_release_date'] ?? null;

        $fingerprints = $this->deduplicator->computeFingerprints(
            subject: $subject,
            cleanText: $cleanText,
            primaryUrl: $primaryUrl,
            bandName: $bandName,
            releaseTitle: $releaseTitle,
            eventDate: $eventDate ? (string) $eventDate : null
        );

        if ($eval['decision'] === 'discard' || $eval['decision'] === 'hold') {
            $resultStatus = $eval['decision'] === 'discard'
                ? 'discarded'
                : ($eval['security_status'] === 'held_security' ? 'held_security' : 'held_review');

            if ($dryRun) {
                return [
                    'status'         => 'dry_run',
                    'would_result'   => $resultStatus,
                    'classification' => $classification,
                    'sender_type'    => $eval['sender_type'],
                    'subject'        => $subject,
                    'block_reason'   => $eval['block_reason'],
                ];
            }

            $ingestion = $this->recordIngestion($mailbox, $normalizedMessageId, [
                'raw_message_id'          => $rawMessageId,
                'received_at'             => $receivedAt,
                'declared_at'             => $declaredAt,
                'is_seen_in_mailbox'      => $isSeenInMailbox,
                'sender_email'            => $senderEmail,
                'sender_name'             => $senderName,
                'sender_type'             => $eval['sender_type'],
                'sender_source_id'        => $sourceEntity?->id,
                'subject'                 => Str::limit($subject, 480, ''),
                'normalized_content_hash' => $fingerprints['normalized_content_hash'],
                'canonical_url_hash'      => $fingerprints['canonical_url_hash'],
                'entity_event_key'        => $fingerprints['entity_event_key'],
                'classification'          => $classification,
                'result_status'           => $resultStatus,
                'block_reason'            => $eval['block_reason'],
                'required_action'         => $eval['required_action'],
                'details'                 => ['rejected_links' => $eval['rejected_links'] ?? []],
            ]);

            if ($eval['security_status'] === 'held_security' && $sourceEntity !== null) {
                $sourceEntity->increment('incidents_count');
            }

            return [
                'status'          => $resultStatus,
                'classification'  => $classification,
                'block_reason'    => $eval['block_reason'],
                'required_action' => $eval['required_action'],
                'ingestion_id'    => $ingestion->id,
            ];
        }

        if ($dryRun) {
            $dedupe = $this->deduplicator->checkShared($mailbox, $normalizedMessageId, $classification, $fingerprints, $subject);

            return [
                'status'         => 'dry_run',
                'would_result'   => $dedupe['status'] === 'unique' ? "publish_{$classification}" : $dedupe['status'],
                'classification' => $classification,
                'sender_type'    => $eval['sender_type'],
                'subject'        => $subject,
                'band_name'      => $bandName,
                'source_name'    => $sourceEntity?->name,
            ];
        }

        $retryPayload = $this->buildSerializableRetryPayload($messageData, $receivedAt, $declaredAt, $rawMessageId, $mailbox);

        // 7. Bloqueo atómico sin reintentos ciegos ante excepciones
        try {
            $lockOutcome = $this->deduplicator->withLock($fingerprints['lock_key'], function () use (
                $mailbox,
                $normalizedMessageId,
                $rawMessageId,
                $receivedAt,
                $declaredAt,
                $isSeenInMailbox,
                $senderEmail,
                $senderName,
                $replyToEmail,
                $sourceEntity,
                $isAuthenticated,
                $isSpoofing,
                $subject,
                $rawBody,
                $cleanText,
                $eval,
                $classification,
                $bandName,
                $fingerprints,
                $schedule,
                $settings,
                $retryPayload,
                $messageData
            ): array {
                $dedupe = $this->deduplicator->checkShared(
                    mailbox: $mailbox,
                    normalizedMessageId: $normalizedMessageId,
                    classification: $classification,
                    fingerprints: $fingerprints,
                    subject: $subject
                );

                if ($dedupe['status'] === 'same_mailbox_seen') {
                    return [
                        'status'       => 'same_mailbox_seen',
                        'ingestion_id' => $dedupe['existing_ingestion']?->id,
                    ];
                }

                if ($dedupe['status'] === 'duplicate') {
                    $ingestion = $this->recordIngestion($mailbox, $normalizedMessageId, [
                        'raw_message_id'          => $rawMessageId,
                        'received_at'             => $receivedAt,
                        'declared_at'             => $declaredAt,
                        'is_seen_in_mailbox'      => $isSeenInMailbox,
                        'sender_email'            => $senderEmail,
                        'sender_name'             => $senderName,
                        'sender_type'             => $eval['sender_type'],
                        'sender_source_id'        => $sourceEntity?->id,
                        'subject'                 => Str::limit($subject, 480, ''),
                        'normalized_content_hash' => $fingerprints['normalized_content_hash'],
                        'canonical_url_hash'      => $fingerprints['canonical_url_hash'],
                        'entity_event_key'        => $fingerprints['entity_event_key'],
                        'classification'          => $classification,
                        'result_status'           => 'duplicate',
                        'post_id'                 => $dedupe['post']?->id,
                        'band_news_brief_id'      => $dedupe['brief']?->id,
                        'duplicate_of_id'         => $dedupe['existing_ingestion']?->id,
                        'block_reason'            => $dedupe['reason'],
                        'required_action'         => 'Sin acción: ambas recepciones quedan registradas sobre una sola publicación.',
                    ]);

                    $pressTarget = $dedupe['post'] ?? $dedupe['existing_ingestion'] ?? $ingestion;
                    $extractedLinks = app(PressMaterialLinkExtractor::class)->extract($cleanText, $rawBody, $receivedAt);
                    if ($extractedLinks !== []) {
                        app(PressMaterialRegistryService::class)->registerForDelivery(
                            $pressTarget,
                            $extractedLinks,
                            $mailbox,
                            $normalizedMessageId,
                            $receivedAt
                        );
                    }

                    return [
                        'status'          => 'duplicate',
                        'post_id'         => $dedupe['post']?->id,
                        'brief_id'        => $dedupe['brief']?->id,
                        'duplicate_of_id' => $dedupe['existing_ingestion']?->id,
                        'ingestion_id'    => $ingestion->id,
                    ];
                }

                /** @var BandNewsBrief|null $briefToPromote */
                $briefToPromote = $dedupe['status'] === 'promote_brief' ? $dedupe['brief'] : null;
                /** @var BandNewsBrief|null $existingEmbargoedBrief */
                $existingEmbargoedBrief = ($dedupe['status'] === 'reevaluate_embargo' && $dedupe['brief'] instanceof BandNewsBrief)
                    ? $dedupe['brief']
                    : null;

                $isEmbargoActive = (bool) ($schedule['is_embargo_active'] ?? false);
                $embargoUntil = $schedule['embargo_until'] ?? null;

                if ($classification === 'brief') {
                    return $this->processBriefItem(
                        mailbox: $mailbox,
                        normalizedMessageId: $normalizedMessageId,
                        rawMessageId: $rawMessageId,
                        receivedAt: $receivedAt,
                        declaredAt: $declaredAt,
                        isSeenInMailbox: $isSeenInMailbox,
                        senderEmail: $senderEmail,
                        senderName: $senderName,
                        replyToEmail: $replyToEmail,
                        sourceEntity: $sourceEntity,
                        isAuthenticated: $isAuthenticated,
                        isSpoofing: $isSpoofing,
                        subject: $subject,
                        rawBody: $rawBody,
                        eval: $eval,
                        bandName: $bandName,
                        fingerprints: $fingerprints,
                        isEmbargoActive: $isEmbargoActive,
                        embargoUntil: $embargoUntil,
                        settings: $settings,
                        retryPayload: $retryPayload,
                        existingEmbargoedBrief: $existingEmbargoedBrief,
                        messageData: $messageData
                    );
                }

                return $this->processArticleItem(
                    mailbox: $mailbox,
                    normalizedMessageId: $normalizedMessageId,
                    rawMessageId: $rawMessageId,
                    receivedAt: $receivedAt,
                    declaredAt: $declaredAt,
                    isSeenInMailbox: $isSeenInMailbox,
                    senderEmail: $senderEmail,
                    senderName: $senderName,
                    replyToEmail: $replyToEmail,
                    sourceEntity: $sourceEntity,
                    isAuthenticated: $isAuthenticated,
                    isSpoofing: $isSpoofing,
                    subject: $subject,
                    rawBody: $rawBody,
                    cleanText: $cleanText,
                    eval: $eval,
                    bandName: $bandName,
                    fingerprints: $fingerprints,
                    schedule: $schedule,
                    settings: $settings,
                    retryPayload: $retryPayload,
                    briefToPromote: $briefToPromote,
                    messageData: $messageData
                );
            });
        } catch (\Throwable $e) {
            Log::error('ExternalNewsIntakeService: fallo dentro de sección protegida sin doble ejecución.', [
                'mailbox'    => $mailbox,
                'message_id' => $normalizedMessageId,
                'error'      => $e->getMessage(),
            ]);

            $ingestion = $this->recordIngestion($mailbox, $normalizedMessageId, [
                'raw_message_id'          => $rawMessageId,
                'received_at'             => $receivedAt,
                'declared_at'             => $declaredAt,
                'is_seen_in_mailbox'      => $isSeenInMailbox,
                'sender_email'            => $senderEmail,
                'sender_name'             => $senderName,
                'sender_type'             => $eval['sender_type'],
                'sender_source_id'        => $sourceEntity?->id,
                'subject'                 => Str::limit($subject, 480, ''),
                'normalized_content_hash' => $fingerprints['normalized_content_hash'],
                'canonical_url_hash'      => $fingerprints['canonical_url_hash'],
                'entity_event_key'        => $fingerprints['entity_event_key'],
                'classification'          => $classification,
                'result_status'           => 'failed',
                'block_reason'            => 'Error controlado durante procesamiento: ' . Str::limit($e->getMessage(), 220),
                'required_action'         => 'Revisar traza y reintentar de forma idempotente en la siguiente ronda.',
                'details'                 => ['retry_payload' => $retryPayload],
            ]);

            return [
                'status'       => 'failed',
                'error'        => $e->getMessage(),
                'ingestion_id' => $ingestion->id,
            ];
        }

        if (! $lockOutcome['acquired']) {
            $ingestion = $this->recordIngestion($mailbox, $normalizedMessageId, [
                'raw_message_id'          => $rawMessageId,
                'received_at'             => $receivedAt,
                'declared_at'             => $declaredAt,
                'is_seen_in_mailbox'      => $isSeenInMailbox,
                'sender_email'            => $senderEmail,
                'sender_name'             => $senderName,
                'sender_type'             => $eval['sender_type'],
                'sender_source_id'        => $sourceEntity?->id,
                'subject'                 => Str::limit($subject, 480, ''),
                'normalized_content_hash' => $fingerprints['normalized_content_hash'],
                'canonical_url_hash'      => $fingerprints['canonical_url_hash'],
                'entity_event_key'        => $fingerprints['entity_event_key'],
                'classification'          => $classification,
                'result_status'           => 'deferred_lock',
                'block_reason'            => 'Contención simultánea del bloqueo editorial; mensaje aplazado sin doble ejecución.',
                'required_action'         => 'Recuperación automática en la siguiente ronda.',
                'details'                 => ['retry_payload' => $retryPayload],
            ]);

            return [
                'status'       => 'deferred_lock',
                'ingestion_id' => $ingestion->id,
            ];
        }

        return (array) $lockOutcome['result'];
    }

    /**
     * @param array<string, mixed> $eval
     * @param array<string, mixed> $fingerprints
     * @param array<string, mixed> $retryPayload
     * @param array<string, mixed> $messageData
     * @return array<string, mixed>
     */
    protected function processBriefItem(
        string $mailbox,
        string $normalizedMessageId,
        string $rawMessageId,
        Carbon $receivedAt,
        ?Carbon $declaredAt,
        bool $isSeenInMailbox,
        string $senderEmail,
        ?string $senderName,
        ?string $replyToEmail,
        ?EmailSenderSource $sourceEntity,
        bool $isAuthenticated,
        string $subject,
        string $rawBody,
        array $eval,
        ?string $bandName,
        array $fingerprints,
        bool $isEmbargoActive,
        mixed $embargoUntil,
        ThemeSetting $settings,
        array $retryPayload,
        ?BandNewsBrief $existingEmbargoedBrief,
        array $messageData,
        bool $isSpoofing = false
    ): array {
        // Respetar estado de EmailSenderSource (suspendida, pendiente o auto_publish_allowed=false) también en avisos breves
        $sourceBlockReason = null;
        $sourceRequiredAction = null;
        $sourceSecurityStatus = 'needs_review';
        if ($sourceEntity instanceof EmailSenderSource) {
            if (! $sourceEntity->isAuthorized()) {
                $sourceSecurityStatus = $sourceEntity->isBlocked() ? 'held_security' : 'held_review';
                $sourceBlockReason = "La fuente «{$sourceEntity->name}» está en estado «{$sourceEntity->status}» y no puede publicar avisos automáticamente.";
                $sourceRequiredAction = 'Revisar la fuente en Fuentes de Correo y aprobar manualmente el aviso si corresponde.';
            } elseif (! $sourceEntity->auto_publish_allowed) {
                $sourceSecurityStatus = 'held_review';
                $sourceBlockReason = "La fuente autorizada «{$sourceEntity->name}» tiene desactivada la publicación automática (auto_publish_allowed=false).";
                $sourceRequiredAction = 'Aprobar manualmente el aviso breve o habilitar auto_publish_allowed en la fuente.';
            }
        }

        if ($sourceBlockReason !== null) {
            $brief = $this->persistOrUpdateBrief($existingEmbargoedBrief, [
                'artist_name'       => $bandName ?: 'Banda / Artista',
                'headline'          => (string) $eval['brief_headline'],
                'link_url'          => (string) $eval['primary_link']['url'],
                'link_label'        => (string) $eval['primary_link']['label'],
                'thumbnail_url'     => null,
                'status'            => BandNewsBrief::STATUS_HELD,
                'published_at'      => null,
                'expires_at'        => null,
                'source_mailbox'    => $mailbox,
                'sender_email'      => $senderEmail,
                'source_name'       => $sourceEntity?->name,
                'contact_name'      => $senderName,
                'source_message_id' => $normalizedMessageId,
                'entity_event_key'  => $fingerprints['entity_event_key'],
                'block_reason'      => $sourceBlockReason,
                'required_action'   => $sourceRequiredAction,
                'meta'              => [
                    'sender_type'   => $eval['sender_type'],
                    'approved_urls' => $eval['approved_urls'] ?? [],
                ],
            ]);

            $ingestion = $this->recordIngestion($mailbox, $normalizedMessageId, [
                'raw_message_id'          => $rawMessageId,
                'received_at'             => $receivedAt,
                'declared_at'             => $declaredAt,
                'is_seen_in_mailbox'      => $isSeenInMailbox,
                'sender_email'            => $senderEmail,
                'sender_name'             => $senderName,
                'sender_type'             => $eval['sender_type'],
                'sender_source_id'        => $sourceEntity?->id,
                'subject'                 => Str::limit($subject, 480, ''),
                'normalized_content_hash' => $fingerprints['normalized_content_hash'],
                'canonical_url_hash'      => $fingerprints['canonical_url_hash'],
                'entity_event_key'        => $fingerprints['entity_event_key'],
                'classification'          => 'brief',
                'result_status'           => $sourceSecurityStatus,
                'band_news_brief_id'      => $brief->id,
                'block_reason'            => $sourceBlockReason,
                'required_action'         => $sourceRequiredAction,
            ]);

            return [
                'status'          => $sourceSecurityStatus,
                'brief'           => $brief,
                'brief_id'        => $brief->id,
                'block_reason'    => $sourceBlockReason,
                'required_action' => $sourceRequiredAction,
                'ingestion_id'    => $ingestion->id,
            ];
        }

        // Límite propio de avisos breves
        $briefLimit = max(1, (int) ($settings->external_news_brief_daily_limit ?? 15));
        $briefsCreatedToday = BandNewsBrief::query()->whereDate('created_at', today())->count();
        if ($existingEmbargoedBrief === null && $briefsCreatedToday >= $briefLimit) {
            $ingestion = $this->recordIngestion($mailbox, $normalizedMessageId, [
                'raw_message_id'          => $rawMessageId,
                'received_at'             => $receivedAt,
                'declared_at'             => $declaredAt,
                'is_seen_in_mailbox'      => $isSeenInMailbox,
                'sender_email'            => $senderEmail,
                'sender_name'             => $senderName,
                'sender_type'             => $eval['sender_type'],
                'sender_source_id'        => $sourceEntity?->id,
                'subject'                 => Str::limit($subject, 480, ''),
                'normalized_content_hash' => $fingerprints['normalized_content_hash'],
                'canonical_url_hash'      => $fingerprints['canonical_url_hash'],
                'entity_event_key'        => $fingerprints['entity_event_key'],
                'classification'          => 'brief',
                'result_status'           => 'deferred_limit',
                'block_reason'            => "Límite diario de avisos breves alcanzado ({$briefsCreatedToday}/{$briefLimit}).",
                'required_action'         => 'Aplazado automáticamente para reintento en la siguiente ronda.',
                'details'                 => ['retry_payload' => $retryPayload, 'stage1_result' => $pipelineResult['stage1_data'] ?? ($messageData['cached_stage1'] ?? null)],
            ]);

            return [
                'status'       => 'deferred_limit',
                'ingestion_id' => $ingestion->id,
                'reason'       => "Límite diario de avisos breves ({$briefLimit}).",
            ];
        }

        $thumbnailUrl = $this->resolveSafeBriefThumbnail($messageData, $rawBody, $subject, $bandName);

        $ttlDays = max(1, (int) ($settings->external_news_brief_ttl_days ?? 14));
        $embargoStillFuture = false;
        $embargoIso = null;
        if ($isEmbargoActive) {
            if ($embargoUntil !== null) {
                try {
                    $dt = $embargoUntil instanceof Carbon ? $embargoUntil : Carbon::parse((string) $embargoUntil);
                    $embargoStillFuture = $dt->isFuture();
                    $embargoIso = $dt->toIso8601String();
                } catch (\Throwable) {
                    $embargoStillFuture = true;
                }
            } else {
                $embargoStillFuture = true;
            }
        }

        $canPublishBrief = ! $embargoStillFuture && (bool) ($settings->email_auto_publish ?? false);
        $status = $canPublishBrief ? BandNewsBrief::STATUS_PUBLISHED : BandNewsBrief::STATUS_HELD;

        $blockReason = null;
        $requiredAction = null;
        if ($embargoStillFuture) {
            $blockReason = 'Material bajo embargo editorial hasta ' . ($embargoIso ?: 'confirmación');
            $requiredAction = 'Reevaluación automática al vencer el embargo o aprobación manual.';
        } elseif (! $canPublishBrief) {
            $blockReason = 'La publicación automática por correo está desactivada.';
            $requiredAction = 'Activar email_auto_publish o aprobar el aviso manualmente.';
        }

        $brief = $this->persistOrUpdateBrief($existingEmbargoedBrief, [
            'artist_name'       => $bandName ?: 'Banda / Artista',
            'headline'          => (string) $eval['brief_headline'],
            'link_url'          => (string) $eval['primary_link']['url'],
            'link_label'        => (string) $eval['primary_link']['label'],
            'thumbnail_url'     => $thumbnailUrl,
            'status'            => $status,
            'published_at'      => $canPublishBrief ? now() : null,
            'expires_at'        => $canPublishBrief ? now()->addDays($ttlDays) : null,
            'source_mailbox'    => $mailbox,
            'sender_email'      => $senderEmail,
            'source_name'       => $sourceEntity?->name,
            'contact_name'      => $senderName,
            'source_message_id' => $normalizedMessageId,
            'entity_event_key'  => $fingerprints['entity_event_key'],
            'block_reason'      => $blockReason,
            'required_action'   => $requiredAction,
            'meta'              => [
                'sender_type'   => $eval['sender_type'],
                'approved_urls' => $eval['approved_urls'] ?? [],
                'embargo_until' => $embargoIso,
            ],
        ]);

        $ingestionStatus = $canPublishBrief ? 'published_brief' : ($embargoStillFuture ? 'held_embargo' : 'held_review');
        $details = $embargoStillFuture
            ? ['embargo_until' => $embargoIso, 'retry_payload' => $retryPayload]
            : [];

        $ingestion = $this->recordIngestion($mailbox, $normalizedMessageId, [
            'raw_message_id'          => $rawMessageId,
            'received_at'             => $receivedAt,
            'declared_at'             => $declaredAt,
            'is_seen_in_mailbox'      => $isSeenInMailbox,
            'sender_email'            => $senderEmail,
            'sender_name'             => $senderName,
            'sender_type'             => $eval['sender_type'],
            'sender_source_id'        => $sourceEntity?->id,
            'subject'                 => Str::limit($subject, 480, ''),
            'normalized_content_hash' => $fingerprints['normalized_content_hash'],
            'canonical_url_hash'      => $fingerprints['canonical_url_hash'],
            'entity_event_key'        => $fingerprints['entity_event_key'],
            'classification'          => 'brief',
            'result_status'           => $ingestionStatus,
            'band_news_brief_id'      => $brief->id,
            'block_reason'            => $blockReason,
            'required_action'         => $requiredAction,
            'details'                 => $details,
        ]);

        $notification = null;
        if ($canPublishBrief) {
            $notification = $this->notifier->notifyIfPublished($brief, [
                'sender_email'     => $senderEmail,
                'reply_to_email'   => $replyToEmail,
                'contact_name'     => $senderName,
                'band_name'        => $bandName,
                'topic'            => $eval['release_title'] ?? null,
                'source'           => $sourceEntity,
                'is_authenticated' => $isAuthenticated,
                'is_spoofing'      => $isSpoofing,
            ]);
        }

        return [
            'status'       => $ingestionStatus,
            'brief'        => $brief,
            'brief_id'     => $brief->id,
            'notification' => $notification,
            'ingestion_id' => $ingestion->id,
        ];
    }

    /**
     * @param array<string, mixed> $eval
     * @param array<string, mixed> $fingerprints
     * @param array<string, mixed> $schedule
     * @param array<string, mixed> $retryPayload
     * @param array<string, mixed> $messageData
     * @return array<string, mixed>
     */
    protected function processArticleItem(
        string $mailbox,
        string $normalizedMessageId,
        string $rawMessageId,
        Carbon $receivedAt,
        ?Carbon $declaredAt,
        bool $isSeenInMailbox,
        string $senderEmail,
        ?string $senderName,
        ?string $replyToEmail,
        ?EmailSenderSource $sourceEntity,
        bool $isAuthenticated,
        string $subject,
        string $rawBody,
        string $cleanText,
        array $eval,
        ?string $bandName,
        array $fingerprints,
        array $schedule,
        ThemeSetting $settings,
        array $retryPayload,
        ?BandNewsBrief $briefToPromote,
        array $messageData,
        bool $isSpoofing = false
    ): array {
        $postsLimit = max(1, (int) ($settings->email_daily_posts_limit ?? self::DEFAULT_EFFECTIVE_DAILY_POSTS_LIMIT));
        // The allowance is for published external stories, not rejected drafts
        // or Darth Vader's separate news batch. Publication timestamps use the
        // app timezone in storage; the editorial daily window is Madrid.
        $dayStart = now('Europe/Madrid')->startOfDay()->setTimezone(config('app.timezone'));
        $dayEnd = now('Europe/Madrid')->endOfDay()->setTimezone(config('app.timezone'));
        $postsCreatedToday = Post::query()
            ->fromApprovedPromotionalEmail()
            ->where('is_published', true)
            ->where('status', 'published')
            ->whereBetween('published_at', [$dayStart, $dayEnd])
            ->count();

        if ($postsCreatedToday >= $postsLimit || $this->usageTracker->isDailyLimitReached($settings)) {
            $reason = $postsCreatedToday >= $postsLimit
                ? "Límite diario de publicaciones alcanzado ({$postsCreatedToday}/{$postsLimit})."
                : sprintf(
                    'Límite diario interno de llamadas IA alcanzado (%d/%d); no corresponde a cuota o error de proveedor (Groq/OpenRouter).',
                    $this->usageTracker->getCallsToday(),
                    (int) ($settings->ai_daily_max_calls ?? 30)
                );

            $ingestion = $this->recordIngestion($mailbox, $normalizedMessageId, [
                'raw_message_id'          => $rawMessageId,
                'received_at'             => $receivedAt,
                'declared_at'             => $declaredAt,
                'is_seen_in_mailbox'      => $isSeenInMailbox,
                'sender_email'            => $senderEmail,
                'sender_name'             => $senderName,
                'sender_type'             => $eval['sender_type'],
                'sender_source_id'        => $sourceEntity?->id,
                'subject'                 => Str::limit($subject, 480, ''),
                'normalized_content_hash' => $fingerprints['normalized_content_hash'],
                'canonical_url_hash'      => $fingerprints['canonical_url_hash'],
                'entity_event_key'        => $fingerprints['entity_event_key'],
                'classification'          => 'article',
                'result_status'           => 'deferred_limit',
                'block_reason'            => $reason,
                'required_action'         => 'Correo conservado como aplazado para reintento automático en la próxima ronda.',
                'details'                 => ['retry_payload' => $retryPayload],
            ]);

            $extractedLinks = app(PressMaterialLinkExtractor::class)->extract($cleanText, $rawBody, $receivedAt);
            if ($extractedLinks !== []) {
                app(PressMaterialRegistryService::class)->registerForDelivery(
                    $ingestion,
                    $extractedLinks,
                    $mailbox,
                    $normalizedMessageId,
                    $receivedAt
                );
            }

            return [
                'status'       => 'deferred_limit',
                'ingestion_id' => $ingestion->id,
                'reason'       => $reason,
            ];
        }

        $pipelineResult = $this->aiPipeline->process([
            'subject'    => $subject,
            'body'       => $rawBody,
            'sender'     => $senderEmail,
            'message_id' => $rawMessageId,
            'account'       => $mailbox,
            'cached_stage1' => $messageData['cached_stage1'] ?? null,
        ]);

        if (in_array($pipelineResult['status'] ?? '', ['discarded', 'radio_program'], true)) {
            $ingestion = $this->recordIngestion($mailbox, $normalizedMessageId, [
                'raw_message_id'          => $rawMessageId,
                'received_at'             => $receivedAt,
                'declared_at'             => $declaredAt,
                'is_seen_in_mailbox'      => $isSeenInMailbox,
                'sender_email'            => $senderEmail,
                'sender_name'             => $senderName,
                'sender_type'             => $eval['sender_type'],
                'sender_source_id'        => $sourceEntity?->id,
                'subject'                 => Str::limit($subject, 480, ''),
                'normalized_content_hash' => $fingerprints['normalized_content_hash'],
                'canonical_url_hash'      => $fingerprints['canonical_url_hash'],
                'entity_event_key'        => $fingerprints['entity_event_key'],
                'classification'          => 'article',
                'result_status'           => 'discarded',
                'block_reason'            => (string) ($pipelineResult['reason'] ?? 'Descartado por clasificación editorial.'),
            ]);

            return [
                'status'       => 'discarded',
                'ingestion_id' => $ingestion->id,
            ];
        }

        if (($pipelineResult['status'] ?? '') === 'fallback_draft' && in_array($pipelineResult['failure_type'] ?? '', ['ai_failure', 'limit_reached'], true)) {
            $ingestion = $this->recordIngestion($mailbox, $normalizedMessageId, [
                'raw_message_id'          => $rawMessageId,
                'received_at'             => $receivedAt,
                'declared_at'             => $declaredAt,
                'is_seen_in_mailbox'      => $isSeenInMailbox,
                'sender_email'            => $senderEmail,
                'sender_name'             => $senderName,
                'sender_type'             => $eval['sender_type'],
                'sender_source_id'        => $sourceEntity?->id,
                'subject'                 => Str::limit($subject, 480, ''),
                'normalized_content_hash' => $fingerprints['normalized_content_hash'],
                'canonical_url_hash'      => $fingerprints['canonical_url_hash'],
                'entity_event_key'        => $fingerprints['entity_event_key'],
                'classification'          => 'article',
                'result_status'           => 'deferred_limit',
                'block_reason'            => (string) ($pipelineResult['failure_reason'] ?? 'Error temporal en proveedor IA.'),
                'required_action'         => 'Reintentar automáticamente en la siguiente ronda.',
                'details'                 => ['retry_payload' => $retryPayload, 'stage1_result' => $pipelineResult['stage1_data'] ?? ($messageData['cached_stage1'] ?? null)],
            ]);

            return [
                'status'       => 'deferred_limit',
                'ingestion_id' => $ingestion->id,
                'reason'       => (string) ($pipelineResult['failure_reason'] ?? 'Error temporal en IA.'),
            ];
        }

        $draft = $pipelineResult['draft'] ?? [];
        $imapAttachmentsRaw = isset($messageData['imap_message']) && is_object($messageData['imap_message']) && method_exists($messageData['imap_message'], 'getAttachments') ? $messageData['imap_message']->getAttachments() : null;
        $imapAttachments = is_array($imapAttachmentsRaw) ? $imapAttachmentsRaw : (is_object($imapAttachmentsRaw) && method_exists($imapAttachmentsRaw, 'all') ? $imapAttachmentsRaw->all() : null);
        $mediaInventory = app(EmailMediaInventoryExtractor::class)->extract($rawBody, $imapAttachments);
        $facts = $pipelineResult['stage1_facts'] ?? [];
        $title = trim((string) ($draft['title'] ?? $subject)) ?: 'Noticia Musical';
        $content = EditorialStyleGuide::cleanHtmlBody((string) ($draft['content'] ?? ''));
        $excerpt = Post::sanitizeExcerpt((string) ($draft['excerpt'] ?? ''), $content, 175);
        $titleEn = trim((string) ($draft['title_en'] ?? '')) ?: null;
        $contentEnRaw = trim((string) ($draft['content_en'] ?? ''));
        $contentEn = $contentEnRaw !== '' ? EditorialStyleGuide::cleanHtmlBody($contentEnRaw) : null;
        $excerptEn = ($titleEn && $contentEn) ? Post::sanitizeExcerpt((string) ($draft['excerpt_en'] ?? ''), $contentEn, 175) : null;

        $skipImageResolution = ! empty($messageData['is_test_fixture']) || ! empty($eval['is_embargo_active']);
        $resolverInfo = $skipImageResolution ? ['url' => null, 'source' => null, 'credit' => null, 'article_url' => null, 'error_reason' => ! empty($eval['is_embargo_active']) ? 'Embargo activo.' : null] : $this->imageResolver->resolveForPost([
            'message'       => $messageData['imap_message'] ?? null,
            'source_url'    => $eval['primary_link']['url'] ?? null,
            'body'          => $rawBody,
            'subject'       => $subject,
            'clean_title'   => $title,
            'is_dark_vader' => false,
            'artist_name'   => $facts['artist_name'] ?? $bandName,
        ]);

        $baseSlug = Str::slug($title) ?: 'noticia-rock';
        $slug = $baseSlug;
        $suffix = 1;
        while (Post::withTrashed()->where('slug', $slug)->exists()) {
            $slug = $baseSlug . '-' . $suffix++;
        }

        $categories = ['General'];
        $isEmbargoActive = (bool) (($schedule['is_embargo_active'] ?? false) || ($pipelineResult['is_under_embargo'] ?? false));
        $embargoUntil = $schedule['embargo_until'] ?? ($pipelineResult['embargo_until'] ?? null);

        DB::beginTransaction();
        try {
            $post = Post::create([
                'title'             => $title,
                'slug'              => $slug,
                'content'           => $content,
                'excerpt'           => $excerpt,
                'title_en'          => $titleEn,
                'excerpt_en'        => $excerptEn,
                'content_en'        => $contentEn,
                'status'            => 'draft',
                'is_published'      => false,
                'published_at'      => now(),
                'featured_image'    => $resolverInfo['url'] ?? null,
                'source_url'        => $eval['primary_link']['url'] ?? ($resolverInfo['article_url'] ?? null),
                'source_name'       => $resolverInfo['credit'] ?? $sourceEntity?->name,
                'image_source'      => $resolverInfo['source'] ?? null,
                'image_fetch_error' => $resolverInfo['error_reason'] ?? null,
                'youtube_url'       => $facts['verified_evidence']['youtube_url'] ?? null,
                'spotify_url'       => $facts['verified_evidence']['spotify_url'] ?? null,
                'author_email'      => $senderEmail,
                'categories'        => $categories,
                'source_subject'    => $subject,
            ]);

            if (Schema::hasTable('post_taxonomies') && Schema::hasTable('post_taxonomy_post')) {
                $catIds = [];
                foreach ($categories as $catName) {
                    $tax = PostTaxonomy::query()->firstOrCreate(
                        ['type' => PostTaxonomy::TYPE_CATEGORY, 'slug' => Str::slug($catName)],
                        ['name' => $catName]
                    );
                    $catIds[] = $tax->id;
                }
                $post->taxonomies()->sync($catIds);
            }

            $meta = EmailPostSanitizedMeta::create([
                'post_id'              => $post->id,
                'source_message_id'    => $rawMessageId,
                'sender_email'         => $senderEmail,
                'source_subject'       => $subject,
                'received_at'          => $receivedAt,
                'artist_name'          => $facts['artist_name'] ?? $bandName,
                'musical_release_date' => $schedule['musical_release_date'] ?? ($pipelineResult['musical_release_date'] ?? null),
                'embargo_until'        => $embargoUntil,
                'publish_permitted_at' => $schedule['publish_permitted_at'] ?? ($pipelineResult['publish_permitted_at'] ?? now()),
                'is_embargo_active'    => $isEmbargoActive,
                'approved_urls'        => $eval['approved_urls'] ?? [],
                'media_inventory'      => $mediaInventory,
                'security_status'      => 'needs_review',
            ]);

            $policyDecision = $this->promoPolicy->evaluate($post, [
                'sender_email'          => $senderEmail,
                'source'                => $sourceEntity,
                'allow_first_time_band' => (bool) ($eval['allow_first_time_band'] ?? false),
                'band_source_name'      => $bandName ? "Banda verificada por mensaje: {$bandName}" : 'Banda verificada por mensaje',
                'is_spoofing'           => false,
                'is_embargo_active'     => $isEmbargoActive,
                'embargo_until'         => $embargoUntil,
                'is_rectification'      => (bool) ($pipelineResult['is_rectification'] ?? false),
                'consistency'           => $pipelineResult['consistency'] ?? null,
                'editorial_warning'     => $draft['editorial_warning'] ?? null,
                'settings'              => $settings,
            ]);

            $canAutoPublish = (bool) $policyDecision['can_auto_publish'];
            if (! $post->hasBilingualContent()) {
                $canAutoPublish = false;
                $policyDecision['can_auto_publish'] = false;
                $policyDecision['security_status'] = $policyDecision['security_status'] === 'approved' ? 'needs_review' : $policyDecision['security_status'];
                $policyDecision['block_reason'] = trim(($policyDecision['block_reason'] ? $policyDecision['block_reason'] . ' | ' : '') . 'Falta versión editorial completa en español o inglés.');
                $policyDecision['required_action'] = 'Completar y revisar ambas versiones (ES/EN) antes de publicar.';
            }
            if ($canAutoPublish) {
                $post->update([
                    'status'       => 'published',
                    'is_published' => true,
                    'published_at' => now(),
                ]);
            }

            $post->update(['editorial_readiness' => $post->computeEditorialReadiness($meta)]);

            $meta->update([
                'security_status' => $policyDecision['security_status'],
                'incident_reason' => $policyDecision['block_reason'],
                'editorial_notes' => ! empty($policyDecision['advisories'])
                    ? 'Recomendaciones informativas: ' . implode(' ; ', $policyDecision['advisories'])
                    : null,
            ]);

            if ($canAutoPublish && $briefToPromote !== null) {
                $briefToPromote->update([
                    'promoted_post_id' => $post->id,
                    'status'           => BandNewsBrief::STATUS_PROMOTED,
                ]);
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $ingestionStatus = $policyDecision['can_auto_publish']
            ? ($briefToPromote ? 'promoted_brief_to_post' : 'published_post')
            : ($policyDecision['security_status'] === 'held_embargo'
                ? 'held_embargo'
                : ($policyDecision['security_status'] === 'held_security' ? 'held_security' : 'held_review'));

        $ingestion = $this->recordIngestion($mailbox, $normalizedMessageId, [
            'raw_message_id'          => $rawMessageId,
            'received_at'             => $receivedAt,
            'declared_at'             => $declaredAt,
            'is_seen_in_mailbox'      => $isSeenInMailbox,
            'sender_email'            => $senderEmail,
            'sender_name'             => $senderName,
            'sender_type'             => $eval['sender_type'],
            'sender_source_id'        => $sourceEntity?->id,
            'subject'                 => Str::limit($subject, 480, ''),
            'normalized_content_hash' => $fingerprints['normalized_content_hash'],
            'canonical_url_hash'      => $fingerprints['canonical_url_hash'],
            'entity_event_key'        => $fingerprints['entity_event_key'],
            'classification'          => 'article',
            'result_status'           => $ingestionStatus,
            'post_id'                 => $post->id,
            'band_news_brief_id'      => $briefToPromote?->id,
            'block_reason'            => $policyDecision['block_reason'],
            'required_action'         => $policyDecision['required_action'],
            'details'                 => [],
        ]);

        $pressRegistry = app(PressMaterialRegistryService::class);
        $pressRegistry->reparentLinks($ingestion, $post);
        $extractedLinks = app(PressMaterialLinkExtractor::class)->extract($cleanText, $rawBody, $receivedAt);
        if ($extractedLinks !== []) {
            $pressRegistry->registerForDelivery(
                $post,
                $extractedLinks,
                $mailbox,
                $normalizedMessageId,
                $receivedAt
            );
        }

        $notification = null;
        if ($policyDecision['can_auto_publish']) {
            $notification = $this->notifier->notifyIfPublished($post, [
                'sender_email'     => $senderEmail,
                'reply_to_email'   => $replyToEmail,
                'contact_name'     => $senderName,
                'band_name'        => $facts['artist_name'] ?? $bandName,
                'topic'            => $facts['release_title'] ?? ($eval['release_title'] ?? null),
                'source'           => $sourceEntity,
                'is_authenticated' => $isAuthenticated,
                'is_spoofing'      => $isSpoofing,
            ]);
        }

        return [
            'status'          => $ingestionStatus,
            'post'            => $post->fresh('sanitizedMeta'),
            'post_id'         => $post->id,
            'promoted_brief'  => $briefToPromote?->id,
            'block_reason'    => $policyDecision['block_reason'],
            'required_action' => $policyDecision['required_action'],
            'notification'    => $notification,
            'ingestion_id'    => $ingestion->id,
        ];
    }

    protected function handleRectificationOrContradiction(
        string $mailbox,
        string $normalizedMessageId,
        string $rawMessageId,
        Carbon $receivedAt,
        ?Carbon $declaredAt,
        bool $isSeenInMailbox,
        string $senderEmail,
        ?string $senderName,
        ?EmailSenderSource $sourceEntity,
        string $subject,
        string $cleanText,
        string $rawHeaders,
        ?string $bandName,
        array $classificationData
    ): array {
        $correlation = $this->correlator->correlate([
            'sender'      => $senderEmail,
            'subject'     => $subject,
            'body'        => $cleanText,
            'message_id'  => $rawMessageId,
            'raw_headers' => $rawHeaders,
            'artist_name' => $bandName,
            'mailbox'     => $mailbox,
        ]);

        $incidentResult = $this->incidentManager->handleIncident($classificationData, $correlation, [
            'message_id' => $rawMessageId,
            'sender'     => $senderEmail,
            'subject'    => $subject,
        ]);

        $ingestion = $this->recordIngestion($mailbox, $normalizedMessageId, [
            'raw_message_id'     => $rawMessageId,
            'received_at'        => $receivedAt,
            'declared_at'        => $declaredAt,
            'is_seen_in_mailbox' => $isSeenInMailbox,
            'sender_email'       => $senderEmail,
            'sender_name'        => $senderName,
            'sender_type'        => $sourceEntity?->isAuthorized() ? 'authorized_source' : 'first_time_band',
            'sender_source_id'   => $sourceEntity?->id,
            'subject'            => Str::limit($subject, 480, ''),
            'classification'     => 'rectification',
            'result_status'      => 'rectification_incident',
            'post_id'            => $correlation['target_post']?->id,
            'band_news_brief_id' => $correlation['target_brief']?->id,
            'incident_id'        => $incidentResult['incident_id'] ?? null,
            'block_reason'       => $classificationData['notes'] ?? 'Rectificación / fe de erratas detectada.',
            'required_action'    => 'Revisar comparativa anterior/nuevo en Incidencias; no se sobrescribió ni duplicó la publicación.',
            'details'            => ['diff' => $correlation['detected_diff'] ?? []],
        ]);

        return [
            'status'       => 'rectification_incident',
            'incident_id'  => $incidentResult['incident_id'] ?? null,
            'ingestion_id' => $ingestion->id,
            'diff'         => $correlation['detected_diff'] ?? [],
            'action_taken' => $incidentResult['action'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $attributes
     */
    protected function persistOrUpdateBrief(?BandNewsBrief $existing, array $attributes): BandNewsBrief
    {
        if ($existing instanceof BandNewsBrief) {
            $existing->update($attributes);

            return $existing->fresh();
        }

        return BandNewsBrief::create($attributes);
    }

    /**
     * @param array<string, mixed> $messageData
     */
    protected function resolveSafeBriefThumbnail(
        array $messageData,
        string $rawBody,
        string $subject,
        ?string $bandName
    ): ?string {
        $resolved = $this->imageResolver->resolveForPost([
            'message'       => $messageData['imap_message'] ?? null,
            'body'          => $rawBody,
            'subject'       => $subject,
            'clean_title'   => $subject,
            'is_dark_vader' => false,
            'artist_name'   => $bandName,
        ]);

        $url = trim((string) ($resolved['url'] ?? ''));
        if ($url === '') {
            return null;
        }

        $check = $this->safetyValidator->validatePublishableCoverImage($url, ['context' => 'default']);

        return ($check['is_safe'] ?? false) ? ($check['normalized_path'] ?? $url) : null;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    protected function recordIngestion(string $mailbox, string $normalizedMessageId, array $attributes): ExternalNewsIngestion
    {
        return ExternalNewsIngestion::query()->updateOrCreate(
            [
                'mailbox'    => $mailbox,
                'message_id' => $normalizedMessageId,
            ],
            $attributes
        );
    }

    protected function parseDate(mixed $value): ?Carbon
    {
        $tz = (string) config('app.timezone', 'UTC');

        if ($value instanceof Carbon) {
            return $value->copy()->setTimezone($tz);
        }
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value)->setTimezone($tz);
        }
        if (is_string($value) && trim($value) !== '') {
            try {
                return Carbon::parse(trim($value), $tz)->setTimezone($tz);
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    /**
     * Extrae la fecha real de recepción en el servidor IMAP (INTERNALDATE o cabecera Received).
     * Nunca asigna now() cuando la fecha está ausente o corrupta.
     *
     * @return array<string, mixed>
     */
    protected function applyIncrementalUidFilter(mixed $query, int $lastUid): mixed
    {
        if ($lastUid <= 0) return $query;

        // Webklex quotes non-numeric whereUid values, but IMAP UID sequence sets
        // must be unquoted. CUSTOM accepts a raw criterion; only server integers
        // enter this expression, never mail content or user-supplied search text.
        return $query->where('CUSTOM UID ' . ($lastUid + 1) . ':*');
    }

    public function mapImapMessage(string $mailbox, mixed $message): array
    {
        $from = null;
        try {
            if (is_callable([$message, 'getFrom'])) {
                $fromAttr = $message->getFrom();
                $from = is_object($fromAttr) && method_exists($fromAttr, 'first') ? $fromAttr->first() : $fromAttr;
            }
        } catch (\Throwable) {
            $from = null;
        }

        $replyTo = null;
        try {
            if (is_callable([$message, 'getReplyTo'])) {
                $replyToAttr = $message->getReplyTo();
                $replyTo = is_object($replyToAttr) && method_exists($replyToAttr, 'first') ? $replyToAttr->first() : $replyToAttr;
            }
        } catch (\Throwable) {
            $replyTo = null;
        }

        $flags = collect();
        try {
            if (is_callable([$message, 'getFlags'])) {
                $flags = $message->getFlags() ?: collect();
            }
        } catch (\Throwable) {
            $flags = collect();
        }
        $isSeen = false;
        if (is_object($flags) && method_exists($flags, 'has')) {
            $isSeen = $flags->has('seen') || $flags->has('Seen') || $flags->has('\\Seen');
        }

        $rawHeaders = '';
        try {
            if (isset($message->header) && is_object($message->header) && isset($message->header->raw)) {
                $rawHeaders = (string) $message->header->raw;
            } elseif (method_exists($message, 'getHeader') && $message->getHeader()) {
                $rawHeaders = (string) ($message->getHeader()->raw ?? '');
            }
        } catch (\Throwable) {
            $rawHeaders = '';
        }

        $internalDate = $this->extractServerInternalDate($message, $rawHeaders);
        $declaredDate = $this->extractDeclaredDate($message);

        $uid = 0;
        try {
            if (is_callable([$message, 'getUid'])) {
                $uid = (int) $message->getUid();
            } elseif (isset($message->uid)) {
                $uid = (int) $message->uid;
            }
        } catch (\Throwable) {
            $uid = 0;
        }

        return [
            'uid'                => $uid,
            'mailbox'            => $mailbox,
            'message_id'         => (string) $message->getMessageId(),
            'subject'            => (string) $message->getSubject(),
            'body'               => $message->getHTMLBody() ?: $message->getTextBody() ?: '',
            'sender_email'       => isset($from->mail) ? (string) $from->mail : '',
            'sender_name'        => isset($from->personal) ? (string) $from->personal : null,
            'reply_to_email'     => isset($replyTo->mail) ? (string) $replyTo->mail : null,
            'raw_headers'        => $rawHeaders,
            'received_at'        => $internalDate,
            'declared_at'        => $declaredDate,
            'is_seen_in_mailbox' => $isSeen,
            'imap_message'       => $message,
        ];
    }

    protected function extractServerInternalDate(mixed $message, string $rawHeaders): ?Carbon
    {
        // Webklex does not expose INTERNALDATE as a Message attribute. Its generic
        // FETCH parser can split the quoted timestamp; use the validated raw FETCH
        // response, scoped to this UID, rather than accepting a date without its time.
        if ($message instanceof \Webklex\PHPIMAP\Message) {
            try {
                $uid = (int) $message->getUid();
                if ($uid > 0) {
                    $response = $message->getClient()->getConnection()->fetch('INTERNALDATE', [$uid]);
                    $response->validate();
                    foreach ($response->getResponse() as $line) {
                        if (is_string($line)
                            && preg_match('/\bUID\s+(\d+)\b/i', $line, $uidMatch)
                            && (int) $uidMatch[1] === $uid
                            && preg_match('/\bINTERNALDATE\s+"(\d{1,2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2} [+-]\d{4})"/i', $line, $dateMatch)) {
                            $parsed = $this->parseDate($dateMatch[1]);
                            if ($parsed !== null) return $parsed;
                        }
                    }
                }
            } catch (\Throwable) {
                // Continue only to other explicit server-receipt evidence below.
            }
        }

        try {
            if (is_callable([$message, 'getInternalDate'])) {
                $val = $message->getInternalDate();
                if ($val) {
                    return $this->parseDate(is_object($val) && method_exists($val, 'first') ? $val->first() : $val);
                }
            }
        } catch (\Throwable) {
        }

        try {
            if (isset($message->internal_date) && $message->internal_date) {
                return $this->parseDate($message->internal_date);
            }
        } catch (\Throwable) {
        }

        try {
            if (method_exists($message, 'getHeader') && $message->getHeader() && isset($message->getHeader()->internal_date)) {
                $parsed = $this->parseDate($message->getHeader()->internal_date);
                if ($parsed !== null) {
                    return $parsed;
                }
            }
        } catch (\Throwable) {
        }

        $rawHeaders = str_replace(["\r\n", "\r"], "\n", $rawHeaders);
        $rawHeaders = preg_replace('/\r?\n[\t ]+/', ' ', $rawHeaders) ?? $rawHeaders;
        if ($rawHeaders !== '' && preg_match('/^Received:\s*[^\r\n]*;\s*([^\r\n]+)$/im', $rawHeaders, $m)) {
            $parsed = $this->parseDate($m[1]);
            if ($parsed !== null) {
                return $parsed;
            }
        }

        return null;
    }

    protected function extractDeclaredDate(mixed $message): ?Carbon
    {
        try {
            if (is_callable([$message, 'getDate'])) {
                $attr = $message->getDate();
                $val = is_object($attr) && method_exists($attr, 'first') ? $attr->first() : $attr;

                return $this->parseDate($val);
            }
        } catch (\Throwable) {
        }

        return null;
    }

    /**
     * @param array<string, mixed> $messageData
     * @return array<string, mixed>
     */
    protected function buildSerializableRetryPayload(
        array $messageData,
        Carbon $receivedAt,
        ?Carbon $declaredAt,
        string $rawMessageId,
        string $mailbox
    ): array {
        return [
            'mailbox'            => $mailbox,
            'message_id'         => $rawMessageId,
            'subject'            => (string) ($messageData['subject'] ?? ''),
            'body'               => mb_substr((string) ($messageData['body'] ?? ''), 0, 50000),
            'sender_email'       => (string) ($messageData['sender_email'] ?? ''),
            'sender_name'        => $messageData['sender_name'] ?? null,
            'reply_to_email'     => $messageData['reply_to_email'] ?? null,
            'raw_headers'        => mb_substr((string) ($messageData['raw_headers'] ?? ''), 0, 12000),
            'received_at'        => $receivedAt->toIso8601String(),
            'declared_at'        => $declaredAt?->toIso8601String(),
            'is_seen_in_mailbox' => (bool) ($messageData['is_seen_in_mailbox'] ?? false),
        ];
    }

    /**
     * @param array<string, mixed> $res
     * @param array<string, int> $counts
     * @param array<int, array<string, mixed>> $tgPublished
     * @param array<int, array<string, mixed>> $tgPending
     */
    protected function accumulateOutcome(array $res, array &$counts, array &$tgPublished, array &$tgPending): void
    {
        $counts['processed']++;
        $status = (string) ($res['status'] ?? '');

        if ($status === 'published_post' || $status === 'promoted_brief_to_post') {
            $counts['published']++;
            if (! empty($res['post'])) {
                $tgPublished[] = [
                    'id'    => $res['post']->id,
                    'title' => $res['post']->title,
                    'url'   => $res['post']->url,
                ];
            }
        } elseif ($status === 'published_brief') {
            $counts['briefs']++;
            if (! empty($res['brief'])) {
                $tgPublished[] = [
                    'id'    => $res['brief']->id,
                    'title' => '[Aviso breve] ' . $res['brief']->headline,
                    'url'   => $res['brief']->public_url,
                ];
            }
        } elseif ($status === 'duplicate') {
            $counts['duplicates']++;
        } elseif ($status === 'rectification_incident') {
            $counts['incidents']++;
            $tgPending[] = [
                'title'  => 'Incidencia / Rectificación editorial #' . ($res['incident_id'] ?? '?'),
                'reason' => (string) ($res['reason'] ?? 'Rectificación o contradicción factual detectada.'),
                'action' => 'Revisar comparativa anterior/nuevo en Bandeja Editorial.',
            ];
        } elseif (in_array($status, ['deferred_limit', 'deferred_lock'], true)) {
            $counts['deferred']++;
        } elseif ($status === 'skipped_historical') {
            $counts['historical']++;
        } elseif (in_array($status, ['held_review', 'held_security', 'held_embargo'], true)) {
            $counts['held']++;
            $tgPending[] = [
                'title'  => (string) ($res['post']?->title ?? $res['brief']?->headline ?? 'Correo retenido'),
                'reason' => (string) ($res['block_reason'] ?? 'Revisión editorial requerida.'),
                'action' => $res['required_action'] ?? null,
            ];
        }
    }

    /**
     * Recupera y reprocesa un borrador existente por su ID sin duplicar el Post ni la ingesta.
     *
     * @return array{ok: bool, post_id: int, status: string, message: string}
     */
    public function reprocessDraftById(int $postId, ?ThemeSetting $settings = null, int $reserveCalls = 0): array
    {
        $settings ??= ThemeSetting::current();
        $post = Post::withTrashed()->with('sanitizedMeta')->findOrFail($postId);
        $meta = $post->sanitizedMeta;
        if ($post->trashed() || $post->status === 'rejected' || $meta?->security_status === 'rejected') {
            return [
                'ok'      => false,
                'post_id' => $post->id,
                'status'  => 'skipped_rejected',
                'message' => "El borrador #{$post->id} está rechazado o en papelera; se respeta la decisión editorial.",
            ];
        }
        if ($post->is_published || $post->status === 'published') {
            return [
                'ok'      => false,
                'post_id' => $post->id,
                'status'  => 'skipped_published',
                'message' => "El artículo #{$post->id} ya está publicado; se conserva intacto.",
            ];
        }
        if ($meta?->manually_modified_at !== null) {
            return [
                'ok'      => false,
                'post_id' => $post->id,
                'status'  => 'skipped_manual_edit',
                'message' => "El borrador #{$post->id} tiene ediciones manuales previas; se conserva intacto.",
            ];
        }

        $ingestion = ExternalNewsIngestion::query()->where('post_id', $post->id)->latest('id')->first();
        $payload = data_get($ingestion?->details, 'retry_payload');
        $rawBody = is_array($payload) ? trim((string) ($payload['body'] ?? '')) : '';
        if ($rawBody === '') {
            return [
                'ok'      => false,
                'post_id' => $post->id,
                'status'  => 'missing_original',
                'message' => "El borrador #{$post->id} no conserva el correo original; no se usa el texto generado como evidencia factual.",
            ];
        }

        $cachedStage1 = data_get($ingestion?->details, 'stage1_result');
        $neededCalls = (is_array($cachedStage1) && ! empty($cachedStage1)) ? 1 : 2;
        $maxAiCalls = (int) ($settings->ai_daily_max_calls ?? 30);
        $callsToday = $this->usageTracker->getCallsToday();
        if ($this->usageTracker->isDailyLimitReached($settings) || ($maxAiCalls > 0 && ($maxAiCalls - $callsToday) < ($reserveCalls + $neededCalls))) {
            return [
                'ok'      => false,
                'post_id' => $post->id,
                'status'  => 'deferred_limit',
                'message' => sprintf(
                    'Cupo IA reservado o agotado (%d/%d, reserva=%d, mínimo requerido=%d).',
                    $callsToday,
                    $maxAiCalls,
                    $reserveCalls,
                    $neededCalls
                ),
            ];
        }

        $subject = (string) ($post->source_subject ?: $post->title);

        $pipelineResult = $this->aiPipeline->process([
            'subject'           => $subject,
            'body'              => $rawBody,
            'sender'            => (string) ($post->author_email ?? ''),
            'message_id'        => (string) ($post->sanitizedMeta?->source_message_id ?? "reprocess-post-{$post->id}"),
            'account'           => $ingestion?->mailbox ?? 'sevenrockradio@gmail.com',
            'cached_stage1'     => $cachedStage1,
            'reprocess_post_id' => $post->id,
        ]);

        if (($pipelineResult['status'] ?? '') !== 'draft_ready') {
            if ($ingestion && ! empty($pipelineResult['stage1_data'])) {
                $det = is_array($ingestion->details) ? $ingestion->details : [];
                $det['stage1_result'] = $pipelineResult['stage1_data'];
                $ingestion->details = $det;
                $ingestion->save();
            }

            return [
                'ok'      => false,
                'post_id' => $post->id,
                'status'  => (string) ($pipelineResult['status'] ?? 'failed'),
                'message' => (string) ($pipelineResult['failure_reason'] ?? 'No se pudo completar la redacción bilingüe.'),
            ];
        }

        $draft = $pipelineResult['draft'] ?? [];
        $content = EditorialStyleGuide::cleanHtmlBody((string) ($draft['content'] ?? ''));
        $excerpt = Post::sanitizeExcerpt((string) ($draft['excerpt'] ?? ''), $content, 175);
        $titleEn = trim((string) ($draft['title_en'] ?? '')) ?: null;
        $contentEnRaw = trim((string) ($draft['content_en'] ?? ''));
        $contentEn = $contentEnRaw !== '' ? EditorialStyleGuide::cleanHtmlBody($contentEnRaw) : null;
        $excerptEn = ($titleEn && $contentEn) ? Post::sanitizeExcerpt((string) ($draft['excerpt_en'] ?? ''), $contentEn, 175) : null;

        // Preserve existing cover, draft status, and non-resolved blockers
        $post->update([
            'title'      => trim((string) ($draft['title'] ?? $post->title)) ?: $post->title,
            'excerpt'    => $excerpt,
            'content'    => $content,
            'title_en'   => $titleEn,
            'excerpt_en' => $excerptEn,
            'content_en' => $contentEn,
            'status'     => 'draft',
            'is_published' => false,
        ]);

        $freshPost = $post->fresh(['sanitizedMeta']);
        $freshMeta = $freshPost->sanitizedMeta;
        $consistency = $pipelineResult['consistency'] ?? null;
        $isConsistent = is_array($consistency) ? (($consistency['is_consistent'] ?? true) !== false) : true;
        $discrepancyMsg = trim((string) ($consistency['reason'] ?? ($draft['editorial_warning'] ?? '')));

        if ($freshMeta) {
            if (! $isConsistent && $discrepancyMsg !== '') {
                $freshMeta->incident_reason = $discrepancyMsg;
                $freshMeta->security_status = 'needs_review';
            } elseif ($freshPost->hasBilingualContent()) {
                // Etapa 2 válida y consistente: limpiar incidencias previas de Etapa 2 no disponible
                $oldReason = trim((string) ($freshMeta->incident_reason ?? ''));
                if ($oldReason !== '' && str_contains(mb_strtolower($oldReason), 'etapa 2 no estuvo disponible')) {
                    $freshMeta->incident_reason = $discrepancyMsg !== '' ? $discrepancyMsg : null;
                }
            }
            $freshMeta->save();
        }

        $readiness = $freshPost->computeEditorialReadiness($freshMeta);
        $freshPost->update(['editorial_readiness' => $readiness]);

        if (! $freshPost->hasBilingualContent()) {
            return [
                'ok'      => false,
                'post_id' => $freshPost->id,
                'status'  => 'held_incomplete_bilingual',
                'message' => 'Redacción incompleta: falta versión editorial completa en español o inglés.',
            ];
        }

        if (! $isConsistent || $discrepancyMsg !== '') {
            return [
                'ok'      => false,
                'post_id' => $freshPost->id,
                'status'  => 'held_discrepancies',
                'message' => $discrepancyMsg !== '' ? $discrepancyMsg : 'Discrepancia factual detectada en la comprobación editorial.',
            ];
        }

        return [
            'ok'      => true,
            'post_id' => $freshPost->id,
            'status'  => 'prepared',
            'message' => "Borrador #{$freshPost->id} preparado en ES/EN con verificación completa (sin publicar).",
        ];
    }
}
