<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EditorialSupervisorFinding extends Model
{
    public const SEVERITY_CONFIRMED = 'confirmed_defect';
    public const SEVERITY_NEEDS_REVIEW = 'needs_review';

    public const STATUS_OPEN = 'open';
    public const STATUS_REVIEWED = 'reviewed';
    public const STATUS_RESOLVED = 'resolved_by_new_version';
    public const STATUS_DISMISSED = 'dismissed';

    protected $table = 'editorial_supervisor_findings';

    protected $fillable = [
        'run_id',
        'post_id',
        'content_fingerprint',
        'language',
        'reason_code',
        'severity',
        'title',
        'evidence',
        'private_suggestion',
        'status',
        'detected_at',
        'reviewed_by',
        'reviewed_at',
        'review_note',
        'resolved_at',
        'resolved_by_fingerprint',
    ];

    protected function casts(): array
    {
        return [
            'run_id' => 'integer',
            'post_id' => 'integer',
            'detected_at' => 'datetime',
            'reviewed_by' => 'integer',
            'reviewed_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class, 'post_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}

