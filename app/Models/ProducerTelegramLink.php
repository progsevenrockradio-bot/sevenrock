<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProducerTelegramLink extends Model
{
    protected $table = 'producer_telegram_links';

    protected $fillable = [
        'user_id',
        'telegram_chat_id',
        'telegram_username',
        'notifications_enabled',
        'linked_at',
        'unlinked_at',
    ];

    protected function casts(): array
    {
        return [
            'notifications_enabled' => 'boolean',
            'linked_at'             => 'datetime',
            'unlinked_at'           => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isLinked(): bool
    {
        return ! empty($this->telegram_chat_id) && $this->linked_at !== null && $this->unlinked_at === null;
    }

    public function canReceiveNotifications(): bool
    {
        return $this->isLinked() && (bool) $this->notifications_enabled;
    }
}

