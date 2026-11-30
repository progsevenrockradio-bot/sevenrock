<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Support\PublicMediaUrl;
use App\Support\YouTubeUrl;
use Illuminate\Database\Eloquent\Model;

class Video extends Model
{
    use Auditable;

    public const DEFAULT_THUMBNAIL_OBJECT_POSITION = '50% 10%';

    protected static function booted(): void
    {
        $bumpVersion = static function (): void {
            \Illuminate\Support\Facades\Cache::forever('cache.version.videos', now()->timestamp);
        };

        static::saved($bumpVersion);
        static::deleted($bumpVersion);
    }

    protected $fillable = [
        'title',
        'slug',
        'image',
        'image_focal_mode',
        'image_focal_x',
        'image_focal_y',
        'youtube_url',
        'summary',
        'is_featured',
        'is_manual',
        'source_type',
        'source_id',
        'featured_at',
    ];

    protected $casts = [
        'is_featured' => 'boolean',
        'is_manual' => 'boolean',
        'featured_at' => 'datetime',
        'image_focal_x' => 'integer',
        'image_focal_y' => 'integer',
    ];

    public function thumbnailObjectPosition(): string
    {
        return self::resolveObjectPosition($this);
    }

    public static function resolveObjectPosition(mixed $video): string
    {
        $mode = strtolower(trim((string) data_get($video, 'image_focal_mode', 'auto')));
        if ($mode === 'manual') {
            $x = data_get($video, 'image_focal_x');
            $y = data_get($video, 'image_focal_y');

            if (is_numeric($x) && is_numeric($y)) {
                $clampedX = max(0, min(100, (int) round((float) $x)));
                $clampedY = max(0, min(100, (int) round((float) $y)));

                return "{$clampedX}% {$clampedY}%";
            }
        }

        return self::DEFAULT_THUMBNAIL_OBJECT_POSITION;
    }

    public function resolvedThumbnailUrl(?string $fallbackImage = null): ?string
    {
        $raw = trim((string) ($this->image ?? ''));
        if ($raw !== '') {
            return PublicMediaUrl::normalizePublicUrl($raw) ?: PublicMediaUrl::normalize($raw) ?: asset($raw);
        }

        $ytThumb = YouTubeUrl::thumbnailUrl($this->youtube_url, 'hqdefault');
        if ($ytThumb !== null) {
            return $ytThumb;
        }

        $fallback = trim((string) ($fallbackImage ?? ''));
        if ($fallback !== '') {
            return PublicMediaUrl::normalizePublicUrl($fallback) ?: $fallback;
        }

        return asset('assets/lucille/man-597179_1920.jpg');
    }

    public function getImageUrlAttribute(): string
    {
        return $this->resolvedThumbnailUrl() ?? '';
    }
}
