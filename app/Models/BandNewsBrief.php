<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class BandNewsBrief extends Model
{
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_HELD = 'held';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_PROMOTED = 'promoted';

    public const LABEL_LISTEN = 'Escuchar';
    public const LABEL_VIDEO = 'Ver vídeo';
    public const LABEL_READ = 'Leer';

    protected $table = 'band_news_briefs';

    protected $fillable = [
        'slug',
        'artist_name',
        'headline',
        'link_url',
        'link_label',
        'thumbnail_url',
        'status',
        'published_at',
        'expires_at',
        'promoted_post_id',
        'source_mailbox',
        'sender_email',
        'source_name',
        'contact_name',
        'source_message_id',
        'entity_event_key',
        'block_reason',
        'required_action',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'published_at' => 'datetime',
            'expires_at'   => 'datetime',
            'meta'         => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $brief): void {
            if (empty($brief->slug)) {
                $base = Str::slug($brief->artist_name . '-' . Str::limit($brief->headline, 60, ''));
                $base = $base !== '' ? $base : 'novedad-banda';
                $slug = $base;
                $counter = 1;
                while (self::query()->where('slug', $slug)->exists()) {
                    $slug = $base . '-' . $counter++;
                }
                $brief->slug = $slug;
            }
        });
    }

    public function scopeVisibleOnHome(Builder $query): Builder
    {
        $now = now();

        return $query->where('status', self::STATUS_PUBLISHED)
            ->whereNull('promoted_post_id')
            ->where(function (Builder $q) use ($now): void {
                $q->whereNull('published_at')->orWhere('published_at', '<=', $now);
            })
            ->where(function (Builder $q) use ($now): void {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', $now);
            });
    }

    /**
     * Sincroniza la caducidad de los avisos vencidos conservando trazabilidad en DB.
     */
    public static function expireElapsed(): int
    {
        return self::query()
            ->where('status', self::STATUS_PUBLISHED)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->update(['status' => self::STATUS_EXPIRED]);
    }

    public function promotedPost(): BelongsTo
    {
        return $this->belongsTo(Post::class, 'promoted_post_id');
    }

    public function ingestions(): HasMany
    {
        return $this->hasMany(ExternalNewsIngestion::class, 'band_news_brief_id');
    }

    public function getPublicUrlAttribute(): string
    {
        return route('band-news-briefs.show', ['slug' => $this->slug]);
    }

    public function isPubliclyVisible(): bool
    {
        if ($this->status !== self::STATUS_PUBLISHED || $this->promoted_post_id !== null) {
            return false;
        }
        if ($this->published_at !== null && $this->published_at->isFuture()) {
            return false;
        }
        if ($this->expires_at !== null && $this->expires_at->isPast()) {
            return false;
        }

        return true;
    }
}

