<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EditorialSupervisorState extends Model
{
    protected $table = 'editorial_supervisor_state';

    protected $fillable = [
        'key',
        'enabled',
        'checkpoint_updated_at',
        'checkpoint_post_id',
        'last_run_started_at',
        'last_run_finished_at',
        'last_run_status',
        'last_run_summary',
        'daily_date',
        'daily_reviewed_count',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'checkpoint_updated_at' => 'datetime',
            'checkpoint_post_id' => 'integer',
            'last_run_started_at' => 'datetime',
            'last_run_finished_at' => 'datetime',
            'last_run_summary' => 'array',
            'daily_date' => 'date',
            'daily_reviewed_count' => 'integer',
        ];
    }

    public static function current(): self
    {
        return self::query()->firstOrCreate(
            ['key' => 'posts_supervisor'],
            ['enabled' => (bool) config('services.editorial_supervisor.enabled', false)]
        );
    }
}

