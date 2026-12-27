<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Support\PublicMediaUrl;
use App\Support\ReleasePublicContentPolicy;
use App\Support\YouTubeUrl;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;

class NewRelease extends Model
{
    use Auditable;
    use \Illuminate\Database\Eloquent\SoftDeletes;

    protected static function booted(): void
    {
        $bumpVersion = static function (): void {
            \Illuminate\Support\Facades\Cache::forever('cache.version.new_releases', now()->timestamp);
        };

        static::saved($bumpVersion);
        static::deleted($bumpVersion);

        static::saved(static function (NewRelease $newRelease): void {
            $wasActive = filter_var($newRelease->getOriginal('is_active'), FILTER_VALIDATE_BOOLEAN);
            $isActiveNow = filter_var($newRelease->is_active, FILTER_VALIDATE_BOOLEAN);

            $newlyActive = $newRelease->wasRecentlyCreated && $isActiveNow;
            $updatedToActive = ! $wasActive && $isActiveNow;

            if ($newlyActive || $updatedToActive) {
                // Las maquetas publicadas desde el panel (origin='submission') tienen su
                // propio circuito de aviso (App\Services\SubmissionPublisher), que se envía
                // tras confirmar la transacción y deja estado reintentable. Aquí se omite
                // para no duplicar el correo; el resto de orígenes conserva su comportamiento.
                if ($newRelease->origin !== 'submission') {
                    $newRelease->sendPublishedNotification();
                }

                if ($newRelease->show_in_feed) {
                    try {
                    \App\Models\CommunityPost::query()->create([
                        'user_id' => null,
                        'talent_id' => null,
                        'content' => "📢 ¡Nuevo Lanzamiento en la señal de Seven Rock Radio! 🎸\n\nEscucha \"{$newRelease->title}\" de {$newRelease->artist_name}. Descubre la reseña completa, su música y redes sociales ingresando al enlace:\n" . route('new-releases.single', $newRelease->slug),
                        'youtube_url' => $newRelease->youtube_url ?: null,
                    ]);
                } catch (\Throwable $e) {
                    Log::error("Fallo al crear post automático en Muro para lanzamiento ID {$newRelease->id}: " . $e->getMessage());
                }
                }
            }
        });
    }

    public const REVIEW_PENDING = 'pending_review';
    public const REVIEW_PUBLISHED = 'published';
    public const REVIEW_REJECTED = 'rejected';

    /** @var array<string, string> */
    public const RELEASE_TYPES = [
        'single' => 'Single',
        'ep' => 'EP',
        'album' => 'Álbum',
        'other' => 'Otro',
    ];

    protected $fillable = [
        'title',
        'slug',
        'artist_name',
        'release_type',
        'radio_artist_id',
        'released_at',
        'announced_at',
        'published_at',
        'cover_image',
        'cover_source',
        'cover_permission_credit',
        'audio_path',
        'youtube_url',
        'spotify_url',
        'facebook_url',
        'instagram_url',
        'official_url',
        'download_url',
        'description',
        'description_en',
        'review_content_hash',
        'review_generated_at',
        'proposal_summary',
        'is_active',
        'review_status',
        'rejection_reason',
        'reviewed_by',
        'reviewed_at',
        'manual_approved_by',
        'manual_approved_at',
        'manual_approval_warnings',
        'received_at',
        'is_embargo_active',
        'embargo_until',
        'usage_conditions',
        'intake_metadata',
        'source_subject',
        'source_message_id',
        'source_sender_email',
        'source_sender_auth',
        'security_status',
        'incident_reason',
        'show_in_feed',
        'author_email',
        'notification_sender',
        'origin',
    ];

    protected function casts(): array
    {
        return [
            'trash_snapshot'=>'array',
            'released_at'        => 'date',
            'announced_at'       => 'date',
            'published_at'       => 'datetime',
            'reviewed_at'              => 'datetime',
            'manual_approved_by'       => 'integer',
            'manual_approved_at'       => 'datetime',
            'manual_approval_warnings' => 'array',
            'review_generated_at'      => 'datetime',
            'received_at'        => 'datetime',
            'embargo_until'      => 'datetime',
            'is_active'          => 'boolean',
            'is_embargo_active'  => 'boolean',
            'show_in_feed'       => 'boolean',
            'reviewed_by'        => 'integer',
            'source_sender_auth' => 'array',
            'intake_metadata'    => 'array',
        ];
    }

    public function getUrlAttribute(): string
    {
        return route('new-releases.single', $this->slug);
    }

    /**
     * Criterio base compartido por el catálogo público de Nuevos Lanzamientos:
     * activo, aprobado editorialmente, sin retenciones ni embargo, publicado efectivamente
     * y habilitado para mostrarse en el feed público (sin exigir archivo MP3).
     */
    public function scopePublicCatalogBase(Builder $query): Builder
    {
        return $query
            ->publiclyAccessible()
            ->where('show_in_feed', true);
    }

    /**
     * Orden editorial por fecha real del lanzamiento musical (`released_at` descendente),
     * desempatando por fecha de publicación en Seven Rock Radio y después por ID.
     */
    public function scopeOrderByReleaseRecency(Builder $query): Builder
    {
        return $query
            ->orderByDesc('released_at')
            ->orderByRaw('CASE WHEN published_at IS NULL THEN 1 ELSE 0 END ASC')
            ->orderByDesc('published_at')
            ->orderByDesc('id');
    }

    /**
     * Novedades ya editadas (fecha real confirmada hoy o anterior), ordenadas por `released_at` DESC.
     */
    public function scopeLatestAvailableReleases(Builder $query): Builder
    {
        return $query
            ->publicCatalogBase()
            ->whereNotNull('released_at')
            ->whereDate('released_at', '<=', now()->toDateString())
            ->orderByReleaseRecency();
    }

    /**
     * Lanzamientos futuros ya aprobados y anunciables, ordenados del más próximo al más lejano.
     */
    public function scopeUpcomingPublicReleases(Builder $query): Builder
    {
        return $query
            ->publicCatalogBase()
            ->whereNotNull('released_at')
            ->whereDate('released_at', '>', now()->toDateString())
            ->orderBy('released_at', 'asc')
            ->orderByRaw('CASE WHEN published_at IS NULL THEN 1 ELSE 0 END ASC')
            ->orderByDesc('published_at')
            ->orderByDesc('id');
    }

    /**
     * Registros públicos del catálogo sin fecha real confirmada (`released_at IS NULL`).
     */
    public function scopeUnconfirmedDatePublicReleases(Builder $query): Builder
    {
        return $query
            ->publicCatalogBase()
            ->whereNull('released_at')
            ->orderByRaw('CASE WHEN published_at IS NULL THEN 1 ELSE 0 END ASC')
            ->orderByDesc('published_at')
            ->orderByDesc('id');
    }

    public function isUpcomingRelease(): bool
    {
        return $this->released_at !== null
            && $this->released_at->copy()->startOfDay()->gt(now()->startOfDay());
    }

    public function hasConfirmedReleaseDate(): bool
    {
        return $this->released_at !== null;
    }

    public function formattedReleaseDate(): ?string
    {
        return $this->released_at?->copy()->locale('es')->translatedFormat('j \d\e F \d\e Y');
    }

    public function formattedAnnouncedDate(): ?string
    {
        return $this->announced_at?->copy()->locale('es')->translatedFormat('j \d\e F \d\e Y');
    }

    public function formattedPublishedDate(): ?string
    {
        $date = $this->published_at ?? $this->created_at;

        return $date?->copy()->locale('es')->translatedFormat('j \d\e F \d\e Y');
    }

    public function cleanReviewEs(): string
    {
        return trim(str_replace(['\\r\\n', '\\r', '\\n', "\r\n", "\r"], "\n", (string) ($this->description ?? '')));
    }

    public function cleanReviewEn(): string
    {
        return trim(str_replace(['\\r\\n', '\\r', '\\n', "\r\n", "\r"], "\n", (string) ($this->description_en ?? '')));
    }

    public function publicReviewEs(): string
    {
        return ReleasePublicContentPolicy::sanitizePublicReview($this->description);
    }

    public function publicReviewEn(): string
    {
        return ReleasePublicContentPolicy::sanitizePublicReview($this->description_en);
    }

    /**
     * @return array<int, string>
     */
    public function publicAvailableReviewLanguages(): array
    {
        $languages = [];
        if ($this->publicReviewEs() !== '') {
            $languages[] = 'es';
        }
        if ($this->publicReviewEn() !== '') {
            $languages[] = 'en';
        }

        return $languages;
    }

    public function publicExcerpt(?string $lang = null, int $limit = 150): string
    {
        $raw = match ($lang) {
            'en' => $this->description_en,
            'es' => $this->description,
            default => trim((string) $this->description) !== '' ? $this->description : $this->description_en,
        };

        return ReleasePublicContentPolicy::excerpt($raw, $limit);
    }

    /**
     * @return array<int, string>
     */
    public function availableReviewLanguages(): array
    {
        $languages = [];
        if ($this->cleanReviewEs() !== '') {
            $languages[] = 'es';
        }
        if ($this->cleanReviewEn() !== '') {
            $languages[] = 'en';
        }

        return $languages;
    }

    public function hasCompleteBilingualReviews(): bool
    {
        return $this->cleanReviewEs() !== '' && $this->cleanReviewEn() !== '';
    }

    public function defaultReviewLanguage(): ?string
    {
        return $this->availableReviewLanguages()[0] ?? null;
    }

    public static function safeExternalUrl(?string $url): ?string
    {
        $trimmed = trim((string) $url);
        if ($trimmed === '' || filter_var($trimmed, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true) ? $trimmed : null;
    }

    public function getSpotifyPublicUrlAttribute(): ?string
    {
        return ReleasePublicContentPolicy::filterSpotifyPublicUrl($this->spotify_url);
    }

    public function getYoutubePublicUrlAttribute(): ?string
    {
        return ReleasePublicContentPolicy::filterYoutubePublicUrl($this->youtube_url);
    }

    public function getFacebookPublicUrlAttribute(): ?string
    {
        return ReleasePublicContentPolicy::filterFacebookPublicUrl($this->facebook_url);
    }

    public function getInstagramPublicUrlAttribute(): ?string
    {
        return ReleasePublicContentPolicy::filterInstagramPublicUrl($this->instagram_url);
    }

    public function getOfficialPublicUrlAttribute(): ?string
    {
        return ReleasePublicContentPolicy::filterOfficialPublicUrl($this->official_url);
    }

    /**
     * Criterio público único de la ficha: activo, publicado efectivamente y sin embargo vigente.
     *
     * - Permite anunciar un álbum/single con fecha musical futura (`released_at > now()`)
     *   siempre que esté aprobado, activo y sin embargo vigente (la vista lo identifica como
     *   «Lanzamiento previsto para…», nunca como ya editado).
     * - Excluye borradores, pendientes de revisión, rechazados, retenciones de seguridad y embargos.
     */
    public function scopePubliclyAccessible(Builder $query): Builder
    {
        $query
            ->where('is_active', true)
            ->where(fn (Builder $q) => $q
                ->where('is_embargo_active', false)
                ->orWhereNull('is_embargo_active')
                ->orWhere(fn (Builder $e) => $e->whereNotNull('embargo_until')->where('embargo_until', '<=', now())))
            ->where(fn (Builder $q) => $q
                ->whereNull('security_status')
                ->orWhereNotIn('security_status', self::SECURITY_HOLD_STATUSES));

        if (Schema::hasColumn($this->getTable(), 'review_status')) {
            $query->where(fn (Builder $q) => $q
                ->whereNull('review_status')
                ->orWhere('review_status', self::REVIEW_PUBLISHED));
        }

        if (Schema::hasColumn($this->getTable(), 'published_at')) {
            $query->where(fn (Builder $q) => $q
                ->whereNull('published_at')
                ->orWhere('published_at', '<=', now()));
        }

        return $query;
    }

    public function isPubliclyAccessible(): bool
    {
        if ($this->trashed() || ! $this->is_active) {
            return false;
        }

        if ($this->hasSecurityHold()) {
            return false;
        }

        if ($this->review_status !== null && $this->review_status !== self::REVIEW_PUBLISHED) {
            return false;
        }

        if ($this->published_at !== null && $this->published_at->isFuture()) {
            return false;
        }

        if ($this->is_embargo_active) {
            return $this->embargo_until !== null && ! $this->embargo_until->isFuture();
        }

        return true;
    }

    public function effectiveReviewStatus(): string
    {
        $explicit = trim((string) ($this->review_status ?? ''));
        if (in_array($explicit, [self::REVIEW_PENDING, self::REVIEW_PUBLISHED, self::REVIEW_REJECTED], true)) {
            return $explicit;
        }

        if ((string) $this->security_status === 'rejected') {
            return self::REVIEW_REJECTED;
        }

        return $this->is_active ? self::REVIEW_PUBLISHED : self::REVIEW_PENDING;
    }

    public function releaseTypeLabel(): string
    {
        $key = trim((string) ($this->release_type ?? ''));

        return self::RELEASE_TYPES[$key] ?? 'Sin clasificar';
    }

    /**
     * Lista explícita de datos faltantes para revisión editorial (sin inventar valores).
     *
     * @return array<int, string>
     */
    public function missingFieldsSummary(): array
    {
        $missing = [];
        if (blank($this->cover_image)) {
            $missing[] = 'Portada';
        } elseif (blank($this->cover_permission_credit)) {
            $missing[] = 'Permiso o crédito de portada';
        }
        if ($this->released_at === null) {
            $missing[] = 'Fecha de lanzamiento musical';
        }
        if (blank($this->release_type)) {
            $missing[] = 'Tipo (single/EP/álbum)';
        }
        if ($this->cleanReviewEs() === '' && $this->cleanReviewEn() === '') {
            $missing[] = 'Reseña editorial verificada (Español e Inglés)';
        } elseif ($this->cleanReviewEs() === '') {
            $missing[] = 'Reseña editorial en español';
        } elseif ($this->cleanReviewEn() === '') {
            $missing[] = 'Reseña editorial en inglés';
        }
        if (blank($this->official_url) && blank($this->spotify_url) && blank($this->youtube_url)) {
            $missing[] = 'Enlaces oficiales o de escucha';
        }

        return $missing;
    }

    /**
     * Lista de advertencias editoriales y de documentación de permisos que pueden ser
     * dispensadas explícitamente en una aprobación manual (sin incluir bloqueos duros
     * de embargo o seguridad técnica).
     *
     * @return array<int, string>
     */
    public function editorialApprovalWarnings(): array
    {
        $warnings = array_map(
            static fn (string $field): string => 'Falta: '.$field,
            $this->missingFieldsSummary()
        );

        $bilingualReport = app(\App\Services\ReleaseIntake\ReleaseBilingualReviewGenerator::class)->validateBilingualReviews(
            $this,
            $this->description,
            $this->description_en,
            (string) ($this->proposal_summary ?? '')
        );

        if (! ($bilingualReport['valid'] ?? false)) {
            $hasMissingEs = $this->cleanReviewEs() === '';
            $hasMissingEn = $this->cleanReviewEn() === '';

            foreach ((array) ($bilingualReport['issues'] ?? []) as $issue) {
                $issueText = trim((string) $issue);
                if ($issueText === '') {
                    continue;
                }

                // Evitar duplicar el aviso cuando ya se indicó en missingFieldsSummary()
                if ($hasMissingEs && str_contains($issueText, 'Falta una reseña válida en español')) {
                    continue;
                }
                if ($hasMissingEn && str_contains($issueText, 'Falta una reseña válida en inglés')) {
                    continue;
                }

                $warnings[] = $issueText;
            }
        }

        return array_values(array_unique($warnings));
    }

    /**
     * Detecta posibles duplicados por Message-ID, artista+título normalizados o enlaces de origen.
     * Nunca fusiona automáticamente un single con un álbum del mismo nombre.
     *
     * @return \Illuminate\Support\Collection<int, array{release: self, reason: string, different_type: bool}>
     */
    public function findPotentialDuplicates(): \Illuminate\Support\Collection
    {
        $candidates = static::query()
            ->where('id', '!=', $this->id)
            ->where(function (Builder $q): void {
                $hasCondition = false;

                if (filled($this->source_message_id)) {
                    $q->orWhere('source_message_id', $this->source_message_id);
                    $hasCondition = true;
                }

                if (filled($this->artist_name) && filled($this->title)) {
                    $q->orWhere(function (Builder $sub): void {
                        $sub->whereRaw('LOWER(TRIM(artist_name)) = ?', [mb_strtolower(trim((string) $this->artist_name))])
                            ->whereRaw('LOWER(TRIM(title)) = ?', [mb_strtolower(trim((string) $this->title))]);
                    });
                    $hasCondition = true;
                }

                foreach (['official_url', 'spotify_url', 'youtube_url'] as $urlCol) {
                    $val = trim((string) ($this->{$urlCol} ?? ''));
                    if ($val !== '' && Schema::hasColumn($this->getTable(), $urlCol)) {
                        $q->orWhere($urlCol, $val);
                        $hasCondition = true;
                    }
                }

                if (! $hasCondition) {
                    $q->whereRaw('1 = 0');
                }
            })
            ->limit(10)
            ->get();

        $myType = trim((string) ($this->release_type ?? ''));

        return $candidates->map(function (self $other) use ($myType): array {
            $reasons = [];
            if (filled($this->source_message_id) && strcasecmp((string) $this->source_message_id, (string) $other->source_message_id) === 0) {
                $reasons[] = 'Mismo Message-ID';
            }
            if (mb_strtolower(trim((string) $this->artist_name)) === mb_strtolower(trim((string) $other->artist_name))
                && mb_strtolower(trim((string) $this->title)) === mb_strtolower(trim((string) $other->title))) {
                $reasons[] = 'Mismo artista y título';
            }
            foreach (['official_url' => 'enlace oficial', 'spotify_url' => 'Spotify', 'youtube_url' => 'YouTube'] as $col => $label) {
                $a = trim((string) ($this->{$col} ?? ''));
                $b = trim((string) ($other->{$col} ?? ''));
                if ($a !== '' && $a === $b) {
                    $reasons[] = "Mismo {$label}";
                }
            }

            $otherType = trim((string) ($other->release_type ?? ''));
            $differentType = $myType !== '' && $otherType !== '' && $myType !== $otherType;

            return [
                'release' => $other,
                'reason' => implode(' · ', array_unique($reasons)),
                'different_type' => $differentType,
            ];
        });
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function manualApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manual_approved_by');
    }

    /**
     * Determina si el lanzamiento se encuentra bajo un embargo activo vigente o fecha futura.
     */
    public function isUnderActiveEmbargo(): bool
    {
        if ($this->is_embargo_active) {
            if ($this->embargo_until === null) {
                return true;
            }

            return $this->embargo_until->isFuture();
        }

        if ($this->released_at !== null && $this->released_at->isFuture()) {
            return true;
        }

        return false;
    }

    public const STATUS_APPROVED_FOR_BROADCAST = 'approved_for_broadcast';
    public const STATUS_BROADCAST_DELIVERED = 'broadcast_delivered';
    public const STATUS_BROADCAST_DELIVERY_FAILED = 'broadcast_delivery_failed';

    public const SECURITY_HOLD_STATUSES = [
        'needs_review',
        'held_security',
        'rejected',
        'failed_metadata',
    ];

    /**
     * Indica si el lanzamiento tiene una retención de seguridad o validación activa
     * (incluyendo 'needs_review') que bloquea su aprobación para emisión.
     */
    public function hasSecurityHold(): bool
    {
        return in_array((string) $this->security_status, self::SECURITY_HOLD_STATUSES, true);
    }

    /**
     * Aprobación expresa de EMISIÓN EN RADIO (solo RadioBOSS).
     * - NUNCA reutiliza is_active (visibilidad web ≠ permiso de emisión).
     * - El canal /submissions queda excluido aunque la maqueta figure como aprobada.
     * - NO autoriza Archive.org (ver isApprovedForArchive()).
     */
    public function isApprovedForBroadcast(): bool
    {
        if ($this->origin === 'submission') {
            return false;
        }

        return in_array((string) $this->security_status, [
            self::STATUS_APPROVED_FOR_BROADCAST,
            self::STATUS_BROADCAST_DELIVERED,
        ], true);
    }

    /**
     * Indica si la entrega efectiva del audio a RadioBOSS ya fue confirmada.
     */
    public function isBroadcastDelivered(): bool
    {
        return $this->origin !== 'submission'
            && $this->security_status === self::STATUS_BROADCAST_DELIVERED;
    }

    /**
     * Indica si una subida autorizada a RadioBOSS falló o se detuvo por colisión/verificación
     * y admite un reintento explícito del administrador.
     */
    public function hasBroadcastDeliveryFailed(): bool
    {
        return $this->origin !== 'submission'
            && $this->security_status === self::STATUS_BROADCAST_DELIVERY_FAILED;
    }

    /**
     * Autorización INDEPENDIENTE para redistribuir el audio en Archive.org (repositorio público descargable).
     * Desactivada por defecto: requiere una columna explícita y registrada (archive_upload_approved_at +
     * archive_upload_approved_by) que este parche NO crea. Mientras no exista, siempre devuelve false.
     * La aprobación de emisión en radio no implica esta autorización.
     */
    public function isApprovedForArchive(): bool
    {
        if ($this->origin === 'submission') {
            return false;
        }

        $attributes = $this->getAttributes();
        if (! array_key_exists('archive_upload_approved_at', $attributes) || ! array_key_exists('archive_upload_approved_by', $attributes)) {
            return false;
        }

        return $attributes['archive_upload_approved_at'] !== null && $attributes['archive_upload_approved_by'] !== null;
    }

    /**
     * Requisitos para enviar a RadioBOSS: aprobación de emisión y sin embargo vigente.
     */
    public function canDispatchBroadcast(): bool
    {
        return $this->isApprovedForBroadcast() && ! $this->isUnderActiveEmbargo();
    }

    /**
     * Requisitos para enviar a Archive.org: autorización independiente y sin embargo vigente.
     */
    public function canDispatchArchive(): bool
    {
        return $this->isApprovedForArchive() && ! $this->isUnderActiveEmbargo();
    }

    public function trackSubmission(): HasOne
    {
        return $this->hasOne(TrackSubmission::class, 'new_release_id');
    }

    public function dataRequests(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ReleaseDataRequest::class, 'new_release_id');
    }

    /**
     * Detecta los datos concretos faltantes o dudosos que se pueden solicitar al remitente
     * (sin incluir reseñas editoriales ES/EN, que son responsabilidad de la radio,
     * y sin pedir archivos o enlaces que ya existan y sean válidos).
     *
     * @param  array<int, string>  $fieldsToConfirm
     * @return array<string, string>
     */
    public function missingDataForRequest(array $fieldsToConfirm = []): array
    {
        $missing = [];
        $confirmSet = array_values(array_unique(array_merge(
            $fieldsToConfirm,
            (array) data_get($this->intake_metadata, 'fields_needing_confirmation', [])
        )));

        if (! $this->hasValidCoverImage()) {
            $missing['cover_image'] = ReleaseDataRequest::FIELD_LABELS['cover_image'];
        } elseif (in_array('cover_image', $confirmSet, true)) {
            $missing['cover_image'] = 'Confirmar o corregir: '.ReleaseDataRequest::FIELD_LABELS['cover_image'];
        }

        if (blank($this->cover_permission_credit)) {
            $missing['cover_permission_credit'] = ReleaseDataRequest::FIELD_LABELS['cover_permission_credit'];
        } elseif (in_array('cover_permission_credit', $confirmSet, true)) {
            $missing['cover_permission_credit'] = 'Confirmar o corregir: '.ReleaseDataRequest::FIELD_LABELS['cover_permission_credit'];
        }

        if ($this->released_at === null) {
            $missing['released_at'] = ReleaseDataRequest::FIELD_LABELS['released_at'];
        } elseif (in_array('released_at', $confirmSet, true)) {
            $missing['released_at'] = 'Confirmar o corregir: '.ReleaseDataRequest::FIELD_LABELS['released_at'];
        }

        if (blank($this->release_type)) {
            $missing['release_type'] = ReleaseDataRequest::FIELD_LABELS['release_type'];
        } elseif (in_array('release_type', $confirmSet, true)) {
            $missing['release_type'] = 'Confirmar o corregir: '.ReleaseDataRequest::FIELD_LABELS['release_type'];
        }

        // Detección de enlaces dudosos ya existentes (p. ej. repositorio privado o URL no canónica)
        if (filled($this->official_url) && ReleasePublicContentPolicy::filterOfficialPublicUrl($this->official_url) === null) {
            $missing['official_url'] = 'Confirmar o corregir: '.ReleaseDataRequest::FIELD_LABELS['official_url'].' (el enlace actual no es válido o apunta a un repositorio privado)';
        } elseif (in_array('official_url', $confirmSet, true)) {
            $missing['official_url'] = 'Confirmar o corregir: '.ReleaseDataRequest::FIELD_LABELS['official_url'];
        }

        if (filled($this->spotify_url) && app(\App\Services\ReleaseIntake\ReleaseSocialLinks::class)->normalize($this->spotify_url, 'spotify') === null) {
            $missing['spotify_url'] = 'Confirmar o corregir: '.ReleaseDataRequest::FIELD_LABELS['spotify_url'];
        } elseif (in_array('spotify_url', $confirmSet, true)) {
            $missing['spotify_url'] = 'Confirmar o corregir: '.ReleaseDataRequest::FIELD_LABELS['spotify_url'];
        }

        if (filled($this->youtube_url) && app(\App\Services\ReleaseIntake\ReleaseSocialLinks::class)->normalize($this->youtube_url, 'youtube') === null) {
            $missing['youtube_url'] = 'Confirmar o corregir: '.ReleaseDataRequest::FIELD_LABELS['youtube_url'];
        } elseif (in_array('youtube_url', $confirmSet, true)) {
            $missing['youtube_url'] = 'Confirmar o corregir: '.ReleaseDataRequest::FIELD_LABELS['youtube_url'];
        }

        $hasListeningLink = filled($this->official_public_url)
            || filled($this->spotify_public_url)
            || filled($this->youtube_public_url);

        if (! $hasListeningLink) {
            $missing['listening_links'] = ReleaseDataRequest::FIELD_LABELS['listening_links'];
        } elseif (in_array('listening_links', $confirmSet, true)) {
            $missing['listening_links'] = 'Confirmar o corregir: '.ReleaseDataRequest::FIELD_LABELS['listening_links'];
        }

        if (blank($this->audio_path) && ! $hasListeningLink) {
            $missing['audio_path'] = ReleaseDataRequest::FIELD_LABELS['audio_path'];
        } elseif (in_array('audio_path', $confirmSet, true)) {
            $missing['audio_path'] = 'Confirmar o corregir: '.ReleaseDataRequest::FIELD_LABELS['audio_path'];
        }

        return $missing;
    }

    public function sendPublishedNotification(): void
    {
        if (! Schema::hasColumn($this->getTable(), 'author_email')) {
            return;
        }

        // Distinción de procedencia:
        // Solo los lanzamientos enviados voluntariamente por artistas ('submission')
        // o creados manualmente por administradores ('manual') pueden enviar notificaciones.
        // Los lanzamientos importados ('email') y los de procedencia desconocida ('unknown' o nulos)
        // tienen bloqueadas las notificaciones automáticas para evitar spam a terceros.
        $origin = (string) ($this->origin ?? 'unknown');
        if (! in_array($origin, ['submission', 'manual'], true)) {
            Log::info("Notificación omitida para NewRelease ID {$this->id}: procedencia '{$origin}' no autorizada para avisos automáticos.");
            return;
        }

        $emailString = trim((string) $this->author_email);
        if ($emailString === '') {
            return;
        }

        // Dividir por punto y coma (;) o coma (,) y limpiar espacios
        $emails = array_values(array_filter(array_map('trim', preg_split('/[;,]/', $emailString))));
        if (empty($emails)) {
            return;
        }

        // Excluir bots internos y direcciones del sistema
        $ignored = array_filter([
            'dark.vader.agent@gmail.com',
            'prog.sevenrockradio@gmail.com',
            strtolower(trim((string) config('mail.from.address'))),
        ]);

        $emails = array_values(array_filter($emails, function ($e) use ($ignored) {
            return ! in_array(strtolower($e), $ignored, true);
        }));

        if (empty($emails)) {
            return;
        }

        try {
            $sender = Schema::hasColumn($this->getTable(), 'notification_sender') && $this->notification_sender
                ? trim((string) $this->notification_sender)
                : config('mail.from.address');

            Mail::to($emails)->send(
                new \App\Mail\NewReleasePublishedMail($this, $sender)
            );

            Log::info("Email de notificación de publicación enviado a los autores (" . implode(', ', $emails) . ") para el lanzamiento ID: {$this->id}");
        } catch (\Throwable $e) {
            Log::error("Fallo al enviar email de notificación de publicación para lanzamiento ID {$this->id}: " . $e->getMessage());
        }
    }

    public function radioArtist(): BelongsTo
    {
        return $this->belongsTo(RadioArtist::class, 'radio_artist_id');
    }

    public function pressMaterialLinks(): \Illuminate\Database\Eloquent\Relations\MorphMany
    {
        return $this->morphMany(PressMaterialLink::class, 'linkable');
    }

    public function hasValidCoverImage(): bool
    {
        $raw = trim((string) ($this->cover_image ?? ''));
        if ($raw === '' || str_starts_with(strtolower($raw), 'data:') || str_contains(strtolower($raw), 'placeholder')) {
            return false;
        }

        return filled(PublicMediaUrl::normalizePublicUrl($raw));
    }

    public function youtubeVideoId(): ?string
    {
        $url = $this->youtube_public_url;
        if ($url === null) {
            return null;
        }

        return YouTubeUrl::videoId($url);
    }

    public function youtubeThumbnailUrl(): ?string
    {
        $videoId = $this->youtubeVideoId();
        if ($videoId === null) {
            return null;
        }

        return "https://i.ytimg.com/vi/{$videoId}/hqdefault.jpg";
    }

    public function publicCardImageUrl(): ?string
    {
        if ($this->hasValidCoverImage()) {
            return PublicMediaUrl::normalizePublicUrl($this->cover_image);
        }

        return $this->youtubeThumbnailUrl();
    }

    public function publicOgImageUrl(): ?string
    {
        return $this->publicCardImageUrl();
    }

    public function getCoverImageUrlAttribute(): string
    {
        if ($this->hasValidCoverImage()) {
            return PublicMediaUrl::normalizePublicUrl($this->cover_image);
        }

        return $this->youtubeThumbnailUrl() ?? '';
    }

    public function getAudioUrlAttribute(): string
    {
        return PublicMediaUrl::normalizePublicUrl($this->audio_path) ?: '';
    }

    public function getYoutubeEmbedUrlAttribute(): string
    {
        $videoId = $this->youtubeVideoId();
        if ($videoId === null) {
            return '';
        }

        return 'https://www.youtube.com/embed/' . $videoId . '?autoplay=0&enablejsapi=1&wmode=transparent&rel=0&showinfo=0';
    }

    public function isFromEmailPipeline(): bool
    {
        return $this->origin === 'email'
            || !empty($this->source_subject)
            || !empty($this->source_message_id);
    }
}
