<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Support\WordPressContent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use App\Support\PublicMediaUrl;
use Illuminate\Support\Facades\Schema;

class Post extends Model
{
    use Auditable;
    use \Illuminate\Database\Eloquent\SoftDeletes;

    public const DEFAULT_CARD_OBJECT_POSITION = '50% 8%';

    public const DARTH_VADER_EMAIL = 'dark.vader.agent@gmail.com';

    /**
     * Direcciones internas del sistema que no representan remitentes promocionales externos.
     *
     * @var array<int, string>
     */
    public const INTERNAL_EDITORIAL_EMAILS = [
        'editorial@sevenrockradio.com',
        'prog.sevenrockradio@gmail.com',
    ];

    /**
     * Dominios de correo técnicos, automatizados o no musicales excluidos de la
     * regla de compatibilidad histórica del bloque promocional en portada.
     *
     * @var array<int, string>
     */
    public const HISTORICAL_EXCLUDED_SENDER_DOMAINS = [
        'sevenrockradio.com',
        'wpbeginner.com',
        'archive.org',
        'spotify.com',
        'google.com',
        'heygen.com',
        'dropbox.com',
        'ivoox.com',
        'seochecklist.com',
        'muvi.com',
    ];

    /**
     * Patrones de prefijos o fragmentos en remitente que identifican envíos
     * automatizados/sistema ajenos a prensa o promoción musical.
     *
     * @var array<int, string>
     */
    public const HISTORICAL_EXCLUDED_SENDER_PATTERNS = [
        'noreply',
        'no-reply',
        'no_reply',
        'support@',
        'donations@',
    ];

    /**
     * Prefijos de asunto/título que corresponden a respuestas, erratas o solicitudes
     * internas y no a piezas editoriales publicables en portada.
     *
     * @var array<int, string>
     */
    public const HISTORICAL_EXCLUDED_TITLE_PREFIXES = [
        're:',
        'fwd:',
        'fe de erratas',
        '“fe de erratas”',
        '"fe de erratas"',
        'corrección:',
        'correccion:',
        'review request:',
        'for airplay -',
        'for your christmas playlists',
        'for your promo consideration',
    ];

    protected static function booted(): void
    {
        $bumpVersion = static function (): void {
            Cache::forever('cache.version.posts', now()->timestamp);
        };

        static::saving(static function (Post $post): void {
            if (! $post->exists || ! $post->isDirty('featured_image')) {
                return;
            }

            $originalImage = trim((string) ($post->getOriginal('featured_image') ?? ''));
            $currentImage = trim((string) ($post->featured_image ?? ''));

            if ($originalImage !== '' && $currentImage !== '' && $originalImage !== $currentImage) {
                $table = $post->getTable();
                if (Schema::hasColumn($table, 'image_focal_mode')) {
                    $post->image_focal_mode = 'auto';
                }
                if (Schema::hasColumn($table, 'image_focal_x')) {
                    $post->image_focal_x = null;
                }
                if (Schema::hasColumn($table, 'image_focal_y')) {
                    $post->image_focal_y = null;
                }
            }
        });

        static::saving(static function (Post $post): void {
            if (! Schema::hasColumn($post->getTable(), 'editorial_readiness')) {
                return;
            }
            $watched = ['title', 'excerpt', 'content', 'title_en', 'excerpt_en', 'content_en', 'featured_image', 'image_fetch_error', 'source_url'];
            if ($post->isDirty('featured_image') && trim((string) $post->featured_image) !== '' && ! $post->isDirty('image_fetch_error')) {
                $post->image_fetch_error = null;
            }
            if (! $post->exists || $post->isDirty($watched)) {
                $post->editorial_readiness = $post->computeEditorialReadiness();
            }
        });

        static::saved($bumpVersion);
        static::deleted($bumpVersion);

        static::saved(static function (Post $post): void {
            $wasPublished = filter_var($post->getOriginal('is_published'), FILTER_VALIDATE_BOOLEAN);
            $isPublishedNow = filter_var($post->is_published, FILTER_VALIDATE_BOOLEAN);

            $newlyPublished = $post->wasRecentlyCreated && $isPublishedNow;
            $updatedToPublished = ! $wasPublished && $isPublishedNow;

            if ($newlyPublished || $updatedToPublished) {
                $post->sendPublishedNotification();
            }
        });
    }

    protected $fillable = [
        'title',
        'slug',
        'user_id',
        'author',
        'excerpt',
        'content',
        'quote',
        'featured_image',
        'featured_image_path',
        'facebook_url',
        'instagram_url',
        'twitter_url',
        'youtube_url',
        'external_link_url',
        'external_link_label',
        'source_name',
        'source_url',
        'image_source',
        'image_alt',
        'image_focal_mode',
        'image_focal_x',
        'image_focal_y',
        'meta_title',
        'meta_description',
        'published_at',
        'status',
        'categories',
        'tags',
        'is_published',
        'author_email',
        'notification_sender',
        'timezone',
        'en_memoria',
        'en_memoria_nombre',
        'image_fetch_error',
        'source_subject',
        'title_en',
        'excerpt_en',
        'content_en',
        'editorial_readiness',
    ];

    protected $appends = [
        'featured_image_url',
    ];

    protected function casts(): array
    {
        return [
            'trash_snapshot'=>'array',
            'categories' => 'array',
            'tags' => 'array',
            'published_at' => 'datetime',
            'is_published' => 'bool',
            'timezone' => 'string',
            'en_memoria' => 'boolean',
            'image_focal_x' => 'integer',
            'image_focal_y' => 'integer',
            'editorial_readiness' => 'array',
        ];
    }

    public function featuredImageObjectPosition(): string
    {
        return self::resolveObjectPosition($this);
    }

    public static function resolveObjectPosition(mixed $post): string
    {
        $explicit = trim((string) data_get($post, 'image_object_position', ''));
        if ($explicit !== '' && preg_match('/^\d{1,3}%\s+\d{1,3}%$/', $explicit)) {
            return $explicit;
        }

        $mode = strtolower(trim((string) data_get($post, 'image_focal_mode', 'auto')));
        if ($mode === 'manual') {
            $x = data_get($post, 'image_focal_x');
            $y = data_get($post, 'image_focal_y');

            if (is_numeric($x) && is_numeric($y)) {
                $clampedX = max(0, min(100, (int) round((float) $x)));
                $clampedY = max(0, min(100, (int) round((float) $y)));

                return "{$clampedX}% {$clampedY}%";
            }
        }

        return self::DEFAULT_CARD_OBJECT_POSITION;
    }

    public function getContentAttribute(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                return $decoded;
            }

            return [['type' => 'raw', 'value' => $value]];
        }

        return [];
    }

    public function setContentAttribute(mixed $value): void
    {
        $blocks = WordPressContent::toRenderableBlocks($value);
        $this->attributes['content'] = json_encode($blocks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
    }

    public function getFeaturedImageAttribute(?string $value): ?string
    {
        $path = $value ?: ($this->featured_image_path ?: null);
        
        return $path ?: null;
    }

    public function setFeaturedImageAttribute(?string $value): void
    {
        try {
            $table = $this->getTable();
            if (Schema::hasColumn($table, 'featured_image_path') && ! Schema::hasColumn($table, 'featured_image')) {
                $this->attributes['featured_image_path'] = $value;
                return;
            }
        } catch (\Throwable) {
        }
        $this->attributes['featured_image'] = $value;
    }


    public function scopePublished(Builder $query): Builder
    {
        return $query->where(function ($q) {
            $q->where('is_published', true)
              ->orWhere(function ($sub) {
                  if (Schema::hasColumn($sub->getModel()->getTable(), 'status')) {
                      $sub->where('status', 'published');
                  }
              })
              ->orWhere(function ($sub) {
                  if (Schema::hasColumn($sub->getModel()->getTable(), 'status')) {
                      $sub->where('status', 'scheduled');
                  } else {
                      $sub->where('is_published', false);
                  }
                  $sub->whereNotNull('published_at')
                      ->where('published_at', '<=', now());
              });
        });
    }

    public function getIsPublishedAttribute(mixed $value): bool
    {
        if ($value !== null && $value !== '') {
            $isPublished = filter_var($value, FILTER_VALIDATE_BOOLEAN);
            if ($isPublished) {
                return true;
            }
        }

        $status = Schema::hasColumn($this->getTable(), 'status') ? $this->getAttribute('status') : null;
        if ($status === 'scheduled') {
            return (bool) ($this->getAttribute('published_at') && $this->getAttribute('published_at') <= now());
        }

        if ($status === 'published') {
            return true;
        }

        if ($status === 'draft') {
            return false;
        }

        return (bool) ($this->getAttribute('published_at') && $this->getAttribute('published_at') <= now());
    }

    public function getCleanExcerptAttribute(): string
    {
        return self::sanitizeExcerpt($this->excerpt, $this->content);
    }

    public static function sanitizeExcerpt(?string $raw, string|array|null $fallback = null, int $limit = 160): string
    {
        $text = (string) ($raw ?? '');

        $trimmed = trim($text);
        if (str_starts_with($trimmed, '{') || str_starts_with($trimmed, '[')) {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                $firstElem = reset($decoded);
                $text = data_get($decoded, 'rendered')
                    ?? data_get($decoded, 'content')
                    ?? data_get($decoded, 'text')
                    ?? data_get($decoded, '0.value')
                    ?? data_get($decoded, '0.content.html')
                    ?? (is_string($firstElem) ? $firstElem : '');
            } else {
                // JSON truncado o malformado: limpiar envoltorio inicial [" o {"
                $text = preg_replace('/^\s*[\[\{]\s*"?/', '', $trimmed) ?? $trimmed;
                $text = preg_replace('/"?\s*[\]\}]\s*$/', '', $text) ?? $text;
            }
        }

        if (trim((string) $text) === '' && ! empty($fallback)) {
            if (is_array($fallback)) {
                foreach ($fallback as $candidate) {
                    $candStr = is_string($candidate)
                        ? $candidate
                        : (is_array($candidate) ? (data_get($candidate, 'value') ?? data_get($candidate, 'content.html') ?? data_get($candidate, 'content') ?? data_get($candidate, 'text') ?? '') : (string) $candidate);
                    $decoded = html_entity_decode((string) $candStr, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    if (preg_match('/(?:<!doctype|xmlns:|urn:schemas|<head|<body|<td|<tr|<table)/i', $decoded)) {
                        continue;
                    }
                    $plainCand = trim(strip_tags($decoded));
                    if (strlen($plainCand) >= 15) {
                        $text = $plainCand;
                        break;
                    }
                }
                if (trim((string) $text) === '') {
                    $first = reset($fallback);
                    $text = is_string($first) ? $first : (is_array($first) ? (data_get($first, 'value') ?? '') : (string) $first);
                }
            } else {
                $trimmedFallback = trim((string) $fallback);
                if (str_starts_with($trimmedFallback, '{') || str_starts_with($trimmedFallback, '[')) {
                    $c = json_decode($trimmedFallback, true);
                    if (is_array($c)) {
                        $firstC = reset($c);
                        if (is_string($firstC)) {
                            $text = $firstC;
                        } elseif (is_array($firstC)) {
                            $text = data_get($firstC, 'value')
                                ?? data_get($firstC, 'content.html')
                                ?? data_get($firstC, 'content')
                                ?? data_get($firstC, 'text')
                                ?? '';
                        } else {
                            $text = (string) $firstC;
                        }
                    } else {
                        $text = $fallback;
                    }
                } else {
                    $text = $fallback;
                }
            }
        }

        $text = preg_replace('/<!--\s*\/?wp:[^>]*-->/i', ' ', (string) $text) ?? $text;
        $text = html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = strip_tags($text);

        $text = preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', function ($m) {
            return mb_chr((int) hexdec($m[1]), 'UTF-8');
        }, $text) ?? $text;

        $text = str_replace(['\r', '\n', '\t', '\/'], [' ', ' ', ' ', '/'], $text);
        $clean = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        return mb_strlen($clean) > $limit ? mb_substr($clean, 0, $limit - 3) . '...' : $clean;
    }

    public function getUrlAttribute(): string
    {
        if (! $this->published_at || ! $this->slug) {
            return '#';
        }

        return route('posts.single', [
            'year' => $this->published_at->format('Y'),
            'month' => $this->published_at->format('m'),
            'day' => $this->published_at->format('d'),
            'slug' => $this->slug,
        ]);
    }

    public function sendPublishedNotification(): void
    {
        if (! Schema::hasColumn($this->getTable(), 'author_email')) {
            return;
        }

        // Si el post proviene de la recepción automática de correos (source_subject presente),
        // no enviar notificaciones indebidas a agencias externas ni a bots.
        if (! empty($this->source_subject)) {
            \Illuminate\Support\Facades\Log::info("Notificación omitida para post ID {$this->id}: generado automáticamente desde correo externo.");
            return;
        }

        $emailString = trim((string) $this->author_email);
        if ($emailString === '') {
            return;
        }

        // Split by semicolon (;) or comma (,) and trim each email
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

            \Illuminate\Support\Facades\Mail::to($emails)->send(
                new \App\Mail\PostPublishedMail($this, $sender)
            );

            \Illuminate\Support\Facades\Log::info("Email de notificación de publicación enviado a los autores (" . implode(', ', $emails) . ") para el post ID: {$this->id}");
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error("Fallo al enviar email de notificación de publicación para post ID {$this->id}: " . $e->getMessage());
        }
    }

    public function getFeaturedImageUrlAttribute(): ?string
    {
        $path = (string) ($this->attributes['featured_image'] ?? $this->featured_image_path ?? '');

        if ($path === '') {
            return null;
        }

        if ($resolved = PublicMediaUrl::normalizePublicUrl($path)) {
            return $resolved;
        }

        return asset($path);
    }

    public function taxonomies(): BelongsToMany
    {
        return $this->belongsToMany(PostTaxonomy::class, 'post_taxonomy_post')
            ->withTimestamps();
    }

    public function reactions(): HasMany
    {
        return $this->hasMany(PostReaction::class);
    }

    public function categoryTaxonomies(): BelongsToMany
    {
        return $this->taxonomies()->where('type', PostTaxonomy::TYPE_CATEGORY);
    }

    public function tagTaxonomies(): BelongsToMany
    {
        return $this->taxonomies()->where('type', PostTaxonomy::TYPE_TAG);
    }

    /**
     * @return array<int, string>
     */
    public function categoryNames(): array
    {
        return $this->taxonomyNames(PostTaxonomy::TYPE_CATEGORY, 'categories');
    }

    /**
     * @return array<int, string>
     */
    public function tagNames(): array
    {
        return $this->taxonomyNames(PostTaxonomy::TYPE_TAG, 'tags');
    }

    /**
     * @return array<int, string>
     */
    private function taxonomyNames(string $type, string $attribute): array
    {
        if (Schema::hasTable('post_taxonomy_post')) {
            if ($this->relationLoaded('taxonomies')) {
                $names = $this->taxonomies
                    ->where('type', $type)
                    ->sortBy('name')
                    ->pluck('name')
                    ->all();
            } else {
                $names = $this->taxonomies()
                    ->where('type', $type)
                    ->orderBy('name')
                    ->pluck('name')
                    ->all();
            }

            if ($names !== []) {
                return $names;
            }
        }

        return array_values(array_filter(array_map('strval', $this->{$attribute} ?? [])));
    }

    public function incidents(): HasMany
    {
        return $this->hasMany(EditorialIncident::class);
    }

    public function sanitizedMeta(): HasOne
    {
        return $this->hasOne(EmailPostSanitizedMeta::class, 'post_id');
    }

    /**
     * Filtra publicaciones cuya procedencia verificada corresponde al agente Darth Vader
     * (remitente directo, asunto con lote [DV-*] o metadatos sanitizados de Darth Vader).
     */
    public function scopeFromDarthVader(Builder $query): Builder
    {
        $table = $this->getTable();
        $hasAuthorEmail = Schema::hasColumn($table, 'author_email');
        $hasSourceSubject = Schema::hasColumn($table, 'source_subject');
        $hasMetaTable = Schema::hasTable('email_post_sanitized_meta');

        if (! $hasAuthorEmail && ! $hasSourceSubject && ! $hasMetaTable) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $q) use ($table, $hasAuthorEmail, $hasSourceSubject, $hasMetaTable): void {
            $applied = false;

            if ($hasAuthorEmail) {
                $q->whereRaw("LOWER({$table}.author_email) = ?", [self::DARTH_VADER_EMAIL]);
                $applied = true;
            }

            if ($hasSourceSubject) {
                $method = $applied ? 'orWhere' : 'where';
                $q->{$method}("{$table}.source_subject", 'like', '[DV-%');
                $applied = true;
            }

            if ($hasMetaTable) {
                $method = $applied ? 'orWhereHas' : 'whereHas';
                $q->{$method}('sanitizedMeta', function (Builder $metaQuery): void {
                    $metaQuery->whereRaw('LOWER(sender_email) = ?', [self::DARTH_VADER_EMAIL])
                        ->orWhere('batch_id', 'like', 'DV-%');
                });
            }
        });
    }

    /**
     * Filtra publicaciones elaboradas a partir de correos promocionales externos
     * aptas para el bloque inferior de portada:
     *
     * Rama A (circuito moderno con `email_post_sanitized_meta`):
     *   - Remitente externo válido (no Darth Vader ni direcciones internas)
     *   - Lote no DV (`batch_id` nulo o distinto de `DV-*`)
     *   - `security_status = 'passed'` (publicada automáticamente tras superar
     *     comprobaciones o aprobada manualmente en bandeja editorial)
     *   - Sin embargo activo
     *
     * Rama B (compatibilidad histórica para publicaciones legítimas previas a la
     * creación de `email_post_sanitized_meta`, sin fabricar metadatos ni alterar registros):
     *   - Sin `sanitizedMeta` y con estado publicado
     *   - `author_email` externo válido, excluyendo Darth Vader, direcciones internas
     *     y remitentes técnicos/automatizados (`HISTORICAL_EXCLUDED_SENDER_DOMAINS` /
     *     `HISTORICAL_EXCLUDED_SENDER_PATTERNS`)
     *   - Excluye categorías exclusivas de Darth Vader (`Noticias Rock`, `Hoy en el Rock`)
     *   - Excluye títulos de respuesta, erratas o solicitudes internas
     *   - Conserva portada registrada para trazabilidad visual en portada
     */
    public function scopeFromApprovedPromotionalEmail(Builder $query): Builder
    {
        $table = $this->getTable();
        $hasAuthorEmail = Schema::hasColumn($table, 'author_email');
        $hasSourceSubject = Schema::hasColumn($table, 'source_subject');
        $hasMetaTable = Schema::hasTable('email_post_sanitized_meta');
        $hasFeaturedPath = Schema::hasColumn($table, 'featured_image_path');
        $hasFeaturedImage = Schema::hasColumn($table, 'featured_image');
        $excludedEmails = array_merge([self::DARTH_VADER_EMAIL], self::INTERNAL_EDITORIAL_EMAILS);

        if ($hasAuthorEmail) {
            $query->where(function (Builder $q) use ($table, $excludedEmails): void {
                $q->whereNull("{$table}.author_email")
                    ->orWhere(function (Builder $sub) use ($table, $excludedEmails): void {
                        foreach ($excludedEmails as $email) {
                            $sub->whereRaw("LOWER({$table}.author_email) != ?", [$email]);
                        }
                        $sub->whereRaw("LOWER({$table}.author_email) NOT LIKE ?", ['%@sevenrockradio.com']);
                    });
            });
        }

        if ($hasSourceSubject) {
            $query->where(function (Builder $q) use ($table): void {
                $q->whereNull("{$table}.source_subject")
                    ->orWhere("{$table}.source_subject", 'not like', '[DV-%');
            });
        }

        return $query->where(function (Builder $branch) use (
            $table,
            $hasAuthorEmail,
            $hasMetaTable,
            $hasFeaturedPath,
            $hasFeaturedImage,
            $excludedEmails
        ): void {
            // Rama A: Circuito moderno con email_post_sanitized_meta verificado/aprobado
            if ($hasMetaTable) {
                $branch->whereHas('sanitizedMeta', function (Builder $metaQuery) use ($excludedEmails): void {
                    $metaQuery->whereNotNull('sender_email')
                        ->where('sender_email', '!=', '')
                        ->where('sender_email', 'like', '%@%')
                        ->whereRaw('LOWER(sender_email) NOT LIKE ?', ['%@sevenrockradio.com']);

                    foreach ($excludedEmails as $email) {
                        $metaQuery->whereRaw('LOWER(sender_email) != ?', [$email]);
                    }

                    $metaQuery->where(function (Builder $batchQuery): void {
                        $batchQuery->whereNull('batch_id')
                            ->orWhere('batch_id', 'not like', 'DV-%');
                    });

                    $metaQuery->where('security_status', 'passed')
                        ->where(function (Builder $embargoQuery): void {
                            $embargoQuery->whereNull('is_embargo_active')
                                ->orWhere('is_embargo_active', false)
                                ->orWhere(function (Builder $released): void {
                                    $released->whereNotNull('embargo_until')
                                        ->where('embargo_until', '<=', now());
                                });
                        });
                });
            }

            // Rama B: Compatibilidad histórica legítima (registros antiguos sin sanitizedMeta)
            if ($hasAuthorEmail) {
                $method = $hasMetaTable ? 'orWhere' : 'where';
                $branch->{$method}(function (Builder $legacy) use (
                    $table,
                    $hasMetaTable,
                    $hasFeaturedPath,
                    $hasFeaturedImage,
                    $excludedEmails
                ): void {
                    if ($hasMetaTable) {
                        $legacy->whereDoesntHave('sanitizedMeta');
                    }

                    $legacy->whereNotNull("{$table}.author_email")
                        ->where("{$table}.author_email", '!=', '')
                        ->where("{$table}.author_email", 'like', '%@%');

                    foreach ($excludedEmails as $email) {
                        $legacy->whereRaw("LOWER({$table}.author_email) != ?", [$email]);
                    }

                    foreach (self::HISTORICAL_EXCLUDED_SENDER_DOMAINS as $domain) {
                        $legacy->whereRaw("LOWER({$table}.author_email) NOT LIKE ?", ["%@{$domain}"])
                            ->whereRaw("LOWER({$table}.author_email) NOT LIKE ?", ["%.{$domain}"]);
                    }

                    foreach (self::HISTORICAL_EXCLUDED_SENDER_PATTERNS as $pattern) {
                        $legacy->whereRaw("LOWER({$table}.author_email) NOT LIKE ?", ["%{$pattern}%"]);
                    }

                    // La procedencia (remitente externo promocional ≠ Darth Vader) decide el bloque;
                    // aquí únicamente se excluyen efemérides («Hoy en el Rock»).
                    $legacy->where(function (Builder $catQuery) use ($table): void {
                        $catQuery->whereNull("{$table}.categories")
                            ->orWhere("{$table}.categories", 'not like', '%Hoy en el Rock%');
                    });

                    foreach (self::HISTORICAL_EXCLUDED_TITLE_PREFIXES as $prefix) {
                        $legacy->whereRaw("LOWER(TRIM({$table}.title)) NOT LIKE ?", [$prefix . '%']);
                    }

                    if ($hasFeaturedPath || $hasFeaturedImage) {
                        $legacy->where(function (Builder $imgQuery) use ($table, $hasFeaturedPath, $hasFeaturedImage): void {
                            if ($hasFeaturedPath && $hasFeaturedImage) {
                                $imgQuery->where(function (Builder $a) use ($table): void {
                                    $a->whereNotNull("{$table}.featured_image_path")->where("{$table}.featured_image_path", '!=', '');
                                })->orWhere(function (Builder $b) use ($table): void {
                                    $b->whereNotNull("{$table}.featured_image")->where("{$table}.featured_image", '!=', '');
                                });
                            } elseif ($hasFeaturedPath) {
                                $imgQuery->whereNotNull("{$table}.featured_image_path")->where("{$table}.featured_image_path", '!=', '');
                            } else {
                                $imgQuery->whereNotNull("{$table}.featured_image")->where("{$table}.featured_image", '!=', '');
                            }
                        });
                    }
                });
            }
        });
    }

    /**
     * Genera una clave normalizada de historia para detectar noticias equivalentes
     * entre bloques aunque difieran en puntuación, prefijos de lote o acentos.
     */
    public static function normalizedStoryKey(self $post): string
    {
        $rawTitle = trim((string) $post->title);
        $rawTitle = preg_replace('/^\[DV-[^\]]+\]\s*/i', '', $rawTitle) ?? $rawTitle;
        $ascii = \Illuminate\Support\Str::lower(\Illuminate\Support\Str::ascii($rawTitle));
        $clean = preg_replace('/[^a-z0-9]+/', ' ', $ascii) ?? '';
        $clean = trim(preg_replace('/\s+/', ' ', $clean) ?? '');

        if ($clean !== '') {
            return $clean;
        }

        return \Illuminate\Support\Str::lower(trim((string) $post->slug));
    }

    /**
     * Determina de forma fehaciente si este post procede de la ingesta editorial de correo.
     */
    public function isFromEmailPipeline(): bool
    {
        return !empty($this->source_subject)
            || ($this->relationLoaded('sanitizedMeta') ? $this->sanitizedMeta !== null : $this->sanitizedMeta()->exists());
    }

    /**
     * Obtiene las fuentes que aún no han sido aprobadas editorialmente.
     *
     * @return array<int, string>
     */
    public function getPendingSources(): array
    {
        return app(\App\Services\EmailSafetyValidator::class)->getPendingUnapprovedSources($this);
    }

    /**
     * Comprueba si el post tiene fuentes pendientes de aprobación.
     */
    public function hasPendingSources(): bool
    {
        return ! empty($this->getPendingSources());
    }

    public function pressMaterialLinks(): \Illuminate\Database\Eloquent\Relations\MorphMany
    {
        return $this->morphMany(PressMaterialLink::class, 'linkable');
    }


    public static function plainTextFromContent(mixed $value): string
    {
        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed !== '' && (str_starts_with($trimmed, '[') || str_starts_with($trimmed, '{'))) {
                $decoded = json_decode($trimmed, true);
                if (is_array($decoded)) {
                    $value = $decoded;
                }
            }
        }
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $block) {
                if (is_string($block)) {
                    $parts[] = strip_tags($block);
                } elseif (is_array($block)) {
                    $parts[] = strip_tags((string) ($block['text'] ?? $block['html'] ?? $block['content'] ?? ''));
                }
            }
            return trim(implode("\n\n", array_filter($parts, static fn (string $p): bool => trim($p) !== '')));
        }
        return trim(strip_tags((string) $value));
    }

    public function hasSpanishContent(): bool
    {
        return trim(self::plainTextFromContent($this->content ?? '')) !== '' && trim((string) $this->title) !== '';
    }

    public function hasEnglishContent(): bool
    {
        return trim(self::plainTextFromContent($this->content_en ?? '')) !== '' && trim((string) $this->title_en) !== '';
    }

    public function hasBilingualContent(): bool
    {
        return $this->hasSpanishContent() && $this->hasEnglishContent();
    }

    public function publicExcerptEs(int $limit = 160): string
    {
        return self::sanitizeExcerpt((string) ($this->excerpt ?? ''), self::plainTextFromContent($this->content ?? ''), $limit);
    }

    public function computeEditorialReadiness(?EmailPostSanitizedMeta $meta = null, ?ExternalNewsIngestion $ingestion = null): array
    {
        $meta ??= $this->relationLoaded('sanitizedMeta') ? $this->sanitizedMeta : $this->sanitizedMeta()->first();
        $ingestion ??= $this->exists ? ExternalNewsIngestion::query()->where('post_id', $this->id)->latest('id')->first() : null;

        $esOk = $this->hasSpanishContent();
        $enOk = $this->hasEnglishContent();

        $sourceUrl = trim((string) ($this->source_url ?? ''));
        $sourceHost = strtolower((string) parse_url($sourceUrl, PHP_URL_HOST));
        $badSource = $sourceUrl !== '' && (
            in_array($sourceHost, ['www.w3.org', 'w3.org', 'schema.org', 'purl.org'], true)
            || preg_match('#(drive\.google\.com|dropbox\.com|wetransfer\.com|we\.tl|soundcloud\.com/.+/s-)#i', $sourceUrl)
        );
        $linksOk = ! $badSource;

        $coverOk = trim((string) ($this->featured_image ?? '')) !== '' && trim((string) ($this->image_fetch_error ?? '')) === '';

        $embargoActive = (bool) ($meta?->is_embargo_active ?? false);
        $incidentReason = trim((string) ($meta?->incident_reason ?? ''));
        $factsOk = ! $embargoActive && $incidentReason === '';

        $dupMatch = $ingestion?->duplicate_of_id !== null
            ? ['type' => 'ingestion', 'id' => (int) $ingestion->duplicate_of_id, 'reason' => "Posible duplicado de ingesta #{$ingestion->duplicate_of_id}."]
            : $this->findPublishedDuplicate($meta);
        $dupOk = $dupMatch === null;
        $dupReason = $dupMatch['reason'] ?? 'OK';

        $blocking = [];
        if (! $esOk) {
            $blocking[] = 'Falta texto editorial completo en espaÃ±ol.';
        }
        if (! $enOk) {
            $blocking[] = 'Falta versiÃ³n editorial completa en inglÃ©s.';
        }
        if (! $factsOk) {
            $blocking[] = $embargoActive ? 'Embargo editorial activo.' : $incidentReason;
        }
        if (! $coverOk) {
            $blocking[] = trim((string) ($this->image_fetch_error ?? '')) ?: 'Falta portada asignada.';
        }
        if (! $linksOk) {
            $blocking[] = "Fuente pÃºblica no vÃ¡lida o privada ({$sourceUrl}).";
        }
        if (! $dupOk) {
            $blocking[] = $dupReason;
        }

        $inventory = $meta?->media_inventory;
        $privateCount = is_array($inventory) ? count($inventory['items'] ?? $inventory) : 0;

        return [
            'section'           => $this->author_email === self::DARTH_VADER_EMAIL ? 'dv' : 'press',
            'es'                => ['ok' => $esOk, 'reason' => $esOk ? 'OK' : 'Incompleto'],
            'en'                => ['ok' => $enOk, 'reason' => $enOk ? 'OK' : 'Falta traducciÃ³n editorial'],
            'facts_dates'       => ['ok' => $factsOk, 'reason' => $factsOk ? 'OK' : ($embargoActive ? 'Embargo activo' : $incidentReason)],
            'cover'             => ['ok' => $coverOk, 'reason' => $coverOk ? 'OK' : (trim((string) ($this->image_fetch_error ?? '')) ?: 'Sin portada')],
            'links'             => ['ok' => $linksOk, 'reason' => $linksOk ? 'OK' : 'Enlace invÃ¡lido o privado'],
            'duplicates'        => ['ok' => $dupOk, 'reason' => $dupOk ? 'OK' : $dupReason, 'match' => $dupMatch],
            'linked_drafts'     => $this->findLinkedDrafts($meta),
            'private_materials' => ['count' => $privateCount],
            'ready_to_publish'  => $blocking === [],
            'blocking_reasons'  => $blocking,
        ];
    }

    /**
     * Comprueba si un borrador coincide con un Nuevo lanzamiento o noticia ya publicada,
     * exigiendo coincidencia de artista y de lanzamiento/título para no confundir noticias distintas del mismo artista.
     *
     * @return array{type: string, id: int, reason: string}|null
     */
    public function findPublishedDuplicate(?EmailPostSanitizedMeta $meta = null): ?array
    {
        if ($this->is_published || $this->status === 'published') {
            return null;
        }

        $artistRaw = trim((string) ($meta?->artist_name ?? ''));
        $artistNorm = \Illuminate\Support\Str::slug($artistRaw, ' ');
        $titleNorm = \Illuminate\Support\Str::slug((string) $this->title, ' ');
        $subjectNorm = \Illuminate\Support\Str::slug((string) ($this->source_subject ?? ''), ' ');
        $combinedTitle = trim($titleNorm . ' ' . $subjectNorm);
        $sourceUrl = trim((string) ($this->source_url ?? ''));

        if (\Illuminate\Support\Facades\Schema::hasTable('new_releases')) {
            $cols = array_values(array_intersect(
                ['id', 'artist_name', 'title', 'spotify_url', 'youtube_url', 'official_url', 'is_active'],
                \Illuminate\Support\Facades\Schema::getColumnListing('new_releases')
            ));
            $releases = NewRelease::query()
                ->publiclyAccessible()
                ->get($cols);

            $urlFallback = null;
            foreach ($releases as $rel) {
                $relArtist = \Illuminate\Support\Str::slug((string) ($rel->artist_name ?? ''), ' ');
                $relTitle = \Illuminate\Support\Str::slug((string) ($rel->title ?? ''), ' ');
                $artistMatches = $relArtist !== '' && (
                    ($artistNorm !== '' && ($artistNorm === $relArtist || str_contains($artistNorm, $relArtist) || str_contains($relArtist, $artistNorm)))
                    || str_contains($combinedTitle, $relArtist)
                );
                $titleMatches = mb_strlen($relTitle) >= 5 && str_contains($combinedTitle, $relTitle);

                if ($artistMatches && $titleMatches) {
                    return [
                        'type'   => 'new_release',
                        'id'     => (int) $rel->id,
                        'reason' => "Coincide con Nuevo lanzamiento #{$rel->id} ({$rel->artist_name} - {$rel->title}).",
                    ];
                }

                $sameUrl = $sourceUrl !== '' && in_array($sourceUrl, array_filter([
                    $rel->spotify_url ?? null,
                    $rel->youtube_url ?? null,
                    $rel->official_url ?? null,
                ]), true);
                if ($sameUrl && $urlFallback === null && ($artistNorm === '' || $relArtist === '' || $artistMatches)) {
                    $urlFallback = [
                        'type'   => 'new_release',
                        'id'     => (int) $rel->id,
                        'reason' => "Coincide con Nuevo lanzamiento #{$rel->id} ({$rel->artist_name} - {$rel->title}).",
                    ];
                }
            }
            if ($urlFallback !== null) {
                return $urlFallback;
            }
        }

        if ($this->exists && $titleNorm !== '' && mb_strlen($titleNorm) >= 12) {
            $dupPost = self::query()
                ->where('id', '!=', $this->id)
                ->where('is_published', true)
                ->where('status', 'published')
                ->where(function ($q) use ($sourceUrl) {
                    if ($sourceUrl !== '') {
                        $q->where('source_url', $sourceUrl);
                    } else {
                        $q->whereRaw('1 = 0');
                    }
                })
                ->first(['id', 'title']);

            if ($dupPost) {
                return [
                    'type'   => 'post',
                    'id'     => (int) $dupPost->id,
                    'reason' => "Coincide con noticia ya publicada #{$dupPost->id} ({$dupPost->title}).",
                ];
            }
        }

        return null;
    }

    /**
     * Vincula borradores coincidentes (p. ej. NewRelease en pending_review u otro Post en borrador)
     * para coordinar una pieza principal sin presentarlos como ya publicados.
     *
     * @return array<int, array{type: string, id: int, label: string}>
     */
    public function findLinkedDrafts(?EmailPostSanitizedMeta $meta = null): array
    {
        if ($this->is_published || $this->status === 'published') {
            return [];
        }

        $linked = [];
        $artistNorm = \Illuminate\Support\Str::slug((string) ($meta?->artist_name ?? ''), ' ');
        $titleNorm = \Illuminate\Support\Str::slug((string) $this->title, ' ');
        $subjectNorm = \Illuminate\Support\Str::slug((string) ($this->source_subject ?? ''), ' ');
        $combinedTitle = trim($titleNorm . ' ' . $subjectNorm);

        if (\Illuminate\Support\Facades\Schema::hasTable('new_releases')) {
            $nonPublicIds = NewRelease::query()
                ->whereNotIn('id', NewRelease::query()->publiclyAccessible()->select('id'))
                ->get(['id', 'artist_name', 'title', 'review_status']);

            foreach ($nonPublicIds as $rel) {
                $relArtist = \Illuminate\Support\Str::slug((string) ($rel->artist_name ?? ''), ' ');
                $relTitle = \Illuminate\Support\Str::slug((string) ($rel->title ?? ''), ' ');
                $artistMatches = $relArtist !== '' && (
                    ($artistNorm !== '' && ($artistNorm === $relArtist || str_contains($artistNorm, $relArtist) || str_contains($relArtist, $artistNorm)))
                    || str_contains($combinedTitle, $relArtist)
                );
                $titleMatches = mb_strlen($relTitle) >= 5 && str_contains($combinedTitle, $relTitle);

                if ($artistMatches && $titleMatches) {
                    $linked[] = [
                        'type'  => 'new_release_draft',
                        'id'    => (int) $rel->id,
                        'label' => "Borrador coincidente NewRelease #{$rel->id} ({$rel->artist_name} - {$rel->title}, estado=" . ($rel->review_status ?? 'pendiente') . ').',
                    ];
                }
            }
        }

        return $linked;
    }
}
