<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExternalNewsIngestion extends Model
{
    protected $table = 'external_news_ingestions';

    protected $fillable = [
        'mailbox',
        'message_id',
        'raw_message_id',
        'received_at',
        'declared_at',
        'is_seen_in_mailbox',
        'sender_email',
        'sender_name',
        'sender_type',
        'sender_source_id',
        'subject',
        'normalized_content_hash',
        'canonical_url_hash',
        'entity_event_key',
        'classification',
        'result_status',
        'post_id',
        'band_news_brief_id',
        'duplicate_of_id',
        'incident_id',
        'block_reason',
        'required_action',
        'details',
    ];

    protected function casts(): array
    {
        return [
            'received_at'        => 'datetime',
            'declared_at'        => 'datetime',
            'is_seen_in_mailbox' => 'boolean',
            'details'            => 'array',
        ];
    }

    public function senderSource(): BelongsTo
    {
        return $this->belongsTo(EmailSenderSource::class, 'sender_source_id');
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class, 'post_id');
    }

    public function bandNewsBrief(): BelongsTo
    {
        return $this->belongsTo(BandNewsBrief::class, 'band_news_brief_id');
    }

    public function duplicateOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'duplicate_of_id');
    }

    public function incident(): BelongsTo
    {
        return $this->belongsTo(EditorialIncident::class, 'incident_id');
    }

    public function pressMaterialLinks(): \Illuminate\Database\Eloquent\Relations\MorphMany
    {
        return $this->morphMany(PressMaterialLink::class, 'linkable');
    }
}
