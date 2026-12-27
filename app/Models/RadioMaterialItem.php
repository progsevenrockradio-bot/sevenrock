<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RadioMaterialItem extends Model
{
    public const STATUS_MP3_AVAILABLE = 'mp3_available';
    public const STATUS_FOLDER_PENDING = 'folder_pending';
    public const STATUS_LISTENING_LINK = 'listening_link';
    public const STATUS_EXPIRED_LINK = 'expired_link';
    public const STATUS_INSUFFICIENT = 'insufficient_material';

    public const SCOPE_INBOX_ARCHIVE = 'inbox_archive';
    public const SCOPE_SPAM_TRASH = 'spam_trash';

    protected $fillable = [
        'dedupe_key',
        'artist_name',
        'release_title',
        'subject',
        'sender_email',
        'reply_to_email',
        'verified_contact_email',
        'is_technical_sender',
        'received_at',
        'primary_mailbox',
        'primary_message_id',
        'mailboxes',
        'source_references',
        'folder_scope',
        'material_status',
        'file_format',
        'file_duration_seconds',
        'file_size_bytes',
        'file_storage_disk',
        'file_storage_path',
        'broadcast_permission',
        'public_links',
        'press_links',
        'attached_images_count',
        'linked_images_count',
        'post_id',
        'new_release_id',
        'ingestion_id',
        'selected_for_radio',
        'radio_broadcast_at',
        'selection_notice_status',
        'selection_notice_sent_at',
        'selection_notice_recipient',
        'missing_request_status',
        'missing_request_type',
        'missing_request_sent_at',
        'missing_request_message_id',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'is_technical_sender'      => 'boolean',
            'received_at'              => 'datetime',
            'mailboxes'                => 'array',
            'source_references'        => 'array',
            'public_links'             => 'array',
            'press_links'              => 'array',
            'selected_for_radio'       => 'boolean',
            'radio_broadcast_at'       => 'datetime',
            'selection_notice_sent_at' => 'datetime',
            'missing_request_sent_at'  => 'datetime',
        ];
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class, 'post_id');
    }

    public function ingestion(): BelongsTo
    {
        return $this->belongsTo(ExternalNewsIngestion::class, 'ingestion_id');
    }
}