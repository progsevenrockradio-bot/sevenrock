<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EditorialSupervisorPostState extends Model
{
    protected $table = 'editorial_supervisor_post_states';

    protected $fillable = [
        'post_id',
        'last_fingerprint',
        'last_checked_at',
        'consecutive_errors',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'post_id' => 'integer',
            'last_checked_at' => 'datetime',
            'consecutive_errors' => 'integer',
        ];
    }
}

