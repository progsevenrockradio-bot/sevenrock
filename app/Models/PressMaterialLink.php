<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Str;

class PressMaterialLink extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_DOWNLOADED_VERIFIED = 'downloaded_verified';
    public const STATUS_AUTH_OR_PASSWORD_REQUIRED = 'auth_or_password_required';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_TEMPORARY_FAILURE = 'temporary_failure';
    public const STATUS_INTEGRATION_PENDING = 'integration_pending';
    public const STATUS_REJECTED_FORMAT_OR_SIZE = 'rejected_format_or_size';

    public const CAPABILITY_AUTO_DOWNLOAD = 'auto_download';
    public const CAPABILITY_MANUAL_OR_AUTH = 'manual_or_auth_required';
    public const CAPABILITY_REVIEW_UNKNOWN = 'review_unknown';

    public const RESOURCE_FILE = 'file';
    public const RESOURCE_FOLDER = 'folder';
    public const RESOURCE_PRESS_PORTAL = 'press_portal';
    public const RESOURCE_UNKNOWN = 'unknown';

    protected $fillable = [
        'linkable_type',
        'linkable_id',
        'url_hash',
        'encrypted_url',
        'redacted_url',
        'host',
        'provider',
        'provider_capability',
        'resource_kind',
        'link_label',
        'has_sensitive_token',
        'status',
        'attempts',
        'max_attempts',
        'next_retry_at',
        'expires_at',
        'last_attempt_at',
        'downloaded_at',
        'last_http_status',
        'last_result_reason',
        'storage_disk',
        'storage_path',
        'original_filename',
        'detected_mime',
        'file_size_bytes',
        'file_sha256',
        'source_mailbox',
        'source_message_id',
        'seen_mailboxes',
        'seen_count',
        'first_seen_at',
        'last_seen_at',
        'requires_manual_selection',
        'folder_inventory',
        'telegram_notified_status',
        'telegram_notified_at',
        'metadata',
    ];

    protected $hidden = [
        'encrypted_url',
    ];

    protected function casts(): array
    {
        return [
            'encrypted_url' => 'encrypted',
            'has_sensitive_token' => 'boolean',
            'attempts' => 'integer',
            'max_attempts' => 'integer',
            'last_http_status' => 'integer',
            'file_size_bytes' => 'integer',
            'seen_mailboxes' => 'array',
            'seen_count' => 'integer',
            'requires_manual_selection' => 'boolean',
            'folder_inventory' => 'array',
            'metadata' => 'array',
            'next_retry_at' => 'datetime',
            'expires_at' => 'datetime',
            'last_attempt_at' => 'datetime',
            'downloaded_at' => 'datetime',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'telegram_notified_at' => 'datetime',
        ];
    }

    public function linkable(): MorphTo
    {
        return $this->morphTo();
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING => $this->requires_manual_selection
                ? 'Pendiente (selección manual)'
                : 'Pendiente',
            self::STATUS_DOWNLOADED_VERIFIED => 'Descargado y comprobado',
            self::STATUS_AUTH_OR_PASSWORD_REQUIRED => 'Requiere permiso o contraseña',
            self::STATUS_EXPIRED => 'Caducado',
            self::STATUS_TEMPORARY_FAILURE => 'Fallo temporal con próximo reintento',
            self::STATUS_INTEGRATION_PENDING => 'Servicio pendiente de integración',
            self::STATUS_REJECTED_FORMAT_OR_SIZE => 'Archivo rechazado por formato o tamaño',
            default => ucfirst(str_replace('_', ' ', (string) $this->status)),
        };
    }

    public function statusBadgeClasses(): string
    {
        return match ($this->status) {
            self::STATUS_DOWNLOADED_VERIFIED => 'border-success/30 bg-success/10 text-success',
            self::STATUS_AUTH_OR_PASSWORD_REQUIRED,
            self::STATUS_TEMPORARY_FAILURE,
            self::STATUS_INTEGRATION_PENDING => 'border-warning/30 bg-warning/10 text-warning',
            self::STATUS_EXPIRED,
            self::STATUS_REJECTED_FORMAT_OR_SIZE => 'border-error/30 bg-error/10 text-error',
            default => $this->requires_manual_selection
                ? 'border-warning/30 bg-warning/10 text-warning'
                : 'border-info/30 bg-info/10 text-info',
        };
    }

    public function capabilityLabel(): string
    {
        return match ($this->provider_capability) {
            self::CAPABILITY_AUTO_DOWNLOAD => 'Descarga automática implementada',
            self::CAPABILITY_MANUAL_OR_AUTH => 'Reconocido (intervención/autorización manual)',
            self::CAPABILITY_REVIEW_UNKNOWN => 'Servicio desconocido (revisión manual)',
            default => (string) $this->provider_capability,
        };
    }

    public function humanFileSize(): ?string
    {
        $bytes = $this->file_size_bytes;
        if ($bytes === null || $bytes <= 0) {
            return null;
        }

        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        if ($bytes < 1048576) {
            return number_format($bytes / 1024, 1) . ' KB';
        }

        return number_format($bytes / 1048576, 2) . ' MB';
    }

    public function isAttentionRequired(): bool
    {
        if (in_array($this->status, [
            self::STATUS_AUTH_OR_PASSWORD_REQUIRED,
            self::STATUS_EXPIRED,
            self::STATUS_INTEGRATION_PENDING,
            self::STATUS_REJECTED_FORMAT_OR_SIZE,
        ], true)) {
            return true;
        }

        if ($this->status === self::STATUS_PENDING && $this->requires_manual_selection) {
            return true;
        }

        return $this->status === self::STATUS_TEMPORARY_FAILURE
            && $this->attempts >= $this->max_attempts;
    }

    public function attentionNotificationKey(): string
    {
        if ($this->status === self::STATUS_PENDING && $this->requires_manual_selection) {
            return 'pending:manual_selection';
        }

        return (string) $this->status;
    }

    public function isEligibleForDownloadAttempt(): bool
    {
        if ($this->provider_capability !== self::CAPABILITY_AUTO_DOWNLOAD) {
            return false;
        }

        if ($this->requires_manual_selection) {
            return false;
        }

        if (! in_array($this->status, [self::STATUS_PENDING, self::STATUS_TEMPORARY_FAILURE], true)) {
            return false;
        }

        if ($this->attempts >= $this->max_attempts) {
            return false;
        }

        if ($this->next_retry_at !== null && $this->next_retry_at->isFuture()) {
            return false;
        }

        return true;
    }

    public function deliveryTitle(): string
    {
        $target = $this->linkable;
        if ($target instanceof NewRelease) {
            return trim($target->artist_name . ' — ' . $target->title);
        }
        if ($target instanceof Post) {
            return trim((string) ($target->title ?: 'Noticia #' . $target->id));
        }
        if ($target instanceof ExternalNewsIngestion) {
            return trim((string) ($target->subject ?: 'Ingesta #' . $target->id));
        }

        return Str::limit(class_basename((string) $this->linkable_type) . ' #' . $this->linkable_id, 140);
    }

    public function adminDeliveryUrl(): string
    {
        $target = $this->linkable;
        if ($target instanceof NewRelease) {
            return route('admin.new-releases.edit', $target);
        }
        if ($target instanceof Post) {
            return route('admin.editorial.index', ['tab' => $target->status === 'published' ? 'published' : 'review', 'search' => $target->title]);
        }

        return route('admin.press-materials.index', ['provider' => $this->provider]);
    }
}
