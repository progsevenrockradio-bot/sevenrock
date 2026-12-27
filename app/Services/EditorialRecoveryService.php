<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\EmailPostSanitizedMeta;
use App\Models\ExternalNewsIngestion;
use App\Models\Post;
use App\Models\PressMaterialLink;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Reevaluación individual y recuperación acotada de fallos técnicos temporales (p. ej. HTTP 429)
 * sobre artículos ya importados, sin reimportar lotes ni duplicar registros.
 */
class EditorialRecoveryService
{
    public const STATUS_PENDING_RETRY = 'pending_retry';
    public const STATUS_RECOVERED = 'recovered';
    public const STATUS_PERMANENT_FAILURE = 'permanent_failure';
    public const STATUS_EXHAUSTED = 'exhausted';

    public function __construct(
        protected EditorialImageService $imageService,
        protected DvAutoPublishPolicy $autoPublishPolicy,
        protected AuditTrailService $auditTrail,
        protected ?PromotionalAutoPublishPolicy $promoPolicy = null
    ) {
        $this->promoPolicy ??= app(PromotionalAutoPublishPolicy::class);
    }

    /**
     * Reevalúa una única pieza existente respetando concurrencia, decisiones manuales,
     * embargos, rechazos y la política formal de publicación vigente.
     *
     * @return array{
     *   post_id: int,
     *   outcome: string,
     *   image_recovered: bool,
     *   reused_from_cache: bool,
     *   published: bool,
     *   next_retry_at: ?string,
     *   remaining_blockers: array<int, string>,
     *   message: string
     * }
     */
    public function reevaluatePost(
        Post $post,
        bool $isManualAction = false,
        bool $attemptAutoPublish = true,
        ?Carbon $referenceNow = null
    ): array {
        $now = $referenceNow ? $referenceNow->copy() : Carbon::now('Europe/Madrid');

        // Coordinación por pieza para evitar ejecuciones simultáneas
        $lock = Cache::lock("editorial_reeval_post:{$post->id}", 60);
        if (! $lock->get()) {
            return [
                'post_id'            => $post->id,
                'outcome'            => 'locked',
                'image_recovered'    => false,
                'reused_from_cache'  => false,
                'published'          => false,
                'next_retry_at'      => null,
                'remaining_blockers' => ['Reevaluación ya en curso para esta pieza.'],
                'message'            => 'Ya hay una reevaluación en ejecución para esta pieza.',
            ];
        }

        try {
            $post = Post::with(['sanitizedMeta', 'incidents' => fn ($q) => $q->where('resolution_status', 'pending_review')])
                ->findOrFail($post->id);

            // 1. Nunca alterar artículos ya publicados o rechazados
            if ($post->status === 'published' || $post->is_published) {
                return [
                    'post_id'            => $post->id,
                    'outcome'            => 'already_published',
                    'image_recovered'    => false,
                    'reused_from_cache'  => false,
                    'published'          => false,
                    'next_retry_at'      => null,
                    'remaining_blockers' => [],
                    'message'            => 'La pieza ya está publicada; no se realizaron cambios.',
                ];
            }

            if ($post->status === 'rejected') {
                return [
                    'post_id'            => $post->id,
                    'outcome'            => 'rejected_respected',
                    'image_recovered'    => false,
                    'reused_from_cache'  => false,
                    'published'          => false,
                    'next_retry_at'      => null,
                    'remaining_blockers' => ['Pieza rechazada por decisión editorial.'],
                    'message'            => 'La pieza está rechazada; la recuperación automática respeta esa decisión.',
                ];
            }

            $meta = $post->sanitizedMeta;
            if (! $meta) {
                return [
                    'post_id'            => $post->id,
                    'outcome'            => 'no_metadata',
                    'image_recovered'    => false,
                    'reused_from_cache'  => false,
                    'published'          => false,
                    'next_retry_at'      => null,
                    'remaining_blockers' => ['Sin metadatos editoriales recuperables asociados.'],
                    'message'            => 'Esta pieza no tiene metadatos de recuperación técnica asociados.',
                ];
            }

            // 2. Respetar modificaciones manuales previas en ejecución automática
            if (! $isManualAction && $meta->manually_modified_at !== null) {
                return [
                    'post_id'            => $post->id,
                    'outcome'            => 'manual_edit_preserved',
                    'image_recovered'    => false,
                    'reused_from_cache'  => false,
                    'published'          => false,
                    'next_retry_at'      => null,
                    'remaining_blockers' => ['Modificada manualmente por un editor; pendiente de decisión manual.'],
                    'message'            => 'La pieza tiene ediciones manuales previas; se conserva intacta.',
                ];
            }

            $imageRecovered = false;
            $reusedFromCache = false;
            $structuredImageMeta = null;

            // 3. Paso A: Validar portada existente (no basta texto no vacío) y recuperar si falta o está rota
            $coverValidation = $this->validateExistingCover($post);
            $hasCover = $coverValidation['valid'];
            $candidateUrl = trim((string) ($meta->image_candidate_url ?? ''));

            if ($hasCover) {
                $cleanedIncident = $this->stripImagePendingBlocker((string) ($meta->incident_reason ?? ''));
                $incidentChanged = $cleanedIncident !== trim((string) ($meta->incident_reason ?? ''));
                if (! empty($post->image_fetch_error) || $incidentChanged || $meta->image_recovery_status !== self::STATUS_RECOVERED) {
                    $post->image_fetch_error = null;
                    $post->save();
                    $meta->incident_reason = $cleanedIncident !== '' ? $cleanedIncident : null;
                    $meta->image_recovery_status = self::STATUS_RECOVERED;
                    $meta->image_recovery_last_error = null;
                    $meta->image_recovery_next_retry_at = null;
                    $meta->save();
                }
            } elseif (! empty($post->featured_image)) {
                // Portada existente rota o no válida: conservar bloqueo y registrar motivo antes de intentar recuperar
                $post->image_fetch_error = $coverValidation['reason'] ?? 'Portada existente no disponible o inválida.';
                $post->save();
            }

            $isRestrictedForPublicCover = (bool) $meta->is_embargo_active
                || in_array($meta->security_status, ['held_embargo', 'held_security', 'rejected'], true);

            if (! $hasCover && $isRestrictedForPublicCover) {
                return [
                    'post_id'            => $post->id,
                    'outcome'            => 'embargo_or_restricted',
                    'image_recovered'    => false,
                    'reused_from_cache'  => false,
                    'published'          => false,
                    'next_retry_at'      => null,
                    'remaining_blockers' => ['Pieza bajo embargo o restricción editorial; recuperación pública bloqueada.'],
                    'message'            => 'Recuperación de portada omitida por embargo o restricción editorial.',
                ];
            }

            if (! $hasCover && $candidateUrl === '') {
                $recoveredFromMaterial = $this->tryRecoverFromDownloadedPressMaterials($post, $meta, $now);
                if ($recoveredFromMaterial['recovered']) {
                    $hasCover = true;
                    $imageRecovered = true;
                    $reusedFromCache = true;
                } else {
                    $dupBeforeDownload = $post->findPublishedDuplicate($meta);
                    $skipDownloadForDuplicate = $dupBeforeDownload !== null
                        && ($meta->image_recovery_attempts > 0 || ($meta->image_recovery_next_retry_at && $meta->image_recovery_next_retry_at->isFuture()));
                    $recoveredFromDiscovery = $skipDownloadForDuplicate
                        ? ['recovered' => false, 'had_sources' => false]
                        : $this->tryDiscoverFromSourceUrls($post, $meta, $now);
                    if ($recoveredFromDiscovery['recovered']) {
                        $hasCover = true;
                        $imageRecovered = true;
                    } elseif (! ($recoveredFromDiscovery['had_sources'] ?? false)) {
                        // Sin materiales ni URLs utilizables: registrar intento y programar espera para no atascar el lote
                        $meta->image_recovery_attempts = (int) $meta->image_recovery_attempts + 1;
                        $meta->image_recovery_last_attempt_at = $now->copy()->timezone(config('app.timezone', 'Europe/Madrid'));
                        if ($meta->image_recovery_attempts >= EditorialImageService::MAX_RECOVERY_ATTEMPTS) {
                            $meta->image_recovery_status = self::STATUS_EXHAUSTED;
                            $meta->image_recovery_next_retry_at = null;
                            $meta->image_recovery_last_error = 'Sin fuentes de portada utilizables (materiales ni URLs).';
                            $meta->save();
                            return [
                                'post_id'            => $post->id,
                                'outcome'            => 'image_permanent_failure',
                                'image_recovered'    => false,
                                'reused_from_cache'  => false,
                                'published'          => false,
                                'next_retry_at'      => null,
                                'remaining_blockers' => ['Sin fuentes de portada utilizables; reintentos agotados.'],
                                'message'            => 'Sin fuentes de portada utilizables; marcado como agotado.',
                            ];
                        }
                        $nextRetry = $now->copy()->addMinutes(30);
                        $meta->image_recovery_status = self::STATUS_PENDING_RETRY;
                        $meta->image_recovery_next_retry_at = $nextRetry->copy()->timezone(config('app.timezone', 'Europe/Madrid'));
                        $meta->image_recovery_last_error = 'Sin fuentes de portada utilizables en este intento.';
                        $meta->save();
                        return [
                            'post_id'            => $post->id,
                            'outcome'            => 'image_retry_scheduled',
                            'image_recovered'    => false,
                            'reused_from_cache'  => false,
                            'published'          => false,
                            'next_retry_at'      => $nextRetry->toIso8601String(),
                            'remaining_blockers' => ['Sin fuentes de portada utilizables; reprogramado para evitar atasco.'],
                            'message'            => 'Sin fuentes utilizables; reprogramado para ' . $nextRetry->format('d/m/Y H:i'),
                        ];
                    }
                }
            }

            if (! $hasCover && $candidateUrl !== '') {
                // En automático, respetar ventana de espera y límite de reintentos
                if (! $isManualAction) {
                    if ($meta->image_recovery_next_retry_at && $now->lt($meta->image_recovery_next_retry_at)) {
                        return [
                            'post_id'            => $post->id,
                            'outcome'            => 'waiting_retry_window',
                            'image_recovered'    => false,
                            'reused_from_cache'  => false,
                            'published'          => false,
                            'next_retry_at'      => $meta->image_recovery_next_retry_at->toIso8601String(),
                            'remaining_blockers' => ['Esperando ventana de reintento programada para imagen.'],
                            'message'            => 'Próximo reintento programado para ' . $meta->image_recovery_next_retry_at->timezone('Europe/Madrid')->format('d/m/Y H:i'),
                        ];
                    }

                    if ($meta->image_recovery_attempts >= EditorialImageService::MAX_RECOVERY_ATTEMPTS) {
                        $meta->image_recovery_status = self::STATUS_EXHAUSTED;
                        $meta->image_recovery_next_retry_at = null;
                        $meta->save();

                        return [
                            'post_id'            => $post->id,
                            'outcome'            => 'retries_exhausted',
                            'image_recovered'    => false,
                            'reused_from_cache'  => false,
                            'published'          => false,
                            'next_retry_at'      => null,
                            'remaining_blockers' => ['Reintentos automáticos de imagen agotados; requiere intervención manual.'],
                            'message'            => 'Se agotaron los reintentos automáticos de descarga de imagen.',
                        ];
                    }
                }

                $attemptNum = (int) $meta->image_recovery_attempts + 1;
                $imgResult = $this->imageService->resolveAndStore(
                    $candidateUrl,
                    (string) ($meta->batch_id ?: 'REC'),
                    (string) ($meta->element_id ?: 'P' . $post->id),
                    $post->slug ?: Str::slug($post->title),
                    $meta->image_credit
                );

                $meta->image_recovery_attempts = $attemptNum;
                $meta->image_recovery_last_attempt_at = $now->copy()->timezone(config('app.timezone', 'Europe/Madrid'));

                if ($imgResult['success'] && ! empty($imgResult['path'])) {
                    $imageRecovered = true;
                    $reusedFromCache = (bool) ($imgResult['reused_from_cache'] ?? false);
                    $structuredImageMeta = $imgResult['structured_meta'] ?? null;

                    if (Schema::hasColumn('posts', 'featured_image_path')) {
                        $post->featured_image_path = $imgResult['path'];
                    }
                    if (Schema::hasColumn('posts', 'featured_image')) {
                        $post->featured_image = $imgResult['path'];
                    }
                    if (! empty($imgResult['credit'])) {
                        $meta->image_credit = Str::limit((string) $imgResult['credit'], 500, '');
                        if (Schema::hasColumn('posts', 'image_source')) {
                            $post->image_source = $meta->image_credit;
                        }
                    }
                    $post->image_fetch_error = null;
                    $post->save();

                    // Eliminar SOLO el bloqueo de imagen pendiente, preservando intactos los demás bloqueos e historial
                    $cleanedIncident = $this->stripImagePendingBlocker((string) ($meta->incident_reason ?? ''));
                    $meta->incident_reason = $cleanedIncident !== '' ? $cleanedIncident : null;
                    $meta->image_recovery_status = self::STATUS_RECOVERED;
                    $meta->image_recovery_last_error = null;
                    $meta->image_recovery_next_retry_at = null;

                    // Guardar structured_meta en dv_policy_snapshot si existe
                    $snapshot = is_array($meta->dv_policy_snapshot) ? $meta->dv_policy_snapshot : [];
                    if ($structuredImageMeta) {
                        $snapshot['image_meta'] = [
                            'path' => $imgResult['path'],
                            'meta' => $structuredImageMeta,
                        ];
                        $meta->dv_policy_snapshot = $snapshot;
                    }

                    $stamp = '[IMAGEN_RECUPERADA ' . $now->format('d/m/Y H:i') . ($reusedFromCache ? ' desde caché verificada' : '') . ']';
                    $meta->editorial_notes = trim(($meta->editorial_notes ? $meta->editorial_notes . "\n" : '') . $stamp);
                    $meta->save();

                    $hasCover = true;
                } else {
                    $errorText = Str::limit((string) ($imgResult['error'] ?? 'Error técnico al recuperar imagen'), 480, '');
                    $isRetryable = (bool) ($imgResult['retryable'] ?? false);
                    $meta->image_recovery_last_error = $errorText;

                    if ($isRetryable && $attemptNum < EditorialImageService::MAX_RECOVERY_ATTEMPTS) {
                        $waitSeconds = EditorialImageService::computeBackoffSeconds(
                            $attemptNum,
                            $imgResult['retry_after_seconds'] ?? null
                        );
                        $nextRetry = $now->copy()->addSeconds($waitSeconds);
                        $meta->image_recovery_status = self::STATUS_PENDING_RETRY;
                        $meta->image_recovery_next_retry_at = $nextRetry->copy()->timezone(config('app.timezone', 'Europe/Madrid'));
                        $meta->save();

                        return [
                            'post_id'            => $post->id,
                            'outcome'            => 'image_retry_scheduled',
                            'image_recovered'    => false,
                            'reused_from_cache'  => false,
                            'published'          => false,
                            'next_retry_at'      => $nextRetry->toIso8601String(),
                            'remaining_blockers' => array_values(array_filter([$errorText, $this->stripImagePendingBlocker((string) ($meta->incident_reason ?? ''))])),
                            'message'            => "Fallo temporal de imagen ({$errorText}). Reintento #{$attemptNum} fallido; próximo intento programado para " . $nextRetry->timezone('Europe/Madrid')->format('d/m/Y H:i') . '.',
                        ];
                    }

                    $meta->image_recovery_status = $isRetryable ? self::STATUS_EXHAUSTED : self::STATUS_PERMANENT_FAILURE;
                    $meta->image_recovery_next_retry_at = null;
                    $meta->save();

                    return [
                        'post_id'            => $post->id,
                        'outcome'            => $isRetryable ? 'retries_exhausted' : 'image_permanent_failure',
                        'image_recovered'    => false,
                        'reused_from_cache'  => false,
                        'published'          => false,
                        'next_retry_at'      => null,
                        'remaining_blockers' => array_values(array_filter([$errorText, $this->stripImagePendingBlocker((string) ($meta->incident_reason ?? ''))])),
                        'message'            => $isRetryable
                            ? "Reintentos de imagen agotados ({$errorText}). Requiere revisión o carga manual."
                            : "Error permanente de imagen ({$errorText}). No se programan más reintentos.",
                    ];
                }
            }

            // 4. Paso B: Comprobar qué bloqueos siguen vigentes y si procede publicación automática formal
            $remainingBlockers = [];

            if (! $hasCover) {
                $remainingBlockers[] = $candidateUrl === ''
                    ? 'Imagen pendiente sin URL candidata acreditada para reintento automático.'
                    : 'Portada pendiente de recuperación.';
            }

            if ($meta->forced_as_draft) {
                $remainingBlockers[] = 'Importado expresamente con --as-draft (requiere aprobación manual para publicar).';
            }

            if ($meta->manually_modified_at !== null) {
                $remainingBlockers[] = 'Tiene ediciones manuales previas (requiere confirmación manual para publicar).';
            }

            if ($meta->is_embargo_active && ($meta->embargo_until === null || $meta->embargo_until->isFuture())) {
                $remainingBlockers[] = 'Bajo embargo activo.';
            }

            if ($post->incidents->isNotEmpty()) {
                $remainingBlockers[] = 'Incidencia editorial pendiente de resolución.';
            }

            if (in_array($meta->security_status, ['held_security', 'rejected'], true)) {
                $remainingBlockers[] = "Retención de seguridad activa ({$meta->security_status}).";
            }

            // Si es acción manual, NUNCA publicar automáticamente (regla explícita)
            $canAttemptPolicyAutoPublish = ! $isManualAction
                && $attemptAutoPublish
                && empty($remainingBlockers)
                && is_array($meta->dv_policy_snapshot)
                && ! empty($meta->dv_policy_snapshot['elem']);

            if ($canAttemptPolicyAutoPublish) {
                $snapshot = $meta->dv_policy_snapshot;
                $elem = (array) ($snapshot['elem'] ?? []);
                $context = (array) ($snapshot['context'] ?? []);
                $context['reference_now'] = $now->toIso8601String();
                $context['timezone'] = (string) ($context['timezone'] ?? 'Europe/Madrid');
                if ($meta->editorial_date) {
                    $context['fecha_editorial'] = $meta->editorial_date->format('Y-m-d');
                    $elem['fecha_editorial'] = $meta->editorial_date->format('Y-m-d');
                }
                if (! empty($snapshot['image_meta'])) {
                    $context['image_meta'] = $snapshot['image_meta'];
                }

                $eval = $this->autoPublishPolicy->evaluate(
                    $elem,
                    $post,
                    $post->featured_image,
                    $meta->image_credit,
                    $meta->image_alt ?: $post->image_alt,
                    $context
                );

                if ($eval['can_auto_publish']) {
                    DB::transaction(function () use ($post, $meta, $eval, $now) {
                        $before = $post->getOriginal();
                        $post->status = 'published';
                        $post->is_published = true;
                        $post->published_at = $now->copy()->timezone(config('app.timezone', 'Europe/Madrid'));
                        $post->save();

                        $meta->approved_urls = $eval['approved_urls'];
                        $meta->approved_at = $now->copy()->timezone(config('app.timezone', 'Europe/Madrid'));
                        $meta->approved_by = null;
                        $meta->security_status = 'passed';
                        $meta->incident_reason = null;
                        $meta->editorial_notes = trim(($meta->editorial_notes ? $meta->editorial_notes . "\n" : '') . '[AUTO_PUBLICADO_TRAS_RECUPERACION ' . $now->format('d/m/Y H:i') . '] Cumple política vigente.');
                        $meta->save();

                        $this->auditTrail->recordModel(
                            event: 'editorial_auto_policy_published',
                            model: $post,
                            before: $before,
                            after: $post->getAttributes(),
                            context: [
                                'action'    => 'recovery_auto_policy_publish',
                                'batch_id'  => $meta->batch_id,
                                'elem_id'   => $meta->element_id,
                                'sources'   => $eval['approved_urls'],
                            ]
                        );
                    });

                    return [
                        'post_id'            => $post->id,
                        'outcome'            => 'published_by_policy',
                        'image_recovered'    => $imageRecovered,
                        'reused_from_cache'  => $reusedFromCache,
                        'published'          => true,
                        'next_retry_at'      => null,
                        'remaining_blockers' => [],
                        'message'            => 'Imagen recuperada y pieza publicada automáticamente por cumplir la política editorial vigente.',
                    ];
                }

                // La política sigue bloqueando por motivo editorial o fecha fuera de vigencia
                if (! empty($eval['reason'])) {
                    $remainingBlockers[] = $eval['reason'];
                    $meta->incident_reason = Str::limit($eval['reason'], 500, '');
                    $meta->security_status = 'needs_review';
                    $meta->save();
                }
            } elseif (
                ! $isManualAction
                && $attemptAutoPublish
                && empty($remainingBlockers)
                && $post->author_email !== Post::DARTH_VADER_EMAIL
                && trim((string) ($meta->sender_email ?? '')) !== ''
            ) {
                $settings = \App\Models\ThemeSetting::current();
                $postsLimit = max(1, (int) ($settings->email_daily_posts_limit ?? ExternalNewsIntakeService::DEFAULT_EFFECTIVE_DAILY_POSTS_LIMIT));
                $dayStart = $now->copy()->timezone('Europe/Madrid')->startOfDay()->setTimezone(config('app.timezone', 'Europe/Madrid'));
                $dayEnd = $now->copy()->timezone('Europe/Madrid')->endOfDay()->setTimezone(config('app.timezone', 'Europe/Madrid'));
                $postsPublishedToday = Post::query()
                    ->fromApprovedPromotionalEmail()
                    ->where('is_published', true)
                    ->where('status', 'published')
                    ->whereBetween('published_at', [$dayStart, $dayEnd])
                    ->count();

                $nonImageIncident = $this->stripImagePendingBlocker((string) ($meta->incident_reason ?? ''));
                if ($nonImageIncident !== '') {
                    $remainingBlockers[] = $nonImageIncident;
                }

                $linkedIngestion = ExternalNewsIngestion::query()->where('post_id', $post->id)->first();
                if ($linkedIngestion) {
                    if (in_array($linkedIngestion->result_status, ['held_security', 'held_embargo'], true)) {
                        $remainingBlockers[] = 'Ingesta retenida (' . $linkedIngestion->result_status . ').';
                    } elseif ($linkedIngestion->result_status === 'held_review') {
                        $ingBlock = $this->stripImagePendingBlocker((string) ($linkedIngestion->block_reason ?? ''));
                        if ($ingBlock !== '') {
                            $remainingBlockers[] = $ingBlock;
                        }
                    }
                }

                $readiness = $post->computeEditorialReadiness($meta);
                $post->editorial_readiness = $readiness;
                $post->save();

                if ($remainingBlockers !== []) {
                    // Conserva retención por incidencias ajenas a portada o ingesta held_review
                } elseif ($postsPublishedToday >= $postsLimit) {
                    $remainingBlockers[] = "Límite diario de publicaciones alcanzado ({$postsPublishedToday}/{$postsLimit}).";
                } elseif (empty($readiness['ready_to_publish'])) {
                    $remainingBlockers = array_values(array_unique(array_merge(
                        $remainingBlockers,
                        (array) ($readiness['blocking_reasons'] ?? ['La pieza no cumple todos los requisitos editoriales.'])
                    )));
                } else {
                    $ingestion = ExternalNewsIngestion::query()->where('post_id', $post->id)->first();
                    $allowFirstTimeBand = ($ingestion?->sender_type === 'first_time_band');
                    $promoDecision = $this->promoPolicy->evaluate($post, [
                        'sender_email'          => (string) $meta->sender_email,
                        'allow_first_time_band' => $allowFirstTimeBand,
                        'band_source_name'      => $meta->artist_name ? "Banda verificada por mensaje: {$meta->artist_name}" : 'Banda verificada por mensaje',
                        'is_spoofing'           => false,
                        'is_embargo_active'     => (bool) $meta->is_embargo_active,
                        'embargo_until'         => $meta->embargo_until,
                        'settings'              => $settings,
                    ]);

                    if (! empty($promoDecision['can_auto_publish'])) {
                        DB::transaction(function () use ($post, $meta, $promoDecision, $now, $readiness) {
                            $before = $post->getOriginal();
                            $pubAt = $now->copy()->timezone(config('app.timezone', 'Europe/Madrid'));
                            $post->status = 'published';
                            $post->is_published = true;
                            $post->published_at = $pubAt;
                            $post->editorial_readiness = $readiness;
                            $post->save();

                            $meta->approved_at = $pubAt;
                            $meta->approved_by = null;
                            $meta->security_status = 'passed';
                            $meta->incident_reason = null;
                            $meta->editorial_notes = trim(($meta->editorial_notes ? $meta->editorial_notes . "\n" : '') . '[AUTO_PUBLICADO_PRENSA_TRAS_RECUPERACION ' . $now->format('d/m/Y H:i') . '] Cumple política promocional vigente.');
                            $meta->save();

                            ExternalNewsIngestion::query()
                                ->where('post_id', $post->id)
                                ->where('result_status', 'held_review')
                                ->update(['result_status' => 'published', 'block_reason' => null]);

                            $this->auditTrail->recordModel(
                                event: 'editorial_auto_policy_published',
                                model: $post,
                                before: $before,
                                after: $post->getAttributes(),
                                context: [
                                    'action' => 'recovery_press_auto_policy_publish',
                                    'source' => $promoDecision['source_name'] ?? $meta->sender_email,
                                ]
                            );
                        });

                        return [
                            'post_id'            => $post->id,
                            'outcome'            => 'published_by_policy',
                            'image_recovered'    => $imageRecovered,
                            'reused_from_cache'  => $reusedFromCache,
                            'published'          => true,
                            'next_retry_at'      => null,
                            'remaining_blockers' => [],
                            'message'            => 'Imagen recuperada y noticia de prensa publicada automáticamente por cumplir la política vigente.',
                        ];
                    }

                    if (! empty($promoDecision['block_reason'])) {
                        $remainingBlockers[] = (string) $promoDecision['block_reason'];
                    }
                }
            } elseif (! empty($meta->incident_reason)) {
                $remainingBlockers[] = (string) $meta->incident_reason;
            }

            $remainingBlockers = array_values(array_unique(array_filter($remainingBlockers)));

            $msg = $imageRecovered
                ? (empty($remainingBlockers)
                    ? 'Imagen recuperada correctamente. La pieza permanece en borrador lista para decisión editorial.'
                    : 'Imagen recuperada, pero la pieza sigue en borrador por: ' . implode(' | ', $remainingBlockers))
                : (empty($remainingBlockers)
                    ? 'Sin fallos técnicos pendientes de recuperación.'
                    : 'Pendiente de decisión editorial: ' . implode(' | ', $remainingBlockers));

            $readinessNow = $post->computeEditorialReadiness($meta);
            $post->editorial_readiness = $readinessNow;
            $post->save();
            $remainingBlockers = array_values(array_unique(array_merge(
                $remainingBlockers,
                (array) ($readinessNow['blocking_reasons'] ?? [])
            )));

            return [
                'post_id'            => $post->id,
                'outcome'            => $imageRecovered ? 'image_recovered_still_draft' : 'remains_draft',
                'image_recovered'    => $imageRecovered,
                'reused_from_cache'  => $reusedFromCache,
                'published'          => false,
                'next_retry_at'      => null,
                'remaining_blockers' => $remainingBlockers,
                'message'            => $msg,
            ];
        } finally {
            optional($lock)->release();
        }
    }

    /**
     * Ejecuta una ronda acotada de recuperación técnica sobre piezas con reintentos programados vencidos.
     *
     * @return array{processed: int, recovered: int, published: int, rescheduled: int, failed: int, details: array<int, array<string, mixed>>}
     */
    public function runScheduledBatch(int $limit = 8, ?Carbon $referenceNow = null): array
    {
        $now = $referenceNow ? $referenceNow->copy() : Carbon::now('Europe/Madrid');
        $limit = max(1, min(25, $limit));
        $settings = \App\Models\ThemeSetting::current();

        $cutoff = $settings->external_news_intake_started_at?->copy()->setTimezone(config('app.timezone', 'UTC'));

        $candidates = Post::query()
            ->with('sanitizedMeta')
            ->where('status', 'draft')
            ->where(fn ($q) => $q->whereNull('is_published')->orWhere('is_published', false))
            ->whereHas('sanitizedMeta', function ($q) use ($now, $cutoff) {
                $q->where(function ($st) {
                    $st->where('image_recovery_status', self::STATUS_PENDING_RETRY)
                       ->orWhereNull('image_recovery_status');
                })
                  ->where(function ($sec) {
                      $sec->whereNull('security_status')
                          ->orWhere('security_status', '!=', 'rejected');
                  })
                  ->where('image_recovery_attempts', '<', EditorialImageService::MAX_RECOVERY_ATTEMPTS)
                  ->whereNull('manually_modified_at')
                  ->where(function ($t) use ($now) {
                      $t->whereNull('image_recovery_next_retry_at')
                        ->orWhere('image_recovery_next_retry_at', '<=', $now->copy()->timezone(config('app.timezone', 'Europe/Madrid')));
                  })
                  ->when($cutoff !== null, function ($qCutoff) use ($cutoff) {
                      $qCutoff->where(function ($inner) use ($cutoff) {
                          $inner->where('received_at', '>=', $cutoff)
                                ->orWhere(function ($noRec) use ($cutoff) {
                                    $noRec->whereNull('received_at')->where('created_at', '>=', $cutoff);
                                });
                      });
                  });
            })
            ->where(function ($q) {
                $imgCol = Schema::hasColumn('posts', 'featured_image_path') ? 'featured_image_path' : 'featured_image';
                $q->whereNull($imgCol)
                  ->orWhere($imgCol, '')
                  ->orWhereNotNull('image_fetch_error')
                  ->orWhereHas('sanitizedMeta', fn ($m) => $m->where('image_recovery_status', self::STATUS_PENDING_RETRY));
            })
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        $summary = [
            'processed'   => 0,
            'recovered'   => 0,
            'published'   => 0,
            'rescheduled' => 0,
            'failed'      => 0,
            'details'     => [],
        ];

        foreach ($candidates as $post) {
            $res = $this->reevaluatePost($post, isManualAction: false, attemptAutoPublish: true, referenceNow: $now);
            $summary['processed']++;
            if ($res['image_recovered']) {
                $summary['recovered']++;
            }
            if ($res['published']) {
                $summary['published']++;
            }
            if ($res['outcome'] === 'image_retry_scheduled') {
                $summary['rescheduled']++;
            }
            if (in_array($res['outcome'], ['image_permanent_failure', 'retries_exhausted'], true)) {
                $summary['failed']++;
            }
            $summary['details'][] = $res;
        }

        return $summary;
    }

    /**
     * Retira exclusivamente el prefijo/segmento [IMAGEN_PENDIENTE] manteniendo intactos
     * los demás motivos editoriales que sigan vigentes.
     */
    public function stripImagePendingBlocker(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '') {
            return '';
        }

        $parts = array_map('trim', explode('|', $reason));
        $kept = [];

        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            $lowerPart = mb_strtolower($part);
            if (
                str_starts_with($part, '[IMAGEN_PENDIENTE]')
                || str_contains($lowerPart, 'http 429 al descargar imagen')
                || str_contains($lowerPart, 'sin portada')
                || str_contains($lowerPart, 'pendiente de portada')
                || str_contains($lowerPart, 'falta portada')
                || str_contains($lowerPart, 'sin imagen utilizable')
                || str_contains($lowerPart, 'no dispone de una imagen de portada utilizable')
            ) {
                continue;
            }
            $kept[] = $part;
        }

        return implode(' | ', $kept);
    }

    /**
     * Intenta recuperar la portada desde materiales de prensa ya descargados y verificados en disco privado.
     *
     * @return array{recovered: bool}
     */
    protected function validateExistingCover(Post $post): array
    {
        $url = trim((string) ($post->featured_image ?? ''));
        if ($url === '') {
            return ['valid' => false, 'reason' => 'Sin portada asignada.'];
        }

        $safety = app(EmailSafetyValidator::class)->validatePublishableCoverImage($url);
        if (! ($safety['is_safe'] ?? false)) {
            return ['valid' => false, 'reason' => (string) ($safety['violation'] ?? 'Portada existente rechazada por seguridad.')];
        }

        if (str_starts_with($url, '/storage/')) {
            $rel = ltrim(substr($url, strlen('/storage/')), '/');
            $disk = \Illuminate\Support\Facades\Storage::disk('public');
            if (! $disk->exists($rel)) {
                return ['valid' => false, 'reason' => 'La portada local no existe en almacenamiento.'];
            }
            $bytes = $disk->get($rel);
            $info = is_string($bytes) ? @getimagesizefromstring($bytes) : false;
            if ($info === false || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) {
                return ['valid' => false, 'reason' => 'El archivo de portada local no es una imagen válida.'];
            }
            return ['valid' => true, 'reason' => null];
        }

        if (str_starts_with(strtolower($url), 'http://') || str_starts_with(strtolower($url), 'https://')) {
            $maxBytes = 262144;
            try {
                $resp = \Illuminate\Support\Facades\Http::connectTimeout(4)
                    ->timeout(8)
                    ->withoutRedirecting()
                    ->withOptions(['stream' => true])
                    ->withHeaders(['Range' => 'bytes=0-' . ($maxBytes - 1)])
                    ->get($url);

                if ($resp->status() >= 300 && $resp->status() < 400) {
                    return ['valid' => false, 'reason' => 'Redirección no permitida al validar la portada remota (HTTP ' . $resp->status() . ').'];
                }
                if (! $resp->successful()) {
                    return ['valid' => false, 'reason' => 'La portada remota no responde correctamente (HTTP ' . $resp->status() . ').'];
                }
                $ct = strtolower(trim(explode(';', (string) $resp->header('Content-Type'))[0]));
                if ($ct === '' || ! str_starts_with($ct, 'image/')) {
                    return ['valid' => false, 'reason' => 'La portada remota no declara un Content-Type de imagen válido.'];
                }

                $contentLengthHeader = $resp->header('Content-Length');
                if ($contentLengthHeader !== null && is_numeric($contentLengthHeader) && (int) $contentLengthHeader > $maxBytes) {
                    return ['valid' => false, 'reason' => 'La portada remota supera el límite máximo de descarga permitido (' . $maxBytes . ' bytes).'];
                }

                $stream = $resp->toPsrResponse()->getBody();
                if ($stream->isSeekable()) {
                    $stream->rewind();
                }

                $body = '';
                $exceeded = false;
                try {
                    while (! $stream->eof()) {
                        $remaining = ($maxBytes + 1) - strlen($body);
                        if ($remaining <= 0) {
                            $exceeded = true;
                            break;
                        }
                        $chunk = $stream->read(min(8192, $remaining));
                        if ($chunk === '') {
                            break;
                        }
                        $body .= $chunk;
                        if (strlen($body) > $maxBytes) {
                            $exceeded = true;
                            break;
                        }
                    }
                } finally {
                    $stream->close();
                }

                if ($exceeded) {
                    return ['valid' => false, 'reason' => 'Transferencia interrumpida: la respuesta remota superó el límite de ' . $maxBytes . ' bytes.'];
                }
                if ($body === '') {
                    return ['valid' => false, 'reason' => 'La portada remota devolvió una respuesta vacía.'];
                }

                $info = @getimagesizefromstring($body);
                if ($info === false || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) {
                    return ['valid' => false, 'reason' => 'El contenido remoto no corresponde a una imagen real (posible HTML o archivo corrupto).'];
                }
                return ['valid' => true, 'reason' => null];
            } catch (\Throwable $e) {
                return ['valid' => false, 'reason' => 'No se pudo verificar la portada remota: ' . Str::limit($e->getMessage(), 120, '')];
            }
        }

        return ['valid' => false, 'reason' => 'Ruta de portada no verificable.'];
    }

    /**
     * Intenta recuperar la portada desde materiales de prensa ya descargados y verificados en disco privado.
     *
     * @return array{recovered: bool}
     */
    /**
     * Intenta recuperar la portada desde materiales de prensa ya descargados y verificados en disco privado.
     * Valida contenido binario real, dimensiones, tamaño, restricciones/embargos y escritura pública antes de asignar.
     *
     * @return array{recovered: bool}
     */
    protected function tryRecoverFromDownloadedPressMaterials(Post $post, EmailPostSanitizedMeta $meta, Carbon $now): array
    {
        // Respetar embargos activos y piezas restringidas
        if ($meta->is_embargo_active || in_array($meta->security_status, ['held_embargo', 'held_security', 'rejected'], true)) {
            return ['recovered' => false];
        }

        $ingestionIds = ExternalNewsIngestion::query()->where('post_id', $post->id)->pluck('id');
        $links = PressMaterialLink::query()
            ->where('status', PressMaterialLink::STATUS_DOWNLOADED_VERIFIED)
            ->where('requires_manual_selection', false)
            ->where(function ($q) use ($post, $ingestionIds): void {
                $q->where(function ($q1) use ($post): void {
                    $q1->where('linkable_type', Post::class)->where('linkable_id', $post->id);
                });
                if ($ingestionIds->isNotEmpty()) {
                    $q->orWhere(function ($q2) use ($ingestionIds): void {
                        $q2->where('linkable_type', ExternalNewsIngestion::class)->whereIn('linkable_id', $ingestionIds);
                    });
                }
            })
            ->orderBy('id')
            ->get();

        foreach ($links as $link) {
            $diskName = (string) ($link->storage_disk ?: 'r2_private');
            $storagePath = trim((string) ($link->storage_path ?? ''));
            if ($storagePath === '') {
                continue;
            }
            try {
                $disk = \Illuminate\Support\Facades\Storage::disk($diskName);
                if (! $disk->exists($storagePath)) {
                    continue;
                }
                $bytes = $disk->get($storagePath);
                $len = is_string($bytes) ? strlen($bytes) : 0;
                if ($len === 0 || $len > 6 * 1024 * 1024) {
                    continue;
                }

                // Validar contenido binario real y dimensiones mínimas (no confiar solo en extensión)
                $info = @getimagesizefromstring($bytes);
                if ($info === false || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
                    continue;
                }
                if (($info[0] ?? 0) < 200 || ($info[1] ?? 0) < 200) {
                    continue;
                }

                $extFinal = match ($info[2]) {
                    IMAGETYPE_PNG  => 'png',
                    IMAGETYPE_WEBP => 'webp',
                    default        => 'jpg',
                };
                $publicRel = 'catalog/posts/recovered-' . $post->id . '-' . substr(sha1($bytes), 0, 12) . '.' . $extFinal;
                $targetDisk = config('filesystems.disks.r2.bucket') ? 'r2' : 'public';
                $target = \Illuminate\Support\Facades\Storage::disk($targetDisk);

                // Verificar que la escritura pública terminó correctamente antes de asignar la portada
                $written = $target->put($publicRel, $bytes, ['visibility' => 'public']);
                if (! $written || ! $target->exists($publicRel) || $target->size($publicRel) !== $len) {
                    continue;
                }

                $publicUrl = $targetDisk === 'r2'
                    ? rtrim((string) config('filesystems.disks.r2.url', ''), '/') . '/' . ltrim($publicRel, '/')
                    : '/storage/' . ltrim($publicRel, '/');

                $post->featured_image = $publicUrl;
                $post->image_source = 'press_material';
                $post->image_fetch_error = null;
                $post->save();

                $cleanedIncident = $this->stripImagePendingBlocker((string) ($meta->incident_reason ?? ''));
                $meta->incident_reason = $cleanedIncident !== '' ? $cleanedIncident : null;
                $meta->image_recovery_status = self::STATUS_RECOVERED;
                $meta->image_recovery_last_error = null;
                $meta->image_recovery_next_retry_at = null;
                $stamp = '[IMAGEN_RECUPERADA_MATERIAL ' . $now->format('d/m/Y H:i') . ']';
                $meta->editorial_notes = trim(($meta->editorial_notes ? $meta->editorial_notes . "\n" : '') . $stamp);
                $meta->save();

                return ['recovered' => true];
            } catch (\Throwable $e) {
                Log::warning('EditorialRecoveryService: Error al promocionar material descargado como portada.', [
                    'post_id' => $post->id,
                    'link_id' => $link->id,
                    'error'   => $e->getMessage(),
                ]);
            }
        }

        return ['recovered' => false];
    }

    protected function tryDiscoverFromSourceUrls(Post $post, EmailPostSanitizedMeta $meta, Carbon $now): array
    {
        $urls = array_values(array_unique(array_filter(array_merge(
            [$post->source_url],
            is_array($meta->approved_urls) ? $meta->approved_urls : []
        ), static fn ($u): bool => is_string($u) && trim($u) !== '')));

        if ($urls === []) {
            return ['recovered' => false, 'had_sources' => false];
        }

        $resolver = app(PostImageResolver::class);
        $lastError = null;
        foreach ($urls as $url) {
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            if (in_array($host, ['www.w3.org', 'w3.org', 'schema.org', 'purl.org'], true)) {
                continue;
            }
            $details = $resolver->resolveFromOgImageWithDetails($url);
            if (! empty($details['url'])) {
                $post->featured_image = $details['url'];
                $post->image_source = 'source_url';
                $post->image_fetch_error = null;
                $post->save();

                $cleanedIncident = $this->stripImagePendingBlocker((string) ($meta->incident_reason ?? ''));
                $meta->incident_reason = $cleanedIncident !== '' ? $cleanedIncident : null;
                $meta->image_recovery_status = self::STATUS_RECOVERED;
                $meta->image_recovery_last_error = null;
                $meta->image_recovery_next_retry_at = null;
                $meta->image_recovery_attempts = (int) $meta->image_recovery_attempts + 1;
                $meta->image_recovery_last_attempt_at = $now->copy()->timezone(config('app.timezone', 'Europe/Madrid'));
                $meta->save();

                return ['recovered' => true, 'had_sources' => true];
            }
            $lastError = $details['error_reason'] ?? $lastError;
        }

        if ($lastError !== null) {
            $meta->image_recovery_attempts = (int) $meta->image_recovery_attempts + 1;
            $meta->image_recovery_last_attempt_at = $now->copy()->timezone(config('app.timezone', 'Europe/Madrid'));
            $meta->image_recovery_last_error = Str::limit($lastError, 480, '');
            $meta->image_recovery_status = self::STATUS_PENDING_RETRY;
            $meta->image_recovery_next_retry_at = $now->copy()->addMinutes(15);
            $meta->save();
            return ['recovered' => false, 'had_sources' => true];
        }

        return ['recovered' => false, 'had_sources' => false];
    }
}
