<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProducerTelegramNotification extends Model
{
    public const EVENT_DELIVERY_RECEIVED = 'delivery_received';
    public const EVENT_FINAL_AUDIO_READY = 'final_audio_ready';
    public const EVENT_EPISODE_PUBLISHED = 'episode_published';
    public const EVENT_RADIOBOSS_INCLUDED = 'radioboss_included';

    public const STATUS_SENDING = 'sending';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';
    public const STATUS_REQUIRES_REVIEW = 'requires_review';

    protected $table = 'producer_telegram_notifications';

    protected $fillable = [
        'radio_program_id',
        'user_id',
        'event_type',
        'public_url',
        'status',
        'attempts',
        'telegram_message_id',
        'error_message',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'sent_at'  => 'datetime',
        ];
    }

    public function episode(): BelongsTo
    {
        return $this->belongsTo(RadioProgram::class, 'radio_program_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

