<?php

declare(strict_types=1);

namespace App\Services\ReleaseIntake;

use App\Mail\ReleaseDataRequestMail;
use App\Models\MarketingMailAccount;
use App\Models\NewRelease;
use App\Models\RadioMaterialItem;
use App\Models\ReleaseDataRequest;
use App\Services\EmailSecurityVerifier;
use App\Services\FileUploadService;
use App\Support\ReleasePublicContentPolicy;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\MailFake;
use Throwable;

class ReleaseDataRequestService
{
    public const PRESS_SENDER = 'press.sevenrockradio@gmail.com';

    public function __construct(
        protected ReleasePromoterNotice $promoterNotice,
        protected ReleaseSocialLinks $socialLinks,
        protected EmailSecurityVerifier $securityVerifier,
    ) {}

    public function resolveVerifiedContactEmail(NewRelease $release): ?string
    {
        if ($release->origin === 'email') {
            return $this->promoterNotice->recipientFor($release);
        }

        if ($release->origin === 'submission') {
            $candidate = strtolower(trim((string) ($release->author_email ?: $release->trackSubmission?->contact_email)));
            if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
                $ignored = [
                    'dark.vader.agent@gmail.com',
                    'prog.sevenrockradio@gmail.com',
                    self::PRESS_SENDER,
                ];
                if (! in_array($candidate, $ignored, true) && ! str_contains($candidate, 'noreply') && ! str_contains($candidate, 'no-reply')) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * @param  array<int, string>  $fieldsToConfirm
     * @return array<string, mixed>
     */
    public function sendRequest(
        NewRelease $release,
        ?int $adminId = null,
        int $ttlDays = 14,
        bool $dryRun = false,
        array $fieldsToConfirm = []
    ): array {
        $batchLock = Cache::lock('radio:missing-requests-batch', 30);
        if (! $batchLock->get()) {
            return ['ok' => false, 'status' => 'in_progress', 'message' => 'Otro proceso de solicitudes está en curso; reintenta en unos segundos.'];
        }

        $releaseLock = Cache::lock('release-data-request:'.$release->id, 30);
        if (! $releaseLock->get()) {
            $batchLock->release();

            return ['ok' => false, 'status' => 'in_progress', 'message' => 'Solicitud en curso por otro proceso.'];
        }

        try {
            $prep = DB::transaction(function () use ($release, $adminId, $ttlDays, $dryRun, $fieldsToConfirm): array {
                /** @var NewRelease $locked */
                $locked = NewRelease::query()->lockForUpdate()->findOrFail($release->id);

                if ($locked->effectiveReviewStatus() === NewRelease::REVIEW_REJECTED || $locked->security_status === 'held_security') {
                    return ['ok' => false, 'status' => 'ineligible', 'message' => 'El lanzamiento está rechazado o bajo retención de seguridad.'];
                }

                $existing = ReleaseDataRequest::query()
                    ->where('new_release_id', $locked->id)
                    ->whereIn('status', [
                        ReleaseDataRequest::STATUS_SENDING,
                        ReleaseDataRequest::STATUS_SENT,
                        'uncertain',
                        ReleaseDataRequest::STATUS_SUBMITTED,
                        ReleaseDataRequest::STATUS_REPLIED,
                    ])
                    ->where(function ($q): void {
                        $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
                    })
                    ->first();

                if ($existing !== null) {
                    $statusCode = $existing->status === 'uncertain' ? 'uncertain_pending_verification' : 'already_requested';
                    $msg = $existing->status === 'uncertain'
                        ? 'Resultado SMTP previo incierto; pendiente de verificación antes de reenviar.'
                        : 'Ya existe una solicitud activa o respondida para este lanzamiento; no se envía un correo repetido.';

                    return [
                        'ok' => false,
                        'status' => $statusCode,
                        'request' => $existing,
                        'message' => $msg,
                    ];
                }

                $recipient = $this->resolveVerifiedContactEmail($locked);
                if ($recipient === null) {
                    return [
                        'ok' => false,
                        'status' => 'no_verified_contact',
                        'message' => 'Sin contacto verificado para enviar la solicitud.',
                    ];
                }

                // Coordinación con solicitudes de materiales existentes (RadioMaterialItem) para el mismo caso y contacto
                if (Schema::hasTable('radio_material_items')) {
                    $outreachExists = RadioMaterialItem::query()
                        ->whereRaw('LOWER(verified_contact_email) = ?', [strtolower($recipient)])
                        ->whereIn('missing_request_status', ['sending', 'sent', 'uncertain', 'replied'])
                        ->where(function ($q) use ($locked): void {
                            $title = mb_strtolower(trim((string) $locked->title));
                            $q->whereRaw('LOWER(TRIM(release_title)) = ?', [$title]);
                            if (filled($locked->source_subject)) {
                                $q->orWhereRaw('LOWER(TRIM(subject)) = ?', [mb_strtolower(trim((string) $locked->source_subject))]);
                            }
                        })
                        ->exists();

                    if ($outreachExists) {
                        return [
                            'ok' => false,
                            'status' => 'already_requested_by_outreach',
                            'message' => 'Ya existe una solicitud de materiales en curso o enviada para este mismo lanzamiento y contacto.',
                        ];
                    }
                }

                // Límite diario coordinado (2/día por defecto, compartido con radio_outreach) y enfriamiento por contacto
                $tz = config('app.timezone', 'Europe/Madrid');
                $todayStartApp = now($tz)->startOfDay()->setTimezone(config('app.timezone', 'UTC'));
                $dailyLimit = max(1, (int) config('services.radio_outreach.daily_limit', 2));

                $contactedTodayRelease = ReleaseDataRequest::query()
                    ->whereRaw('LOWER(recipient_email) = ?', [strtolower($recipient)])
                    ->whereIn('status', [
                        ReleaseDataRequest::STATUS_SENDING,
                        ReleaseDataRequest::STATUS_SENT,
                        'uncertain',
                        ReleaseDataRequest::STATUS_SUBMITTED,
                        ReleaseDataRequest::STATUS_REPLIED,
                    ])
                    ->where('sent_at', '>=', $todayStartApp)
                    ->exists();

                $contactedTodayOutreach = Schema::hasTable('radio_material_items')
                    ? RadioMaterialItem::query()
                        ->whereRaw('LOWER(verified_contact_email) = ?', [strtolower($recipient)])
                        ->whereIn('missing_request_status', ['sending', 'sent', 'uncertain'])
                        ->where('missing_request_sent_at', '>=', $todayStartApp)
                        ->exists()
                    : false;

                if (! $dryRun && ($contactedTodayRelease || $contactedTodayOutreach)) {
                    return [
                        'ok' => false,
                        'status' => 'contact_cooldown_active',
                        'message' => 'El contacto ya recibió una solicitud hoy (enfriamiento vigente).',
                    ];
                }

                $releaseSentToday = ReleaseDataRequest::query()
                    ->whereIn('status', [
                        ReleaseDataRequest::STATUS_SENDING,
                        ReleaseDataRequest::STATUS_SENT,
                        'uncertain',
                        ReleaseDataRequest::STATUS_SUBMITTED,
                        ReleaseDataRequest::STATUS_REPLIED,
                    ])
                    ->where('sent_at', '>=', $todayStartApp)
                    ->count();

                $outreachSentToday = Schema::hasTable('radio_material_items')
                    ? RadioMaterialItem::query()
                        ->whereIn('missing_request_status', ['sent', 'uncertain'])
                        ->where('missing_request_sent_at', '>=', $todayStartApp)
                        ->count()
                    : 0;

                if (! $dryRun && ($releaseSentToday + $outreachSentToday) >= $dailyLimit) {
                    return [
                        'ok' => false,
                        'status' => 'daily_limit_reached',
                        'message' => "Límite diario coordinado de solicitudes alcanzado ({$dailyLimit}/día).",
                    ];
                }

                $missing = $locked->missingDataForRequest($fieldsToConfirm);
                if ($missing === []) {
                    return [
                        'ok' => false,
                        'status' => 'nothing_missing',
                        'message' => 'La ficha ya cuenta con todos los datos y materiales solicitables al remitente.',
                    ];
                }

                $plainToken = Str::random(48);
                $expiresAt = now()->addDays(max(1, $ttlDays));
                $requestCode = sprintf('SRR-REL-%d-%s', $locked->id, strtoupper(Str::random(6)));
                $messageId = sprintf('release-req-%d-%s@sevenrockradio.com', $locked->id, strtolower(Str::random(10)));

                $snapshot = $this->captureSnapshot($locked);

                if ($dryRun) {
                    $preview = new ReleaseDataRequest([
                        'new_release_id' => $locked->id,
                        'token_hash' => ReleaseDataRequest::hashToken($plainToken),
                        'request_code' => $requestCode,
                        'recipient_email' => $recipient,
                        'requested_fields' => array_keys($missing),
                        'snapshot_at_request' => $snapshot,
                        'status' => ReleaseDataRequest::STATUS_PENDING,
                        'sent_message_id' => $messageId,
                        'expires_at' => $expiresAt,
                        'created_by' => $adminId,
                    ]);

                    return [
                        'ok' => true,
                        'dry_run' => true,
                        'release' => $locked,
                        'request' => $preview,
                        'recipient' => $recipient,
                        'requested_fields' => array_keys($missing),
                        'completion_url' => URL::temporarySignedRoute('release-completion.edit', $expiresAt, ['token' => $plainToken]),
                    ];
                }

                $record = ReleaseDataRequest::query()->create([
                    'new_release_id' => $locked->id,
                    'token_hash' => ReleaseDataRequest::hashToken($plainToken),
                    'request_code' => $requestCode,
                    'recipient_email' => $recipient,
                    'requested_fields' => array_keys($missing),
                    'snapshot_at_request' => $snapshot,
                    'status' => ReleaseDataRequest::STATUS_SENDING,
                    'sent_message_id' => $messageId,
                    'sent_at' => now(),
                    'expires_at' => $expiresAt,
                    'created_by' => $adminId,
                ]);

                return [
                    'ok' => true,
                    'dry_run' => false,
                    'release' => $locked,
                    'request' => $record,
                    'recipient' => $recipient,
                    'requested_fields' => array_keys($missing),
                    'completion_url' => URL::temporarySignedRoute('release-completion.edit', $expiresAt, ['token' => $plainToken]),
                ];
            });

            if (! ($prep['ok'] ?? false) || ! empty($prep['dry_run'])) {
                return $prep;
            }

            /** @var ReleaseDataRequest $record */
            $record = $prep['request'];
            /** @var NewRelease $locked */
            $locked = $prep['release'];

            $sendResult = $this->sendViaPressMailer($prep['recipient'], $locked, $record, $prep['completion_url']);

            if ($sendResult['ok']) {
                $record->update([
                    'status' => ReleaseDataRequest::STATUS_SENT,
                    'sent_at' => now(),
                    'sent_message_id' => $sendResult['message_id'] ?: $record->sent_message_id,
                ]);

                return [
                    'ok' => true,
                    'status' => 'sent',
                    'request' => $record->fresh(),
                    'recipient' => $prep['recipient'],
                    'requested_fields' => $prep['requested_fields'],
                    'completion_url' => $prep['completion_url'],
                ];
            }

            $newStatus = ! empty($sendResult['uncertain']) ? 'uncertain' : ReleaseDataRequest::STATUS_FAILED;
            $record->update([
                'status' => $newStatus,
            ]);

            Log::error('ReleaseDataRequestService: incidencia al enviar solicitud de datos faltantes.', [
                'new_release_id' => $locked->id,
                'request_id' => $record->id,
                'status' => $newStatus,
                'error' => $sendResult['message'] ?? 'unknown',
            ]);

            return [
                'ok' => false,
                'status' => $newStatus === 'uncertain' ? 'uncertain' : 'send_failed',
                'request' => $record->fresh(),
                'message' => $newStatus === 'uncertain'
                    ? 'Resultado SMTP incierto (timeout o corte temporal); solicitud retenida sin reenviar para evitar duplicados.'
                    : 'No se pudo enviar la solicitud por correo.',
            ];
        } finally {
            $releaseLock->release();
            $batchLock->release();
        }
    }

    /**
     * Aplica datos y archivos recibidos (desde formulario web o respuesta de correo)
     * preservando cambios manuales del administrador, sin auto-verificar ni auto-publicar.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function applySubmission(
        ReleaseDataRequest $dataRequest,
        array $input,
        ?UploadedFile $coverFile = null,
        ?UploadedFile $audioFile = null,
        string $channel = 'web_form'
    ): array {
        return DB::transaction(function () use ($dataRequest, $input, $coverFile, $audioFile, $channel): array {
            /** @var ReleaseDataRequest $lockedRequest */
            $lockedRequest = ReleaseDataRequest::query()->lockForUpdate()->findOrFail($dataRequest->id);

            if ($lockedRequest->isCancelled()) {
                return [
                    'ok' => false,
                    'status' => 'cancelled',
                    'message' => 'Esta solicitud ha sido cancelada y no admite cambios.',
                ];
            }

            if ($lockedRequest->isExpired()) {
                if ($lockedRequest->status !== ReleaseDataRequest::STATUS_EXPIRED) {
                    $lockedRequest->update(['status' => ReleaseDataRequest::STATUS_EXPIRED]);
                }

                return [
                    'ok' => false,
                    'status' => 'expired',
                    'message' => 'El enlace o solicitud ha caducado.',
                ];
            }

            /** @var NewRelease $release */
            $release = NewRelease::query()->lockForUpdate()->findOrFail($lockedRequest->new_release_id);
            $snapshot = (array) ($lockedRequest->snapshot_at_request ?? []);
            $requestedFields = (array) ($lockedRequest->requested_fields ?? []);

            $scalarInput = array_filter($input, static fn ($v): bool => ! ($v instanceof UploadedFile));
            $submissionFingerprint = hash('sha256', (string) json_encode([
                'input' => $scalarInput,
                'cover' => $coverFile?->getClientOriginalName().':'.$coverFile?->getSize(),
                'audio' => $audioFile?->getClientOriginalName().':'.$audioFile?->getSize(),
            ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

            if ($lockedRequest->last_submission_hash === $submissionFingerprint && $lockedRequest->submissions_count > 0) {
                return [
                    'ok' => true,
                    'status' => 'duplicate_submission',
                    'release' => $release,
                    'request' => $lockedRequest,
                    'updated_fields' => [],
                    'preserved_fields' => [],
                    'conflicting_proposals' => [],
                    'remaining_missing' => $release->missingDataForRequest(),
                ];
            }

            $updates = [];
            $updatedFields = [];
            $preservedFields = [];
            $conflictingProposals = [];

            // 1. Tipo de lanzamiento
            if (filled($input['release_type'] ?? null) && array_key_exists((string) $input['release_type'], NewRelease::RELEASE_TYPES)) {
                $proposed = (string) $input['release_type'];
                if ($this->canPopulateField($release, 'release_type', $snapshot, $lockedRequest->sent_at, $requestedFields)) {
                    $updates['release_type'] = $proposed;
                    $updatedFields[] = 'release_type';
                } elseif ((string) $release->release_type !== $proposed) {
                    $preservedFields[] = 'release_type';
                    $conflictingProposals['release_type'] = $proposed;
                }
            }

            // 2. Fecha de lanzamiento musical
            if (filled($input['released_at'] ?? null)) {
                try {
                    $proposedDate = Carbon::parse((string) $input['released_at'])->toDateString();
                    if ($this->canPopulateField($release, 'released_at', $snapshot, $lockedRequest->sent_at, $requestedFields)) {
                        $updates['released_at'] = $proposedDate;
                        $updatedFields[] = 'released_at';
                    } elseif ($release->released_at?->toDateString() !== $proposedDate) {
                        $preservedFields[] = 'released_at';
                        $conflictingProposals['released_at'] = $proposedDate;
                    }
                } catch (Throwable) {
                }
            }

            // 3. Permiso o crédito de portada
            if (filled($input['cover_permission_credit'] ?? null)) {
                $proposedCredit = mb_substr(trim((string) $input['cover_permission_credit']), 0, 255);
                if ($this->canPopulateField($release, 'cover_permission_credit', $snapshot, $lockedRequest->sent_at, $requestedFields)) {
                    $updates['cover_permission_credit'] = $proposedCredit;
                    $updatedFields[] = 'cover_permission_credit';
                } elseif (trim((string) $release->cover_permission_credit) !== $proposedCredit) {
                    $preservedFields[] = 'cover_permission_credit';
                    $conflictingProposals['cover_permission_credit'] = $proposedCredit;
                }
            }

            // 4. Enlaces (oficial y redes musicales)
            foreach (['spotify', 'youtube', 'facebook', 'instagram'] as $network) {
                $col = $network.'_url';
                if (filled($input[$col] ?? null)) {
                    $normalized = $this->socialLinks->normalize((string) $input[$col], $network);
                    if ($normalized !== null) {
                        if ($this->canPopulateField($release, $col, $snapshot, $lockedRequest->sent_at, $requestedFields)) {
                            $updates[$col] = $normalized;
                            $updatedFields[] = $col;
                        } elseif (trim((string) $release->{$col}) !== $normalized) {
                            $preservedFields[] = $col;
                            $conflictingProposals[$col] = $normalized;
                        }
                    }
                }
            }

            if (filled($input['official_url'] ?? null)) {
                $safeOfficial = ReleasePublicContentPolicy::filterOfficialPublicUrl((string) $input['official_url']);
                if ($safeOfficial !== null) {
                    if ($this->canPopulateField($release, 'official_url', $snapshot, $lockedRequest->sent_at, $requestedFields)) {
                        $updates['official_url'] = $safeOfficial;
                        $updatedFields[] = 'official_url';
                    } elseif (trim((string) $release->official_url) !== $safeOfficial) {
                        $preservedFields[] = 'official_url';
                        $conflictingProposals['official_url'] = $safeOfficial;
                    }
                }
            }

            // 5. Subida validada de portada (solo si falta portada válida o fue marcada para corrección y no editada por admin)
            if ($coverFile !== null) {
                if (! $this->isValidImageFile($coverFile->getRealPath(), $coverFile->getClientOriginalName())) {
                    return [
                        'ok' => false,
                        'status' => 'invalid_cover',
                        'message' => 'El archivo de portada no corresponde a una imagen JPG, PNG o WebP válida.',
                    ];
                }

                if ($this->canPopulateField($release, 'cover_image', $snapshot, $lockedRequest->sent_at, $requestedFields)) {
                    $uploaded = app(FileUploadService::class)->upload($coverFile, 'catalog/releases/covers');
                    $updates['cover_image'] = $uploaded['url'];
                    $updates['cover_source'] = $channel === 'email_reply' ? 'Respuesta directa del promotor' : 'Formulario de solicitud de datos';
                    $updatedFields[] = 'cover_image';
                } else {
                    $preservedFields[] = 'cover_image';
                    $conflictingProposals['cover_image'] = $coverFile->getClientOriginalName();
                }
            }

            // 6. Subida validada de audio SOLO MP3 y almacenamiento privado explícito (sin fallback público ni permiso de emisión)
            if ($audioFile !== null) {
                if (! $this->isValidMp3File($audioFile->getRealPath(), $audioFile->getClientOriginalName())) {
                    return [
                        'ok' => false,
                        'status' => 'invalid_audio',
                        'message' => 'Solo se admiten archivos de audio MP3 válidos (contenido MPEG/ID3 verificado).',
                    ];
                }

                if ($this->canPopulateField($release, 'audio_path', $snapshot, $lockedRequest->sent_at, $requestedFields)) {
                    $filename = Str::uuid().'.mp3';
                    $privatePath = Storage::disk('local')->putFileAs('private/releases/audio', $audioFile, $filename);
                    $updates['audio_path'] = $privatePath;
                    $updatedFields[] = 'audio_path';
                } else {
                    $preservedFields[] = 'audio_path';
                    $conflictingProposals['audio_path'] = $audioFile->getClientOriginalName();
                }
            }

            // Nunca tocar reseñas editoriales, ni marcar verificado, ni conceder emisión, ni auto-publicar
            if ($updates !== []) {
                $release->forceFill($updates)->save();
            }

            $freshRelease = $release->fresh();
            $remainingMissing = $freshRelease->missingDataForRequest();

            $lockedRequest->forceFill([
                'status' => $channel === 'email_reply' ? ReleaseDataRequest::STATUS_REPLIED : ReleaseDataRequest::STATUS_SUBMITTED,
                'responded_at' => now(),
                'response_channel' => $channel,
                'last_submission_hash' => $submissionFingerprint,
                'submissions_count' => $lockedRequest->submissions_count + 1,
                'received_payload' => [
                    'channel' => $channel,
                    'received_at' => now()->toIso8601String(),
                    'updated_fields' => array_values(array_unique($updatedFields)),
                    'preserved_fields' => array_values(array_unique($preservedFields)),
                    'conflicting_proposals' => $conflictingProposals,
                    'remaining_missing_keys' => array_keys($remainingMissing),
                ],
            ])->save();

            return [
                'ok' => true,
                'status' => 'updated',
                'release' => $freshRelease,
                'request' => $lockedRequest->fresh(),
                'updated_fields' => array_values(array_unique($updatedFields)),
                'preserved_fields' => array_values(array_unique($preservedFields)),
                'conflicting_proposals' => $conflictingProposals,
                'remaining_missing' => $remainingMissing,
            ];
        });
    }

    /**
     * Localiza de forma inequívoca una solicitud abierta por In-Reply-To/References o código SRR-REL-.
     *
     * @param  array<string, mixed>  $payload
     */
    public function findMatchingRequestForEmail(array $payload): ?ReleaseDataRequest
    {
        $headers = (string) ($payload['raw_headers'] ?? '');
        $inReplyTo = (string) ($payload['in_reply_to'] ?? '');
        $references = (string) ($payload['references'] ?? '');
        $subject = (string) ($payload['subject'] ?? '');
        $bodyText = (string) ($payload['body_text'] ?? '');

        $haystackHeaders = $inReplyTo.' '.$references.' '.$headers;
        if (preg_match('/release-req-(\d+)-[a-z0-9]+@sevenrockradio\.com/i', $haystackHeaders, $m)) {
            $match = ReleaseDataRequest::query()
                ->where('sent_message_id', $m[0])
                ->first();
            if ($match !== null) {
                return $match;
            }
        }

        if (preg_match('/\b(SRR-REL-\d+-[A-Z0-9]{4,12})\b/i', $subject.' '.$bodyText.' '.$headers, $m)) {
            $match = ReleaseDataRequest::query()
                ->where('request_code', strtoupper($m[1]))
                ->first();
            if ($match !== null) {
                return $match;
            }
        }

        return null;
    }

    /**
     * Procesa una respuesta por correo electrónico vinculada a una solicitud previa,
     * incluyendo adjuntos MIME reales (imagen de portada y audio MP3).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function processEmailReply(ReleaseDataRequest $dataRequest, array $payload): array
    {
        if ($dataRequest->isClosed()) {
            return [
                'ok' => false,
                'status' => $dataRequest->isCancelled() ? 'cancelled' : 'expired',
                'message' => 'La solicitud asociada ya no está vigente.',
            ];
        }

        $senderEmail = strtolower(trim((string) ($payload['sender_email'] ?? '')));
        if ($senderEmail === '' || strcasecmp($senderEmail, (string) $dataRequest->recipient_email) !== 0) {
            return [
                'ok' => false,
                'status' => 'sender_mismatch',
                'message' => 'El remitente de la respuesta no coincide con el contacto verificado de la solicitud.',
            ];
        }

        $rawHeaders = (string) ($payload['raw_headers'] ?? '');
        if ($rawHeaders !== '') {
            $auth = $this->securityVerifier->verify($senderEmail, $rawHeaders);
            if ($auth['is_spoofing']) {
                return [
                    'ok' => false,
                    'status' => 'spoofing_rejected',
                    'message' => 'Respuesta rechazada por fallo de autenticación del remitente.',
                ];
            }
        }

        $bodyText = trim((string) ($payload['body_text'] ?? ''));
        $bodyHtml = (string) ($payload['body_html'] ?? '');

        $extracted = [];

        $social = $this->socialLinks->extract($bodyText, $bodyHtml, (string) ($dataRequest->newRelease?->artist_name ?? ''));
        foreach (['spotify', 'youtube', 'facebook', 'instagram'] as $network) {
            if (! empty($social['selected'][$network])) {
                $extracted[$network.'_url'] = $social['selected'][$network];
            }
        }

        if (preg_match_all('/https?:\/\/[^\s<>"\'\)]+/i', $bodyText, $urlMatches)) {
            foreach ($urlMatches[0] as $candidateUrl) {
                $candidateUrl = rtrim($candidateUrl, '.,;');
                if (str_contains($candidateUrl, 'spotify.com') && empty($extracted['spotify_url'])) {
                    $extracted['spotify_url'] = $candidateUrl;
                } elseif ((str_contains($candidateUrl, 'youtube.com') || str_contains($candidateUrl, 'youtu.be')) && empty($extracted['youtube_url'])) {
                    $extracted['youtube_url'] = $candidateUrl;
                } elseif (empty($extracted['official_url']) && ReleasePublicContentPolicy::filterOfficialPublicUrl($candidateUrl) !== null) {
                    $extracted['official_url'] = $candidateUrl;
                }
            }
        }

        if (preg_match('/\b(single|sencillo)\b/iu', $bodyText)) {
            $extracted['release_type'] = 'single';
        } elseif (preg_match('/\b(ep)\b/iu', $bodyText)) {
            $extracted['release_type'] = 'ep';
        } elseif (preg_match('/\b(album|álbum|lp)\b/iu', $bodyText)) {
            $extracted['release_type'] = 'album';
        }

        if (preg_match('/\b(20\d{2}-\d{2}-\d{2})\b/', $bodyText, $dm)) {
            $extracted['released_at'] = $dm[1];
        } elseif (preg_match('/\b(\d{1,2})\/(\d{1,2})\/(20\d{2})\b/', $bodyText, $dm)) {
            $extracted['released_at'] = sprintf('%04d-%02d-%02d', (int) $dm[3], (int) $dm[2], (int) $dm[1]);
        }

        if (preg_match('/(?:permiso(?:\s+de\s+portada)?|cr[eé]dito(?:\s+de\s+portada)?|photo\s+credit|cover\s+credit)\s*[:\-]\s*(.+)/iu', $bodyText, $cm)) {
            $extracted['cover_permission_credit'] = trim($cm[1]);
        }

        $coverFile = $payload['cover_file'] ?? null;
        $audioFile = $payload['audio_file'] ?? null;
        $tempFiles = [];

        try {
            foreach ((array) ($payload['reply_attachments'] ?? []) as $att) {
                if (! is_array($att)) {
                    continue;
                }
                $name = trim((string) ($att['name'] ?? ''));
                $content = (string) ($att['content'] ?? '');
                $mime = strtolower(trim((string) ($att['mime'] ?? '')));
                if ($name === '' || $content === '') {
                    continue;
                }

                $tmpPath = tempnam(sys_get_temp_dir(), 'srr_reply_');
                if ($tmpPath === false) {
                    continue;
                }
                file_put_contents($tmpPath, $content);
                $tempFiles[] = $tmpPath;

                $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                if ($coverFile === null && in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true) && $this->isValidImageFile($tmpPath, $name)) {
                    $coverFile = new UploadedFile($tmpPath, $name, $mime ?: 'image/jpeg', null, true);
                } elseif ($audioFile === null && $ext === 'mp3' && $this->isValidMp3File($tmpPath, $name)) {
                    $audioFile = new UploadedFile($tmpPath, $name, 'audio/mpeg', null, true);
                }
            }

            return $this->applySubmission(
                $dataRequest,
                $extracted,
                $coverFile instanceof UploadedFile ? $coverFile : null,
                $audioFile instanceof UploadedFile ? $audioFile : null,
                'email_reply'
            );
        } finally {
            foreach ($tempFiles as $tmpPath) {
                @unlink($tmpPath);
            }
        }
    }

    public function isValidImageFile(string|false $path, string $originalName): bool
    {
        if (! is_string($path) || $path === '' || ! is_file($path)) {
            return false;
        }

        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (! in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            return false;
        }

        $info = @getimagesize($path);
        if (! is_array($info)) {
            return false;
        }

        return in_array($info[2] ?? 0, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true);
    }

    public function isValidMp3File(string|false $path, string $originalName): bool
    {
        if (! is_string($path) || $path === '' || ! is_file($path)) {
            return false;
        }

        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if ($ext !== 'mp3') {
            return false;
        }

        $bytes = @file_get_contents($path, false, null, 0, 16);
        if (! is_string($bytes) || strlen($bytes) < 4) {
            return false;
        }

        // Rechazar explícitamente WAV (RIFF) y OGG (OggS)
        if (str_starts_with($bytes, 'RIFF') || str_starts_with($bytes, 'OggS')) {
            return false;
        }

        $isId3 = str_starts_with($bytes, 'ID3');
        $isMpegFrame = (ord($bytes[0]) === 0xFF) && ((ord($bytes[1]) & 0xE0) === 0xE0);

        return $isId3 || $isMpegFrame;
    }

    /**
     * @return array{ok: bool, uncertain: bool, message: string, message_id?: ?string}
     */
    protected function sendViaPressMailer(
        string $recipient,
        NewRelease $release,
        ReleaseDataRequest $record,
        string $completionUrl
    ): array {
        $mailable = new ReleaseDataRequestMail($release, $record, $completionUrl);
        $account = MarketingMailAccount::query()->where('email', self::PRESS_SENDER)->where('is_active', true)->first();

        if (! $account || empty($account->smtp_password)) {
            if (app()->environment('testing') && Mail::getFacadeRoot() instanceof MailFake) {
                try {
                    Mail::to($recipient)->send($mailable);

                    return ['ok' => true, 'uncertain' => false, 'message' => 'Enviado (simulado).', 'message_id' => $record->sent_message_id];
                } catch (Throwable $e) {
                    $msg = $e->getMessage();
                    $uncertain = (bool) preg_match('/timed?\s*out|connection\s+(?:closed|lost|reset)|broken\s+pipe|eof|\b421\b|\b450\b|\b451\b|\b452\b/i', $msg);

                    return ['ok' => false, 'uncertain' => $uncertain, 'message' => $msg];
                }
            }

            return ['ok' => false, 'uncertain' => false, 'message' => 'Cuenta SMTP press.sevenrockradio@gmail.com no disponible.'];
        }

        config([
            'mail.mailers.press_notices' => [
                'transport' => 'smtp',
                'scheme' => 'smtps',
                'host' => $account->smtp_host ?: 'smtp.gmail.com',
                'port' => (int) ($account->smtp_port ?: 465),
                'username' => $account->email,
                'password' => $account->smtp_password,
                'timeout' => 15,
            ],
        ]);

        try {
            $sentMsg = Mail::mailer('press_notices')->to($recipient)->send($mailable);
            $messageId = $record->sent_message_id;
            if (is_object($sentMsg)) {
                if (method_exists($sentMsg, 'getSymfonySentMessage') && $sentMsg->getSymfonySentMessage()) {
                    $messageId = (string) $sentMsg->getSymfonySentMessage()->getMessageId();
                } elseif (method_exists($sentMsg, 'getMessageId')) {
                    $messageId = (string) $sentMsg->getMessageId();
                }
            }

            return ['ok' => true, 'uncertain' => false, 'message' => 'Enviado correctamente.', 'message_id' => $messageId ?: $record->sent_message_id];
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            $uncertain = (bool) preg_match('/timed?\s*out|connection\s+(?:closed|lost|reset)|broken\s+pipe|eof|\b421\b|\b450\b|\b451\b|\b452\b/i', $msg);

            return ['ok' => false, 'uncertain' => $uncertain, 'message' => $msg];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function captureSnapshot(NewRelease $release): array
    {
        return [
            'release_type' => $release->release_type,
            'released_at' => $release->released_at?->toDateString(),
            'cover_image' => $release->cover_image,
            'cover_permission_credit' => $release->cover_permission_credit,
            'official_url' => $release->official_url,
            'spotify_url' => $release->spotify_url,
            'youtube_url' => $release->youtube_url,
            'facebook_url' => $release->facebook_url,
            'instagram_url' => $release->instagram_url,
            'audio_path' => $release->audio_path,
        ];
    }

    /**
     * Conserva los cambios manuales del administrador:
     * - Si el campo está vacío, permite rellenarlo (salvo que el admin lo vaciara tras el envío).
     * - Si el campo no está vacío, solo permite corregirlo si fue solicitado para confirmación/corrección
     *   y no fue modificado por el administrador después de enviar la solicitud.
     *
     * @param  array<string, mixed>  $snapshot
     * @param  array<int, string>  $requestedFields
     */
    private function canPopulateField(
        NewRelease $release,
        string $field,
        array $snapshot,
        ?Carbon $sentAt,
        array $requestedFields
    ): bool {
        $currentVal = $field === 'released_at'
            ? (string) ($release->released_at?->toDateString() ?? '')
            : trim((string) ($release->{$field} ?? ''));

        $snapshotVal = trim((string) ($snapshot[$field] ?? ''));
        $adminModifiedAfterSend = $sentAt !== null
            && $release->updated_at !== null
            && $release->updated_at->gt($sentAt)
            && $currentVal !== $snapshotVal;

        if ($adminModifiedAfterSend) {
            return false;
        }

        if ($currentVal === '') {
            return true;
        }

        $isRequestedForConfirmation = in_array($field, $requestedFields, true)
            || (in_array($field, ['official_url', 'spotify_url', 'youtube_url'], true) && in_array('listening_links', $requestedFields, true));

        return $isRequestedForConfirmation;
    }
}
