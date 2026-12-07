<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class PressSubmission extends Model
{
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];
    protected $hidden = ['payload', 'files', 'fingerprint', 'storage_prefix'];

    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array', 'files' => 'array',
            'email_verified_at' => 'datetime', 'verification_sent_at' => 'datetime',
            'publication_notified_at' => 'datetime', 'mail_attempted_at' => 'datetime',
        ];
    }

    public function target(): MorphTo { return $this->morphTo(); }
}
