<?php

namespace App\Services;

use App\Models\NewRelease;
use App\Models\Post;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ContentTrashService
{
    public function move(Post|NewRelease $content): void
    {
        DB::transaction(function () use ($content) {
            $row = $content::withTrashed()->lockForUpdate()->findOrFail($content->id);
            if ($row->trashed()) {
                return;
            }
            $row->trash_snapshot = ['previous_status' => $row instanceof Post ? $row->status : $row->review_status, 'was_public' => $row instanceof Post ? (bool) $row->is_published : (bool) $row->is_active, 'actor_id' => Auth::id(), 'actor_name' => Auth::user()?->name, 'trashed_at' => now()->toIso8601String()];
            $row->trashed_by_user_id = Auth::id();
            $this->keepDraft($row);
            $row->save();
            $row->delete();
            app(AuditTrailService::class)->recordModel(event: 'content_moved_to_trash', model: $row, context: ['actor_id' => Auth::id(), 'files_preserved' => true]);
        });
    }

    public function restore(Post|NewRelease $content): void
    {
        DB::transaction(function () use ($content) {
            $row = $content::withTrashed()->lockForUpdate()->findOrFail($content->id);
            if (! $row->trashed()) {
                return;
            }
            $this->keepDraft($row);
            $snapshot = $row->trash_snapshot ?? [];
            $snapshot['restored_at'] = now()->toIso8601String();
            $snapshot['restored_by'] = Auth::id();
            $row->trash_snapshot = $snapshot;
            $row->restore();
            app(AuditTrailService::class)->recordModel(event: 'content_restored_as_draft', model: $row, context: ['actor_id' => Auth::id(), 'automatic_publication' => false]);
        });
    }

    private function keepDraft(Post|NewRelease $row): void
    {
        if ($row instanceof Post) {
            $row->is_published = false;
            $row->status = 'draft';
            if ($meta = $row->sanitizedMeta) {
                $meta->forced_as_draft = true;
                $meta->manually_modified_at = now();
                $meta->save();
            }
        } else {
            $row->is_active = false;
            $row->review_status = NewRelease::REVIEW_PENDING;
            $row->security_status = 'needs_review';
        }
    }
}
