<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AiCallAudit;
use App\Models\AuthorizedImageOrigin;
use App\Models\EditorialIncident;
use App\Models\EmailPostSanitizedMeta;
use App\Models\EmailSenderSource;
use App\Models\Post;
use App\Services\AuditTrailService;
use App\Services\EditorialRecoveryService;
use App\Services\EditorialTelegramDigestService;
use App\Services\EmailMediaInventoryExtractor;
use App\Services\EmailSafetyValidator;
use App\Services\EmailSenderSourceResolver;
use App\Support\EditorialClassification;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\View\View;

class AdminEditorialController extends Controller
{
    /**
     * Contexto editorial manual compartido para validación de portadas y publicaciones
     * desde la Bandeja Editorial (no se extiende a procesos automáticos).
     */
    private const MANUAL_COVER_OPTIONS = [
        'context' => AuthorizedImageOrigin::SCOPE_MANUAL_EDITORIAL,
    ];

    private const MANUAL_POST_CONTEXT = [
        'image_context' => AuthorizedImageOrigin::SCOPE_MANUAL_EDITORIAL,
    ];

    public function __construct(
        protected EmailSafetyValidator $safetyValidator,
        protected EmailMediaInventoryExtractor $mediaExtractor,
        protected EmailSenderSourceResolver $sourceResolver,
        protected AuditTrailService $auditTrail
    ) {}

    /**
     * Consulta base para artículos del circuito editorial de correo.
     */
    protected function baseInboxQuery(): Builder
    {
        return Post::query()->where(function (Builder $q) {
            $q->where(function (Builder $sub) {
                $sub->whereNotNull('posts.source_subject')
                    ->where('posts.source_subject', '!=', '');
            })->orWhereHas('sanitizedMeta');
        });
    }

    /**
     * Aplica la partición mutuamente excluyente de las 3 pestañas:
     * - review: borradores, programadas y piezas pendientes de decisión (no publicadas ni rechazadas)
     * - published: piezas efectivamente publicadas (no rechazadas)
     * - rejected: piezas descartadas (conservando historial y motivo)
     */
    protected function applyTabScope(Builder $query, string $tab): Builder
    {
        return match ($tab) {
            'published' => $query
                ->where(fn (Builder $q) => $q->whereNull('posts.status')->orWhere('posts.status', '!=', 'rejected'))
                ->where(function (Builder $q) {
                    $q->where('posts.status', 'published')
                      ->orWhere('posts.is_published', true);
                }),

            'rejected' => $query->where('posts.status', 'rejected'),

            default => $query
                ->where(fn (Builder $q) => $q->whereNull('posts.status')->orWhere('posts.status', '!=', 'rejected'))
                ->where(fn (Builder $q) => $q->whereNull('posts.status')->orWhere('posts.status', '!=', 'published'))
                ->where(fn (Builder $q) => $q->whereNull('posts.is_published')->orWhere('posts.is_published', false)),
        };
    }

    /**
     * Bandeja Principal Editorial: Lista exclusivamente posts del circuito de correo,
     * separados en tres pestañas excluyentes (Por revisar / Publicadas / Rechazadas).
     */
    public function index(Request $request): View
    {
        $this->ensureAuthorized();

        $rawTab = $request->string('tab')->trim()->lower()->value();
        $status = $request->string('status')->trim()->value();

        if (in_array($rawTab, ['review', 'published', 'rejected'], true)) {
            $currentTab = $rawTab;
        } elseif ($status === 'published') {
            $currentTab = 'published';
        } elseif ($status === 'rejected') {
            $currentTab = 'rejected';
        } else {
            $currentTab = 'review';
        }

        $type = $request->string('type')->trim()->lower()->value();
        if (! in_array($type, ['all', EditorialClassification::TYPE_NOTICIA, EditorialClassification::TYPE_EFEMERIDE, EditorialClassification::TYPE_UNCLASSIFIED], true)) {
            $type = 'all';
        }

        $query = $this->baseInboxQuery()
            ->with(['sanitizedMeta', 'incidents' => function ($q) {
                $q->where('resolution_status', 'pending_review');
            }, 'taxonomies']);

        // 0. Partición estricta por pestaña activa (sin mezclar ni duplicar entre pestañas)
        $this->applyTabScope($query, $currentTab);

        // 1. Filtro por Tipo Editorial (Todas / Noticias / Efemérides / Sin clasificar)
        if ($type !== 'all') {
            EditorialClassification::applyTypeFilter($query, $type);
        }

        // 2. Sub-filtro de estado dentro de la pestaña activa
        if ($status !== '' && $status !== 'all') {
            if ($status === 'held') {
                $query->whereHas('sanitizedMeta', function ($q) {
                    $q->whereIn('security_status', ['held_security', 'held_embargo', 'needs_review']);
                });
            } elseif ($status === 'with_incidents') {
                $query->whereHas('incidents', function ($q) {
                    $q->where('resolution_status', 'pending_review');
                });
            } elseif ($currentTab === 'review' && in_array($status, ['draft', 'scheduled'], true)) {
                $query->where('posts.status', $status);
            }
        }

        // 3. Filtro por Búsqueda (Título, Asunto, Remitente)
        $search = $request->string('search')->trim()->value();
        if ($search !== '') {
            $query->where(function (Builder $q) use ($search) {
                $q->where('posts.title', 'like', "%{$search}%")
                  ->orWhere('posts.source_subject', 'like', "%{$search}%")
                  ->orWhere('posts.author_email', 'like', "%{$search}%");
            });
        }

        // 4. Filtro por Seguridad / Embargo
        $security = $request->string('security')->trim()->value();
        if ($security !== '' && $security !== 'all') {
            if ($security === 'active_embargo') {
                $query->whereHas('sanitizedMeta', function ($q) {
                    $q->where('is_embargo_active', true)
                      ->where('embargo_until', '>', now());
                });
            } else {
                $query->whereHas('sanitizedMeta', function ($q) use ($security) {
                    $q->where('security_status', $security);
                });
            }
        }

        // 5. Ordenación
        $sort = $request->string('sort', 'newest')->value();
        switch ($sort) {
            case 'oldest':
                $query->orderBy('posts.created_at', 'asc');
                break;
            case 'embargo':
                $query->leftJoin('email_post_sanitized_meta as epsm', 'posts.id', '=', 'epsm.post_id')
                      ->orderByRaw('CASE WHEN epsm.embargo_until IS NOT NULL THEN 0 ELSE 1 END, epsm.embargo_until ASC')
                      ->select('posts.*');
                break;
            case 'urgent':
                $query->leftJoin('editorial_incidents as ei', function ($join) {
                    $join->on('posts.id', '=', 'ei.post_id')
                         ->where('ei.resolution_status', '=', 'pending_review');
                })->orderByRaw("CASE 
                    WHEN ei.priority = 'urgent' THEN 1 
                    WHEN ei.priority = 'high' THEN 2 
                    WHEN ei.priority = 'medium' THEN 3 
                    ELSE 4 END ASC")
                  ->select('posts.*')->distinct();
                break;
            case 'newest':
            default:
                if ($currentTab === 'published') {
                    $query->orderByDesc('posts.published_at')->orderByDesc('posts.created_at');
                } else {
                    $query->orderByDesc('posts.created_at');
                }
                break;
        }

        $perPage = in_array((int) $request->input('per_page'), [15, 30, 50], true) ? (int) $request->input('per_page') : 15;
        $posts = $query->paginate($perPage)->withQueryString();

        // Contadores reales por pestaña (mutuamente excluyentes) y sub-accesos de revisión
        $reviewCount = $this->applyTabScope($this->baseInboxQuery(), 'review')->count();
        $publishedCount = $this->applyTabScope($this->baseInboxQuery(), 'published')->count();
        $rejectedCount = $this->applyTabScope($this->baseInboxQuery(), 'rejected')->count();

        $counts = [
            'total'          => $reviewCount + $publishedCount + $rejectedCount,
            'review'         => $reviewCount,
            'published'      => $publishedCount,
            'rejected'       => $rejectedCount,
            'drafts'         => $this->applyTabScope($this->baseInboxQuery(), 'review')->where('posts.status', 'draft')->count(),
            'scheduled'      => $this->applyTabScope($this->baseInboxQuery(), 'review')->where('posts.status', 'scheduled')->count(),
            'with_incidents' => $this->applyTabScope($this->baseInboxQuery(), 'review')
                ->whereHas('incidents', fn ($q) => $q->where('resolution_status', 'pending_review'))
                ->count(),
            'embargo_active' => $this->applyTabScope($this->baseInboxQuery(), 'review')
                ->whereHas('sanitizedMeta', fn ($q) => $q->where('is_embargo_active', true)->where('embargo_until', '>', now()))
                ->count(),
        ];

        // Contadores por tipo editorial dentro de la pestaña activa
        $typeCounts = [
            'all'          => $counts[$currentTab] ?? 0,
            'noticia'      => EditorialClassification::applyTypeFilter($this->applyTabScope($this->baseInboxQuery(), $currentTab), EditorialClassification::TYPE_NOTICIA)->count(),
            'efemeride'    => EditorialClassification::applyTypeFilter($this->applyTabScope($this->baseInboxQuery(), $currentTab), EditorialClassification::TYPE_EFEMERIDE)->count(),
            'unclassified' => EditorialClassification::applyTypeFilter($this->applyTabScope($this->baseInboxQuery(), $currentTab), EditorialClassification::TYPE_UNCLASSIFIED)->count(),
        ];

        return view('admin.editorial.index', [
            'posts'                          => $posts,
            'counts'                         => $counts,
            'typeCounts'                     => $typeCounts,
            'currentTab'                     => $currentTab,
            'currentType'                    => $type,
            'currentStatus'                  => $status ?: 'all',
            'currentSearch'                  => $search,
            'currentSecurity'                => $security ?: 'all',
            'currentSort'                    => $sort,
            'perPage'                        => $perPage,
            'editorialTelegramAlertsEnabled' => app(EditorialTelegramDigestService::class)->isEnabled(),
        ]);
    }

    /**
     * Vista Rápida Segura (Drawer / Modal AJAX).
     * El servidor sanitiza estrictamente los datos, impidiendo el envío de contraseñas, tokens o URLs privadas.
     */
    public function quickView(Post $post): JsonResponse
    {
        $this->ensureAuthorized();
        $this->ensureFromEmailPipeline($post);

        $post->loadMissing(['sanitizedMeta', 'pressMaterialLinks' => function ($q) {
            $q->orderBy('id');
        }, 'incidents' => function ($q) {
            $q->orderByDesc('created_at');
        }, 'taxonomies']);

        $meta = $post->sanitizedMeta;

        // 1. Inventario multimedia efectivo (sin inventar datos)
        $rawContent = is_array($post->content) ? json_encode($post->content) : (string) $post->content;
        $mediaInventory = $this->mediaExtractor->getEffectiveInventory(
            $meta?->media_inventory,
            $rawContent
        );

        // 2. Información de verificación de la fuente / remitente
        $sourceInfo = $this->sourceResolver->resolve((string) ($post->author_email ?? $meta?->sender_email));

        // 3. Auditoría de IA (telemetría si existe)
        $aiAudit = null;
        if ($meta?->source_message_id) {
            $auditRecord = AiCallAudit::where('status', 'success')
                ->where('created_at', '>=', $post->created_at->subMinutes(30))
                ->where('created_at', '<=', $post->created_at->addMinutes(30))
                ->orderByDesc('id')
                ->first();

            if ($auditRecord) {
                $aiAudit = [
                    'provider'         => $auditRecord->provider,
                    'model'            => $auditRecord->model,
                    'prompt_tokens'    => $auditRecord->prompt_tokens,
                    'completion_tokens'=> $auditRecord->completion_tokens,
                    'total_tokens'     => $auditRecord->total_tokens,
                    'duration_ms'      => $auditRecord->duration_ms,
                    'cost_eur'         => $auditRecord->cost_eur,
                ];
            }
        }

        // 4. SANITIZACIÓN ESTRICTA EN EL SERVIDOR: Enmascarar contraseñas y tokens privados
        $cleanEditorialNotes = $meta?->editorial_notes ? $this->maskSensitiveData($meta->editorial_notes) : null;
        $cleanIncidentReason = $meta?->incident_reason ? $this->maskSensitiveData($meta->incident_reason) : null;
        $cleanContentExcerpt = Str::limit(strip_tags($rawContent), 500);

        // Enlaces redactados: NUNCA enviar URLs privadas con tokens
        $safeRedactedLinks = [];
        if (!empty($meta?->redacted_links)) {
            foreach ($meta->redacted_links as $rl) {
                $safeRedactedLinks[] = [
                    'platform'  => $rl['platform'] ?? 'Material Privado',
                    'category'  => $rl['category'] ?? 'restricted_private',
                    'note'      => 'Acceso restringido para prensa. URL privada protegida por seguridad.',
                ];
            }
        }

        $classification = EditorialClassification::resolve($post);

        return response()->json([
            'success' => true,
            'data'    => [
                'id'                   => $post->id,
                'title'                => $post->title,
                'slug'                 => $post->slug,
                'status'               => $post->status,
                'is_published'         => (bool) $post->is_published,
                'classification'       => $classification,
                'published_at'         => $post->published_at?->format('d/m/Y H:i'),
                'created_at'           => $post->created_at?->format('d/m/Y H:i'),
                'time_ago'             => $post->created_at?->diffForHumans(),
                'featured_image'       => $post->featured_image_url,
                'excerpt'              => $post->excerpt,
                'content_preview'      => $cleanContentExcerpt,
                'author_email'         => $post->author_email,
                'source_subject'       => $post->source_subject,
                'categories'           => $post->categoryNames(),
                'tags'                 => $post->tagNames(),
                'version_token'        => md5((string) $post->updated_at?->timestamp . '_' . $post->status),
                'meta'                 => [
                    'source_message_id'    => $meta?->source_message_id,
                    'received_at'          => $meta?->received_at?->format('d/m/Y H:i'),
                    'musical_release_date' => $meta?->musical_release_date?->format('d/m/Y'),
                    'embargo_until'        => $meta?->embargo_until?->format('d/m/Y H:i'),
                    'is_embargo_active'    => (bool) ($meta?->is_embargo_active && $meta?->embargo_until?->isFuture()),
                    'security_status'      => $meta?->security_status ?? 'passed',
                    'incident_reason'      => $cleanIncidentReason,
                    'editorial_notes'      => $cleanEditorialNotes,
                    'redacted_materials'   => $safeRedactedLinks,
                    'sources'              => is_array($meta?->sources) ? $meta->sources : (json_decode((string) ($meta?->sources ?? ''), true) ?: []),
                    'approved_urls'        => $meta?->approved_urls ?? [],
                    'pending_sources'      => $this->safetyValidator->getPendingUnapprovedSources($post),
                    'has_pending_sources'  => ! empty($this->safetyValidator->getPendingUnapprovedSources($post)),
                    'approved_at'          => $meta?->approved_at?->format('d/m/Y H:i'),
                    'approved_by'          => $meta?->approver?->name ?? ($meta?->approved_by ? "Usuario #{$meta->approved_by}" : null),
                ],
                'media_inventory'      => $mediaInventory,
                'press_materials'      => (\Illuminate\Support\Facades\Schema::hasTable('press_material_links') ? $post->pressMaterialLinks : collect())->map(static function (\App\Models\PressMaterialLink $pml): array {
                    return [
                        'id' => $pml->id,
                        'provider' => $pml->provider,
                        'provider_label' => data_get($pml->metadata, 'provider_label', $pml->provider),
                        'capability' => $pml->provider_capability,
                        'capability_label' => $pml->capabilityLabel(),
                        'resource_kind' => $pml->resource_kind,
                        'redacted_url' => $pml->redacted_url,
                        'link_label' => $pml->link_label,
                        'has_sensitive_token' => (bool) $pml->has_sensitive_token,
                        'status' => $pml->status,
                        'status_label' => $pml->statusLabel(),
                        'status_badge_classes' => $pml->statusBadgeClasses(),
                        'attempts' => $pml->attempts,
                        'max_attempts' => $pml->max_attempts,
                        'next_retry_at' => $pml->next_retry_at?->format('d/m/Y H:i'),
                        'expires_at' => $pml->expires_at?->format('d/m/Y H:i'),
                        'last_result_reason' => $pml->last_result_reason,
                        'detected_mime' => $pml->detected_mime,
                        'original_filename' => $pml->original_filename,
                        'human_file_size' => $pml->humanFileSize(),
                        'requires_manual_selection' => (bool) $pml->requires_manual_selection,
                        'folder_inventory' => is_array($pml->folder_inventory) ? $pml->folder_inventory : [],
                        'can_download' => $pml->status === \App\Models\PressMaterialLink::STATUS_DOWNLOADED_VERIFIED && ! empty($pml->storage_path),
                        'download_url' => $pml->status === \App\Models\PressMaterialLink::STATUS_DOWNLOADED_VERIFIED && ! empty($pml->storage_path)
                            ? route('admin.press-materials.download', $pml)
                            : null,
                        'can_retry' => $pml->provider_capability === \App\Models\PressMaterialLink::CAPABILITY_AUTO_DOWNLOAD
                            && ! $pml->requires_manual_selection
                            && $pml->attempts < $pml->max_attempts
                            && $pml->status !== \App\Models\PressMaterialLink::STATUS_DOWNLOADED_VERIFIED,
                        'retry_url' => route('admin.press-materials.retry', $pml),
                    ];
                })->values()->all(),
                'source'               => [
                    'name'                 => $sourceInfo['source']?->name ?? 'Remitente No Registrado',
                    'status'               => $sourceInfo['status'],
                    'organization_type'    => $sourceInfo['source']?->organization_type ?? 'Desconocido',
                    'is_authorized'        => ($sourceInfo['status'] === 'authorized'),
                ],
                'ai_telemetry'         => $aiAudit,
                'incidents'            => $post->incidents->map(fn($inc) => [
                    'id'               => $inc->id,
                    'incident_type'    => $inc->incident_type,
                    'priority'         => $inc->priority,
                    'action_taken'     => $inc->action_taken,
                    'correlation_score'=> $inc->correlation_score,
                    'detected_diff'    => $inc->detected_diff,
                    'resolution_status'=> $inc->resolution_status,
                    'created_at'       => $inc->created_at->format('d/m/Y H:i'),
                ]),
            ],
        ]);
    }

    /**
     * Acción: Aprobar y Publicar Inmediatamente.
     */
    public function approve(Request $request, Post $post): JsonResponse|RedirectResponse
    {
        $this->ensureAuthorized();
        $this->ensureFromEmailPipeline($post);

        // Si ya está publicado, abortar de inmediato con 409 sin llamadas de red
        if ($post->is_published || $post->status === 'published') {
            $msg = 'La publicación ya fue aprobada o publicada anteriormente por otro administrador.';
            return $request->wantsJson()
                ? response()->json(['success' => false, 'message' => $msg, 'code' => 'already_published'], 409)
                : back()->with('error', $msg);
        }

        // Pre-validar portada utilizable ANTES de abrir transacción y bloquear fila
        $coverValidation = $this->safetyValidator->validatePublishableCoverImage($post, self::MANUAL_COVER_OPTIONS);
        if (! $coverValidation['is_safe']) {
            $msg = $coverValidation['violation'];
            return $request->wantsJson()
                ? response()->json(['success' => false, 'message' => $msg, 'code' => 'safety_violation', 'violations' => [$msg]], 422)
                : back()->with('error', $msg);
        }

        DB::beginTransaction();
        try {
            // Bloqueo pesimista para evitar colisiones de concurrencia
            $lockedPost = Post::lockForUpdate()->find($post->id);

            // 1. Detección de concurrencia / Modificación simultánea
            if (!$lockedPost || $lockedPost->is_published || $lockedPost->status === 'published') {
                DB::rollBack();
                $msg = 'La publicación ya fue aprobada o publicada anteriormente por otro administrador.';
                return $request->wantsJson()
                    ? response()->json(['success' => false, 'message' => $msg, 'code' => 'already_published'], 409)
                    : back()->with('error', $msg);
            }

            // 2. Comprobar incidencias pendientes
            if ($lockedPost->incidents()->where('resolution_status', 'pending_review')->exists()) {
                DB::rollBack();
                $msg = 'No se puede publicar: tiene incidencias o rectificaciones editoriales pendientes de resolución.';
                return $request->wantsJson()
                    ? response()->json(['success' => false, 'message' => $msg, 'code' => 'pending_incidents'], 422)
                    : back()->with('error', $msg);
            }

            // 3. Comprobar retenciones de seguridad y embargos activos
            $meta = $lockedPost->sanitizedMeta;
            if ($meta) {
                if (in_array($meta->security_status, ['held_security', 'rejected'], true)) {
                    DB::rollBack();
                    $msg = "Publicación bloqueada: el contenido se encuentra retenido cautelarmente ({$meta->security_status}). Requiere resolución expresa.";
                    return $request->wantsJson()
                        ? response()->json(['success' => false, 'message' => $msg, 'code' => 'security_held'], 422)
                        : back()->with('error', $msg);
                }

                if ($meta->is_embargo_active) {
                    if ($meta->embargo_until === null) {
                        DB::rollBack();
                        $msg = 'Publicación bloqueada: el material está bajo embargo indefinido o sin fecha confirmada. Requiere resolución expresa.';
                        return $request->wantsJson()
                            ? response()->json(['success' => false, 'message' => $msg, 'code' => 'active_embargo'], 422)
                            : back()->with('error', $msg);
                    }

                    if ($meta->embargo_until->isFuture()) {
                        DB::rollBack();
                        $embargoStr = $meta->embargo_until->format('d/m/Y H:i');
                        $msg = "Publicación bloqueada: el material está bajo embargo hasta el {$embargoStr}. Debe programarse para una fecha posterior.";
                        return $request->wantsJson()
                            ? response()->json(['success' => false, 'message' => $msg, 'code' => 'active_embargo'], 422)
                            : back()->with('error', $msg);
                    }
                }
            }

            // 3.1 Acción Explícita: «Aprobar estas fuentes y publicar»
            // Registra usuario, fecha y URLs aprobadas de forma explícita sin consentimiento oculto
            if ($request->boolean('approve_explicit_sources') || $request->has('approved_urls')) {
                if (! $meta) {
                    $meta = new EmailPostSanitizedMeta();
                    $meta->post_id = $lockedPost->id;
                    $meta->security_status = 'sanitized';
                }

                $candidateUrls = [];
                if ($request->has('sources_to_approve')) {
                    $candidateUrls = array_merge($candidateUrls, (array) $request->input('sources_to_approve'));
                } elseif ($request->has('approved_urls')) {
                    $candidateUrls = array_merge($candidateUrls, (array) $request->input('approved_urls'));
                }

                $validApproved = [];
                foreach ($candidateUrls as $rawCandidate) {
                    $candidate = trim((string) $rawCandidate);
                    if ($candidate === '') {
                        continue;
                    }

                    // Bloqueo estricto de credenciales en URL
                    if (parse_url($candidate, PHP_URL_USER) !== null || parse_url($candidate, PHP_URL_PASS) !== null) {
                        continue;
                    }

                    // Bloqueo estricto de SSRF, esquemas no permitidos, enlaces privados o embargo
                    $cl = $this->safetyValidator->getLinkClassifier()->classify($candidate);
                    if (in_array($cl['classification'], ['suspicious', 'restricted_private', 'under_embargo'], true)) {
                        continue;
                    }

                    $validApproved[] = $candidate;
                }

                if (! empty($validApproved)) {
                    $meta->registerApprovedUrls($validApproved, auth()->id());
                    $meta->save();
                    $lockedPost->setRelation('sanitizedMeta', $meta);

                    $this->auditTrail->recordModel(
                        event: 'editorial_sources_explicitly_approved',
                        model: $lockedPost,
                        before: ['approved_urls' => $meta->getOriginal('approved_urls')],
                        after: [
                            'approved_urls' => $meta->approved_urls,
                            'approved_at'   => $meta->approved_at?->toIso8601String(),
                            'approved_by'   => $meta->approved_by,
                        ],
                        context: [
                            'action'   => 'approve_explicit_sources_and_publish',
                            'actor_id' => auth()->id(),
                            'count'    => count($validApproved),
                        ]
                    );
                }
            }

            // 4. Validación estricta de portada utilizable y seguridad centralizada
            $coverValidation = $this->safetyValidator->validatePublishableCoverImage($lockedPost, self::MANUAL_COVER_OPTIONS);
            if (! $coverValidation['is_safe']) {
                DB::rollBack();
                $msg = $coverValidation['violation'];
                return $request->wantsJson()
                    ? response()->json(['success' => false, 'message' => $msg, 'code' => 'safety_violation', 'violations' => [$msg]], 422)
                    : back()->with('error', $msg);
            }

            $safety = $this->safetyValidator->validatePost($lockedPost, null, self::MANUAL_POST_CONTEXT);
            if (!$safety['is_safe']) {
                DB::rollBack();
                $violations = implode('; ', $safety['violations']);
                $msg = "Publicación rechazada por motivos de seguridad: {$violations}";
                return $request->wantsJson()
                    ? response()->json(['success' => false, 'message' => $msg, 'code' => 'safety_violation', 'violations' => $safety['violations']], 422)
                    : back()->with('error', $msg);
            }

            // 5. Publicar coherentemente
            $before = $lockedPost->getOriginal();
            $lockedPost->status = 'published';
            $lockedPost->is_published = true;
            $lockedPost->published_at = now();
            $lockedPost->save();

            // Actualizar metadatos sanitizados
            if ($meta) {
                $meta->security_status = 'passed';
                $meta->save();
            }

            // Registrar auditoría
            $this->auditTrail->recordModel(
                event: 'editorial_approved',
                model: $lockedPost,
                before: $before,
                after: $lockedPost->getAttributes(),
                context: ['action' => 'approve_and_publish', 'actor_id' => auth()->id()]
            );

            DB::commit();

            $msg = "La noticia '{$lockedPost->title}' ha sido aprobada y publicada correctamente.";
            return $request->wantsJson()
                ? response()->json(['success' => true, 'message' => $msg, 'post_id' => $lockedPost->id])
                : back()->with('success', $msg);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("AdminEditorialController: Error al aprobar post ID {$post->id}.", [
                'post_id' => $post->id,
                'code'    => $e->getCode(),
            ]);
            return $request->wantsJson()
                ? response()->json(['success' => false, 'message' => 'Error interno al procesar la aprobación.'], 500)
                : back()->with('error', 'Error al procesar la aprobación.');
        }
    }

    /**
     * Acción: Aprobar y Programar Publicación Futura.
     */
    public function schedule(Request $request, Post $post): JsonResponse|RedirectResponse
    {
        $this->ensureAuthorized();
        $this->ensureFromEmailPipeline($post);

        if ($post->is_published || $post->status === 'published') {
            $msg = 'La publicación ya fue aprobada o publicada anteriormente.';
            return $request->wantsJson()
                ? response()->json(['success' => false, 'message' => $msg], 409)
                : back()->with('error', $msg);
        }

        // Pre-validar portada utilizable ANTES de abrir transacción y bloquear fila
        $coverValidation = $this->safetyValidator->validatePublishableCoverImage($post, self::MANUAL_COVER_OPTIONS);
        if (! $coverValidation['is_safe']) {
            $msg = $coverValidation['violation'];
            return $request->wantsJson()
                ? response()->json(['success' => false, 'message' => $msg, 'code' => 'safety_violation', 'violations' => [$msg]], 422)
                : back()->with('error', $msg);
        }

        $request->validate([
            'scheduled_at' => ['required', 'date', 'after:now'],
        ]);

        $scheduledAt = Carbon::parse($request->input('scheduled_at'));

        DB::beginTransaction();
        try {
            $lockedPost = Post::lockForUpdate()->find($post->id);

            if (!$lockedPost || $lockedPost->is_published) {
                DB::rollBack();
                $msg = 'La publicación ya fue aprobada o publicada anteriormente.';
                return $request->wantsJson()
                    ? response()->json(['success' => false, 'message' => $msg], 409)
                    : back()->with('error', $msg);
            }

            // 1. Respeto estricto de retenciones de seguridad y embargo
            $meta = $lockedPost->sanitizedMeta;
            if ($meta) {
                if (in_array($meta->security_status, ['held_security', 'rejected'], true)) {
                    DB::rollBack();
                    $msg = "Programación bloqueada: el contenido se encuentra retenido cautelarmente ({$meta->security_status}). Requiere resolución expresa.";
                    return $request->wantsJson()
                        ? response()->json(['success' => false, 'message' => $msg, 'code' => 'security_held'], 422)
                        : back()->with('error', $msg);
                }

                if ($meta->is_embargo_active) {
                    if ($meta->embargo_until === null) {
                        DB::rollBack();
                        $msg = 'Programación bloqueada: el material está bajo embargo indefinido o sin fecha confirmada. Requiere resolución expresa.';
                        return $request->wantsJson()
                            ? response()->json(['success' => false, 'message' => $msg, 'code' => 'embargo_conflict'], 422)
                            : back()->with('error', $msg);
                    }

                    if ($scheduledAt->lt($meta->embargo_until)) {
                        DB::rollBack();
                        $embargoStr = $meta->embargo_until->format('d/m/Y H:i');
                        $msg = "La fecha programada ({$scheduledAt->format('d/m/Y H:i')}) no puede ser anterior al levantamiento del embargo ({$embargoStr}).";
                        return $request->wantsJson()
                            ? response()->json(['success' => false, 'message' => $msg, 'code' => 'embargo_conflict'], 422)
                            : back()->with('error', $msg);
                    }
                }
            }

            // 2. Comprobar incidencias pendientes
            if ($lockedPost->incidents()->where('resolution_status', 'pending_review')->exists()) {
                DB::rollBack();
                $msg = 'No se puede programar: tiene incidencias editoriales pendientes de resolución.';
                return $request->wantsJson()
                    ? response()->json(['success' => false, 'message' => $msg], 422)
                    : back()->with('error', $msg);
            }

            // 2.1 Acción Explícita: Registrar URLs aprobadas si se autorizan explícitamente
            if ($request->boolean('approve_explicit_sources') || $request->has('approved_urls')) {
                if (! $meta) {
                    $meta = new EmailPostSanitizedMeta();
                    $meta->post_id = $lockedPost->id;
                    $meta->security_status = 'sanitized';
                }

                $candidateUrls = [];
                if ($request->has('sources_to_approve')) {
                    $candidateUrls = array_merge($candidateUrls, (array) $request->input('sources_to_approve'));
                } elseif ($request->has('approved_urls')) {
                    $candidateUrls = array_merge($candidateUrls, (array) $request->input('approved_urls'));
                }

                $validApproved = [];
                foreach ($candidateUrls as $rawCandidate) {
                    $candidate = trim((string) $rawCandidate);
                    if ($candidate === '') {
                        continue;
                    }
                    if (parse_url($candidate, PHP_URL_USER) !== null || parse_url($candidate, PHP_URL_PASS) !== null) {
                        continue;
                    }
                    $cl = $this->safetyValidator->getLinkClassifier()->classify($candidate);
                    if (in_array($cl['classification'], ['suspicious', 'restricted_private', 'under_embargo'], true)) {
                        continue;
                    }
                    $validApproved[] = $candidate;
                }

                if (! empty($validApproved)) {
                    $meta->registerApprovedUrls($validApproved, auth()->id());
                    $meta->save();
                    $lockedPost->setRelation('sanitizedMeta', $meta);
                }
            }

            // 3. Validación estricta de portada utilizable y seguridad (respetando fecha programada posterior al embargo)
            $coverValidation = $this->safetyValidator->validatePublishableCoverImage($lockedPost, self::MANUAL_COVER_OPTIONS);
            if (! $coverValidation['is_safe']) {
                DB::rollBack();
                $msg = $coverValidation['violation'];
                return $request->wantsJson()
                    ? response()->json(['success' => false, 'message' => $msg, 'code' => 'safety_violation', 'violations' => [$msg]], 422)
                    : back()->with('error', $msg);
            }

            $safety = $this->safetyValidator->validatePost($lockedPost, $scheduledAt, self::MANUAL_POST_CONTEXT);
            if (!$safety['is_safe']) {
                DB::rollBack();
                $msg = 'Seguridad comprometida: ' . implode('; ', $safety['violations']);
                return $request->wantsJson()
                    ? response()->json(['success' => false, 'message' => $msg], 422)
                    : back()->with('error', $msg);
            }

            // 4. Programar coherentemente
            $before = $lockedPost->getOriginal();
            $lockedPost->status = 'scheduled';
            $lockedPost->is_published = false;
            $lockedPost->published_at = $scheduledAt;
            $lockedPost->save();

            if ($meta) {
                $meta->publish_permitted_at = $scheduledAt;
                $meta->security_status = 'passed';
                $meta->save();
            }

            $this->auditTrail->recordModel(
                event: 'editorial_scheduled',
                model: $lockedPost,
                before: $before,
                after: $lockedPost->getAttributes(),
                context: ['scheduled_at' => $scheduledAt->toDateTimeString(), 'actor_id' => auth()->id()]
            );

            DB::commit();

            $msg = "La noticia ha sido programada con éxito para el {$scheduledAt->format('d/m/Y H:i')}.";
            return $request->wantsJson()
                ? response()->json(['success' => true, 'message' => $msg, 'scheduled_at' => $scheduledAt->toDateTimeString()])
                : back()->with('success', $msg);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("AdminEditorialController: Error al programar post ID {$post->id}.", [
                'post_id' => $post->id,
                'code'    => $e->getCode(),
            ]);
            return $request->wantsJson()
                ? response()->json(['success' => false, 'message' => 'Error interno al programar la publicación.'], 500)
                : back()->with('error', 'Error interno al programar la publicación.');
        }
    }

    /**
     * Acción: Registrar aprobación editorial de URLs concretas verificadas para una noticia.
     */
    public function approveUrls(Request $request, Post $post): JsonResponse|RedirectResponse
    {
        $this->ensureAuthorized();
        $this->ensureFromEmailPipeline($post);

        $urlsInput = $request->input('urls', $request->input('approved_urls', []));
        if (is_string($urlsInput)) {
            $urlsInput = array_filter(array_map('trim', preg_split('/\r?\n|,/', $urlsInput) ?: []));
        }

        if (empty($urlsInput) && $request->boolean('approve_verified_sources')) {
            $meta = $post->sanitizedMeta;
            if ($meta && ! empty($meta->sources)) {
                $decoded = is_array($meta->sources) ? $meta->sources : json_decode((string) $meta->sources, true);
                if (is_array($decoded)) {
                    $urlsInput = $decoded;
                }
            }
        }

        if (empty($urlsInput) || ! is_array($urlsInput)) {
            $msg = 'Debe indicar al menos una URL concreta para aprobar.';
            return $request->wantsJson()
                ? response()->json(['success' => false, 'message' => $msg], 422)
                : back()->with('error', $msg);
        }

        $meta = $post->sanitizedMeta ?: new EmailPostSanitizedMeta(['post_id' => $post->id, 'security_status' => 'sanitized']);

        $approvedList = [];
        $rejectedList = [];

        foreach ($urlsInput as $rawCandidate) {
            $candidate = trim((string) $rawCandidate);
            if ($candidate === '') {
                continue;
            }

            // 1. Bloqueo estricto de credenciales en URL
            if (parse_url($candidate, PHP_URL_USER) !== null || parse_url($candidate, PHP_URL_PASS) !== null) {
                $rejectedList[] = "La URL '{$this->maskSensitiveData($candidate)}' contiene credenciales no permitidas.";
                continue;
            }

            // 2. Bloqueo estricto de SSRF, esquemas no permitidos, enlaces privados o embargo
            $cl = $this->safetyValidator->getLinkClassifier()->classify($candidate);
            if (in_array($cl['classification'], ['suspicious', 'restricted_private', 'under_embargo'], true)) {
                $rejectedList[] = "La URL '{$cl['redacted_url']}' no es admisible para aprobación ({$cl['reason']}).";
                continue;
            }

            $approvedList[] = $candidate;
        }

        if (! empty($approvedList)) {
            $existing = is_array($meta->approved_urls) ? $meta->approved_urls : [];
            $meta->registerApprovedUrls($approvedList, auth()->id());
            $meta->save();

            $this->auditTrail->recordModel(
                event: 'editorial_urls_approved',
                model: $post,
                before: ['approved_urls' => $existing],
                after: [
                    'approved_urls' => $meta->approved_urls,
                    'approved_at'   => $meta->approved_at?->toIso8601String(),
                    'approved_by'   => $meta->approved_by,
                ],
                context: ['actor_id' => auth()->id(), 'count' => count($approvedList)]
            );
        }

        if (! empty($rejectedList)) {
            $msg = implode('; ', $rejectedList);
            return $request->wantsJson()
                ? response()->json(['success' => false, 'message' => $msg, 'approved' => $approvedList, 'rejected' => $rejectedList], 422)
                : back()->with('error', $msg);
        }

        $msg = count($approvedList) . ' URL(s) verificada(s) y aprobada(s) para esta noticia.';
        return $request->wantsJson()
            ? response()->json(['success' => true, 'message' => $msg, 'approved_urls' => $meta->approved_urls])
            : back()->with('success', $msg);
    }

    /**
     * Acción: Rechazar con trazabilidad (sin borrado físico).
     */
    public function reject(Request $request, Post $post): JsonResponse|RedirectResponse
    {
        $this->ensureAuthorized();
        $this->ensureFromEmailPipeline($post);

        $reason = $request->string('reason')->trim()->value() ?: 'Rechazado por el editor';

        DB::beginTransaction();
        try {
            $before = $post->getOriginal();
            $post->status = 'rejected';
            $post->is_published = false;
            $post->save();

            $actor = auth()->user();
            $actorLabel = $actor?->name ? "{$actor->name} (#{$actor->id})" : 'Usuario #' . (auth()->id() ?? 'sistema');
            $meta = $post->sanitizedMeta ?: new EmailPostSanitizedMeta(['post_id' => $post->id]);
            $meta->security_status = 'rejected';
            $meta->incident_reason = $reason;
            $rejectStamp = '[Rechazado el ' . now()->format('d/m/Y H:i') . " por {$actorLabel}]: {$reason}";
            $meta->editorial_notes = trim(($meta->editorial_notes ? $meta->editorial_notes . "\n" : '') . $rejectStamp);
            $meta->save();

            $this->auditTrail->recordModel(
                event: 'editorial_rejected',
                model: $post,
                before: $before,
                after: $post->getAttributes(),
                context: ['reason' => $reason, 'actor_id' => auth()->id(), 'actor_name' => $actor?->name]
            );

            DB::commit();

            $msg = "Pieza rechazada y archivada con trazabilidad.";
            return $request->wantsJson()
                ? response()->json(['success' => true, 'message' => $msg])
                : back()->with('success', $msg);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("AdminEditorialController: Error al rechazar post ID {$post->id}.", [
                'post_id' => $post->id,
                'code'    => $e->getCode(),
            ]);
            return $request->wantsJson()
                ? response()->json(['success' => false, 'message' => 'Error interno al rechazar la publicación.'], 500)
                : back()->with('error', 'Error interno al rechazar la publicación.');
        }
    }

    /**
     * Acción: Devolver una pieza rechazada a la pestaña «Por revisar»,
     * registrando quién realizó la acción y cuándo, sin aprobar fuentes ni publicar.
     */
    public function restore(Request $request, Post $post): JsonResponse|RedirectResponse
    {
        $this->ensureAuthorized();
        $this->ensureFromEmailPipeline($post);

        if ($post->status !== 'rejected') {
            $msg = 'Solo las piezas en estado rechazado pueden devolverse a revisión.';
            return $request->wantsJson()
                ? response()->json(['success' => false, 'message' => $msg], 422)
                : back()->with('error', $msg);
        }

        $reason = $request->string('reason')->trim()->value() ?: 'Devuelto a revisión desde Rechazadas';
        $actor = auth()->user();
        $actorLabel = $actor?->name ? "{$actor->name} (#{$actor->id})" : 'Usuario #' . (auth()->id() ?? 'sistema');
        $restoredAt = now();

        DB::beginTransaction();
        try {
            $before = $post->getOriginal();
            $post->status = 'draft';
            $post->is_published = false;
            $post->save();

            $meta = $post->sanitizedMeta ?: new EmailPostSanitizedMeta(['post_id' => $post->id]);
            $meta->security_status = 'needs_review';
            $restoreStamp = '[Devuelto a revisión el ' . $restoredAt->format('d/m/Y H:i') . " por {$actorLabel}]: {$reason}";
            $meta->editorial_notes = trim(($meta->editorial_notes ? $meta->editorial_notes . "\n" : '') . $restoreStamp);
            $meta->save();

            $this->auditTrail->recordModel(
                event: 'editorial_restored_to_review',
                model: $post,
                before: $before,
                after: $post->getAttributes(),
                context: [
                    'actor_id'    => auth()->id(),
                    'actor_name'  => $actor?->name,
                    'restored_at' => $restoredAt->toIso8601String(),
                    'reason'      => $reason,
                ]
            );

            DB::commit();

            $msg = "La pieza ha sido devuelta a «Por revisar» por {$actorLabel}.";
            return $request->wantsJson()
                ? response()->json(['success' => true, 'message' => $msg])
                : back()->with('success', $msg);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("AdminEditorialController: Error al devolver a revisión post ID {$post->id}.", [
                'post_id' => $post->id,
                'code'    => $e->getCode(),
            ]);
            return $request->wantsJson()
                ? response()->json(['success' => false, 'message' => 'Error interno al devolver la pieza a revisión.'], 500)
                : back()->with('error', 'Error interno al devolver la pieza a revisión.');
        }
    }

    /**
     * Acción administrativa: Reintentar descarga de imagen o reevaluar estado técnico
     * de una pieza individual sin duplicar registros ni publicar automáticamente.
     */
    public function reevaluate(Request $request, Post $post): JsonResponse|RedirectResponse
    {
        $this->ensureAuthorized();
        $this->ensureFromEmailPipeline($post);

        $result = app(EditorialRecoveryService::class)->reevaluatePost(
            post: $post,
            isManualAction: true,
            attemptAutoPublish: false
        );

        $isOk = in_array($result['outcome'], ['image_recovered_still_draft', 'image_retry_scheduled', 'remains_draft'], true);

        if ($request->wantsJson()) {
            return response()->json(['success' => $isOk, 'data' => $result, 'message' => $result['message']]);
        }

        return $isOk
            ? back()->with('success', $result['message'])
            : back()->with('error', $result['message']);
    }

    /**
     * Activa o desactiva el resumen editorial deduplicado vía @SevenRock_Bot
     * sin alterar los avisos de programas externos recibidos.
     */
    public function toggleTelegramAlerts(Request $request): RedirectResponse
    {
        $this->ensureAuthorized();

        $service = app(EditorialTelegramDigestService::class);
        $newState = ! $service->isEnabled();
        $service->setEnabled($newState);

        $this->auditTrail->recordModel(
            event: 'editorial_telegram_alerts_toggled',
            model: \App\Models\ThemeSetting::current(),
            after: ['editorial_telegram_alerts_enabled' => $newState],
            context: ['actor_id' => auth()->id()]
        );

        return back()->with(
            'success',
            $newState
                ? 'Resúmenes editoriales deduplicados activados en @SevenRock_Bot (independientes de programas recibidos).'
                : 'Resúmenes editoriales en @SevenRock_Bot desactivados.'
        );
    }

    /**
     * Acción: Retener por Seguridad o Investigación.
     */
    public function hold(Request $request, Post $post): JsonResponse|RedirectResponse
    {
        $this->ensureAuthorized();
        $this->ensureFromEmailPipeline($post);

        $reason = $request->string('reason')->trim()->value() ?: 'Retenido para revisión cautelar de seguridad';

        DB::beginTransaction();
        try {
            $post->status = 'draft';
            $post->is_published = false;
            $post->save();

            if ($meta = $post->sanitizedMeta) {
                $meta->security_status = 'held_security';
                $meta->incident_reason = $reason;
                $meta->save();
            }

            DB::commit();
            $msg = "Noticia retenida preventivamente.";
            return $request->wantsJson()
                ? response()->json(['success' => true, 'message' => $msg])
                : back()->with('success', $msg);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("AdminEditorialController: Error al programar post ID {$post->id}.", [
                'post_id' => $post->id,
                'code'    => $e->getCode(),
            ]);
            return $request->wantsJson()
                ? response()->json(['success' => false, 'message' => 'Error interno al programar la publicación.'], 500)
                : back()->with('error', 'Error interno al programar la publicación.');
        }
    }

    /**
     * Acción Masiva Aislada: Procesa cada elemento individualmente sin abortar los demás.
     */
    public function bulkAction(Request $request): JsonResponse|RedirectResponse
    {
        $this->ensureAuthorized();

        $request->validate([
            'action'       => ['required', 'in:approve,schedule,reject,hold'],
            'post_ids'     => ['required', 'array', 'min:1'],
            'post_ids.*'   => ['integer', 'exists:posts,id'],
            'scheduled_at' => ['nullable', 'date', 'after:now'],
            'reason'       => ['nullable', 'string', 'max:255'],
        ]);

        $action = $request->input('action');
        $postIds = array_map('intval', $request->input('post_ids'));
        $scheduledAt = $request->input('scheduled_at') ? Carbon::parse($request->input('scheduled_at')) : null;
        $reason = $request->input('reason', 'Acción masiva editorial');

        if ($action === 'schedule' && !$scheduledAt) {
            return $request->wantsJson()
                ? response()->json(['success' => false, 'message' => 'Se requiere una fecha y hora futura para programar.'], 422)
                : back()->with('error', 'Se requiere una fecha y hora para programar.');
        }

        $results = [
            'approved'  => [],
            'scheduled' => [],
            'rejected'  => [],
            'held'      => [],
            'blocked'   => [],
            'errors'    => [],
        ];

        foreach ($postIds as $postId) {
            $candidatePost = Post::find($postId);

            // Validar existencia y origen antes de abrir transacción
            if (!$candidatePost || !$candidatePost->isFromEmailPipeline()) {
                $results['blocked'][] = [
                    'id'     => $postId,
                    'title'  => $candidatePost?->title ?? 'Desconocido',
                    'reason' => 'No pertenece al circuito de ingesta editorial de correo.',
                ];
                continue;
            }

            // Pre-validar portada utilizable ANTES de abrir transacción y bloquear fila
            if (in_array($action, ['approve', 'schedule'], true)) {
                $coverValidation = $this->safetyValidator->validatePublishableCoverImage($candidatePost, self::MANUAL_COVER_OPTIONS);
                if (! $coverValidation['is_safe']) {
                    $results['blocked'][] = [
                        'id'     => $postId,
                        'title'  => $candidatePost->title,
                        'reason' => $coverValidation['violation'],
                    ];
                    continue;
                }
            }

            DB::beginTransaction();
            try {
                $post = Post::lockForUpdate()->find($postId);

                // 1. Validar que provenga de correo
                if (!$post || !$post->isFromEmailPipeline()) {
                    DB::rollBack();
                    $results['blocked'][] = [
                        'id'     => $postId,
                        'title'  => $post?->title ?? 'Desconocido',
                        'reason' => 'No pertenece al circuito de ingesta editorial de correo.',
                    ];
                    continue;
                }

                // 2. Ejecutar según la acción solicitada
                if ($action === 'approve') {
                    // Validar concurrencia
                    if ($post->is_published || $post->status === 'published') {
                        DB::rollBack();
                        $results['blocked'][] = ['id' => $postId, 'title' => $post->title, 'reason' => 'Ya estaba publicada previamente.'];
                        continue;
                    }

                    // Validar incidencias
                    if ($post->incidents()->where('resolution_status', 'pending_review')->exists()) {
                        DB::rollBack();
                        $results['blocked'][] = ['id' => $postId, 'title' => $post->title, 'reason' => 'Incidencia editorial pendiente de resolución.'];
                        continue;
                    }

                    // Validar retención cautelar y embargo
                    $meta = $post->sanitizedMeta;
                    if ($meta) {
                        if (in_array($meta->security_status, ['held_security', 'rejected'], true)) {
                            DB::rollBack();
                            $results['blocked'][] = ['id' => $postId, 'title' => $post->title, 'reason' => "Retenido cautelarmente por seguridad ({$meta->security_status}). Requiere resolución expresa."];
                            continue;
                        }

                        if ($meta->is_embargo_active) {
                            if ($meta->embargo_until === null) {
                                DB::rollBack();
                                $results['blocked'][] = ['id' => $postId, 'title' => $post->title, 'reason' => 'Bajo embargo indefinido o sin fecha confirmada. Requiere resolución expresa.'];
                                continue;
                            }

                            if ($meta->embargo_until->isFuture()) {
                                DB::rollBack();
                                $results['blocked'][] = ['id' => $postId, 'title' => $post->title, 'reason' => "Bajo embargo activo hasta {$meta->embargo_until->format('d/m/Y H:i')}."];
                                continue;
                            }
                        }
                    }

                    // Acción Explícita: Registrar URLs aprobadas si se autorizan explícitamente
                    if ($request->boolean('approve_explicit_sources') || $request->has('approved_urls')) {
                        if (! $meta) {
                            $meta = new EmailPostSanitizedMeta();
                            $meta->post_id = $post->id;
                            $meta->security_status = 'sanitized';
                        }
                        $candidateUrls = [];
                        if ($request->has('sources_to_approve')) {
                            $candidateUrls = array_merge($candidateUrls, (array) $request->input('sources_to_approve'));
                        } elseif ($request->has('approved_urls')) {
                            $candidateUrls = array_merge($candidateUrls, (array) $request->input('approved_urls'));
                        }
                        $validApproved = [];
                        foreach ($candidateUrls as $rawCandidate) {
                            $candidate = trim((string) $rawCandidate);
                            if ($candidate === '' || parse_url($candidate, PHP_URL_USER) !== null || parse_url($candidate, PHP_URL_PASS) !== null) {
                                continue;
                            }
                            $cl = $this->safetyValidator->getLinkClassifier()->classify($candidate);
                            if (in_array($cl['classification'], ['suspicious', 'restricted_private', 'under_embargo'], true)) {
                                continue;
                            }
                            $validApproved[] = $candidate;
                        }
                        if (! empty($validApproved)) {
                            $meta->registerApprovedUrls($validApproved, auth()->id());
                            $meta->save();
                            $post->setRelation('sanitizedMeta', $meta);
                        }
                    }

                    // Validar portada utilizable
                    $coverValidation = $this->safetyValidator->validatePublishableCoverImage($post, self::MANUAL_COVER_OPTIONS);
                    if (! $coverValidation['is_safe']) {
                        DB::rollBack();
                        $results['blocked'][] = ['id' => $postId, 'title' => $post->title, 'reason' => $coverValidation['violation']];
                        continue;
                    }

                    // Validar seguridad
                    $safety = $this->safetyValidator->validatePost($post, null, self::MANUAL_POST_CONTEXT);
                    if (!$safety['is_safe']) {
                        DB::rollBack();
                        $results['blocked'][] = ['id' => $postId, 'title' => $post->title, 'reason' => 'Fallo de seguridad: ' . implode('; ', $safety['violations'])];
                        continue;
                    }

                    $post->status = 'published';
                    $post->is_published = true;
                    $post->published_at = now();
                    $post->save();

                    if ($meta) {
                        $meta->security_status = 'passed';
                        $meta->save();
                    }

                    $results['approved'][] = ['id' => $postId, 'title' => $post->title];
                } elseif ($action === 'schedule') {
                    if ($post->is_published) {
                        DB::rollBack();
                        $results['blocked'][] = ['id' => $postId, 'title' => $post->title, 'reason' => 'La noticia ya se encuentra publicada.'];
                        continue;
                    }

                    $meta = $post->sanitizedMeta;
                    if ($meta) {
                        if (in_array($meta->security_status, ['held_security', 'rejected'], true)) {
                            DB::rollBack();
                            $results['blocked'][] = ['id' => $postId, 'title' => $post->title, 'reason' => "Retenido cautelarmente por seguridad ({$meta->security_status}). Requiere resolución expresa."];
                            continue;
                        }

                        if ($meta->is_embargo_active) {
                            if ($meta->embargo_until === null) {
                                DB::rollBack();
                                $results['blocked'][] = ['id' => $postId, 'title' => $post->title, 'reason' => 'Bajo embargo indefinido o sin fecha confirmada. Requiere resolución expresa.'];
                                continue;
                            }

                            if ($scheduledAt->lt($meta->embargo_until)) {
                                DB::rollBack();
                                $results['blocked'][] = ['id' => $postId, 'title' => $post->title, 'reason' => "Fecha programada anterior al fin del embargo ({$meta->embargo_until->format('d/m/Y H:i')})."];
                                continue;
                            }
                        }
                    }

                    if ($post->incidents()->where('resolution_status', 'pending_review')->exists()) {
                        DB::rollBack();
                        $results['blocked'][] = ['id' => $postId, 'title' => $post->title, 'reason' => 'Incidencia editorial pendiente.'];
                        continue;
                    }

                    // Validar portada utilizable
                    $coverValidation = $this->safetyValidator->validatePublishableCoverImage($post, self::MANUAL_COVER_OPTIONS);
                    if (! $coverValidation['is_safe']) {
                        DB::rollBack();
                        $results['blocked'][] = ['id' => $postId, 'title' => $post->title, 'reason' => $coverValidation['violation']];
                        continue;
                    }

                    $safety = $this->safetyValidator->validatePost($post, $scheduledAt, self::MANUAL_POST_CONTEXT);
                    if (!$safety['is_safe']) {
                        DB::rollBack();
                        $results['blocked'][] = ['id' => $postId, 'title' => $post->title, 'reason' => 'Fallo de seguridad: ' . implode('; ', $safety['violations'])];
                        continue;
                    }

                    $post->status = 'scheduled';
                    $post->is_published = false;
                    $post->published_at = $scheduledAt;
                    $post->save();

                    if ($meta) {
                        $meta->publish_permitted_at = $scheduledAt;
                        $meta->save();
                    }

                    $results['scheduled'][] = ['id' => $postId, 'title' => $post->title];
                } elseif ($action === 'reject') {
                    $post->status = 'rejected';
                    $post->is_published = false;
                    $post->save();

                    if ($meta = $post->sanitizedMeta) {
                        $meta->security_status = 'rejected';
                        $meta->incident_reason = $reason;
                        $meta->save();
                    }

                    $results['rejected'][] = ['id' => $postId, 'title' => $post->title];
                } elseif ($action === 'hold') {
                    $post->status = 'draft';
                    $post->is_published = false;
                    $post->save();

                    if ($meta = $post->sanitizedMeta) {
                        $meta->security_status = 'held_security';
                        $meta->incident_reason = $reason;
                        $meta->save();
                    }

                    $results['held'][] = ['id' => $postId, 'title' => $post->title];
                }

                DB::commit();
            } catch (\Throwable $e) {
                DB::rollBack();
                $results['errors'][] = ['id' => $postId, 'reason' => $e->getMessage()];
            }
        }

        $successCount = count($results['approved']) + count($results['scheduled']) + count($results['rejected']) + count($results['held']);
        $blockedCount = count($results['blocked']) + count($results['errors']);

        $summaryMsg = "Acción masiva finalizada: {$successCount} procesadas correctamente" . ($blockedCount > 0 ? ", {$blockedCount} retenidas o bloqueadas." : ".");

        return $request->wantsJson()
            ? response()->json([
                'success' => true,
                'message' => $summaryMsg,
                'results' => $results,
            ])
            : back()->with('bulk_results', $results)->with('success', $summaryMsg);
    }

    /**
     * Enmascara contraseñas, tokens y claves para garantizar que no viajen al navegador.
     */
    protected function maskSensitiveData(string $text): string
    {
        return preg_replace(
            '/\b(?:password|passcode|contrase[ñn]a|token|secret|key|download_code)\s*[:=]\s*[^\s<"\'&]+/iu',
            '[PROTECTED_CREDENTIAL]',
            $text
        ) ?? $text;
    }

    protected function ensureAuthorized(): void
    {
        $user = auth()->user();
        if (!$user) {
            abort(401, 'No autenticado.');
        }

        // Requiere rol de administrador o permiso explícito
        $isAuthorized = false;
        if (method_exists($user, 'hasAnyRole')) {
            $isAuthorized = $user->hasAnyRole(['Admin', 'Super Admin']);
        } elseif (method_exists($user, 'can')) {
            $isAuthorized = $user->can('admin') || $user->can('publish-posts');
        }

        if (!$isAuthorized && !($user->is_admin ?? false)) {
            abort(403, 'Acceso denegado: se requieren permisos administrativos para operar la Bandeja Editorial.');
        }
    }

    protected function ensureFromEmailPipeline(Post $post): void
    {
        if (!$post->isFromEmailPipeline()) {
            abort(403, 'Acceso restringido: Esta publicación fue creada manualmente y es ajena a la Bandeja Editorial.');
        }
    }
}
