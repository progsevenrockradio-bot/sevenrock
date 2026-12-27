<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EditorialSupervisorRun extends Model
{
    protected $table = 'editorial_supervisor_runs';

    protected $fillable = [
        'status',
        'started_at',
        'finished_at',
        'reviewed_count',
        'skipped_unchanged_count',
        'findings_created_count',
        'errors_count',
        'checkpoint_from',
        'checkpoint_to',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'reviewed_count' => 'integer',
            'skipped_unchanged_count' => 'integer',
            'findings_created_count' => 'integer',
            'errors_count' => 'integer',
            'checkpoint_from' => 'array',
            'checkpoint_to' => 'array',
        ];
    }
}

