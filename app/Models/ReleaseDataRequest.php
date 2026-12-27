<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReleaseDataRequest extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_SENDING = 'sending';
    public const STATUS_SENT = 'sent';
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_REPLIED = 'replied';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CANCELLED = 'cancelled';

    /** @var array<int, string> */
    public const CONFIRMABLE_FIELDS = [
        'release_type',
        'released_at',
        'cover_permission_credit',
        'official_url',
        'spotify_url',
        'youtube_url',
        'cover_image',
        'audio_path',
    ];

    /** @var array<string, string> */
    public const FIELD_LABELS = [
        'cover_image' => 'Portada oficial del lanzamiento (JPG, PNG o WebP)',
        'cover_permission_credit' => 'Permiso de difusión o crédito de portada',
        'released_at' => 'Fecha de lanzamiento musical',
        'release_type' => 'Tipo de lanzamiento (Single, EP o Álbum)',
        'listening_links' => 'Enlace oficial o de escucha (Spotify, YouTube o web oficial)',
        'official_url' => 'Enlace oficial del lanzamiento',
        'spotify_url' => 'Enlace directo de Spotify',
        'youtube_url' => 'Enlace directo de YouTube',
        'audio_path' => 'Archivo de audio (solo MP3)',
    ];

    protected $fillable = [
        'new_release_id',
        'token_hash',
        'request_code',
        'recipient_email',
        'requested_fields',
        'snapshot_at_request',
        'status',
        'sent_message_id',
        'sent_at',
        'expires_at',
        'responded_at',
        'response_channel',
        'last_submission_hash',
        'submissions_count',
        'received_payload',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'new_release_id' => 'integer',
            'requested_fields' => 'array',
            'snapshot_at_request' => 'array',
            'sent_at' => 'datetime',
            'expires_at' => 'datetime',
            'responded_at' => 'datetime',
            'submissions_count' => 'integer',
            'received_payload' => 'array',
            'created_by' => 'integer',
        ];
    }

    public function newRelease(): BelongsTo
    {
        return $this->belongsTo(NewRelease::class, 'new_release_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    public function isClosed(): bool
    {
        return $this->isCancelled() || $this->isExpired();
    }

    public static function hashToken(string $plainToken): string
    {
        return hash('sha256', trim($plainToken));
    }

    /**
     * @return array<int, string>
     */
    public function requestedFieldLabels(): array
    {
        $labels = [];
        foreach ((array) $this->requested_fields as $field) {
            $labels[] = self::FIELD_LABELS[$field] ?? (string) $field;
        }

        return $labels;
    }
}

