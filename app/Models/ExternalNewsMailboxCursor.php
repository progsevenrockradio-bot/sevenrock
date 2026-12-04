<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExternalNewsMailboxCursor extends Model
{
    protected $table = 'external_news_mailbox_cursors';

    protected $fillable = [
        'mailbox',
        'last_uid',
        'uid_validity',
        'last_internal_date',
        'last_polled_at',
    ];

    protected function casts(): array
    {
        return [
            'last_uid'           => 'integer',
            'uid_validity'       => 'integer',
            'last_internal_date' => 'datetime',
            'last_polled_at'     => 'datetime',
        ];
    }
}

