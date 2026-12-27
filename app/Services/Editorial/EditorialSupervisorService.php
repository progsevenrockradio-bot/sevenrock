<?php

namespace App\Services\Editorial;

use App\Models\EditorialSupervisorFinding;
use App\Models\EditorialSupervisorPostState;
use App\Models\EditorialSupervisorRun;
use App\Models\EditorialSupervisorState;
use App\Models\Post;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class EditorialSupervisorService
{
    public function __construct(
        private readonly EditorialSupervisorAnalyzer $analyzer,
    ) {}

    public function isEnabled(): bool
    {
        if (! (bool) config('services.editorial_supervisor.enabled', false)) {
            return false;
        }

        return (bool) EditorialSupervisorState::current()->enabled;
    }

    /**
     * @return array<string, mixed>
     */
    public function run(?int $limit = null, bool $force = false): array
    {
        $state = EditorialSupervisorState::current();

        if (! (bool) config('services.editorial_supervisor.enabled', false) || ! $state->enabled) {
            return [
                'status' => 'disabled',
                'reviewed_count' => 0,
                'findings_created' => 0,
                'skipped_unchanged' => 0,
                'errors_count' => 0,
            ];
        }

        $lockSeconds = max(60, (int) config('services.editorial_supervisor.max_seconds', 60) + 30);
        $lock = Cache::lock('editorial-supervisor:run', $lockSeconds);

        if (! $lock->get()) {
            return [
                'status' => 'locked',
                'reviewed_count' => 0,
                'findings_created' => 0,
                'skipped_unchanged' => 0,
                'errors_count' => 0,
            ];
        }

        $startedMono = microtime(true);
        $startedAt = now();
        $today = $startedAt->toDateString();
        $todayReviewed = $state->daily_date?->toDateString() === $today ? (int) $state->daily_reviewed_count : 0;
        $dailyLimit = max(1, (int) config('services.editorial_supervisor.daily_limit', 100));

        if ($todayReviewed >= $dailyLimit) {
            $lock->release();

            return [
                'status' => 'daily_limit_reached',
                'reviewed_count' => 0,
                'findings_created' => 0,
                'skipped_unchanged' => 0,
                'errors_count' => 0,
            ];
        }

        // Recover any stale running record left behind by an interrupted process
        EditorialSupervisorRun::query()
            ->where('status', 'running')
            ->update([
                'status' => 'interrupted',
                'finished_at' => $startedAt,
                'notes' => 'Interrupción previa recuperada al iniciar nueva ronda.',
            ]);

        $cpUpdated = $state->checkpoint_updated_at;
        $cpId = (int) ($state->checkpoint_post_id ?? 0);

        $run = EditorialSupervisorRun::query()->create([
            'status' => 'running',
            'started_at' => $startedAt,
            'checkpoint_from' => [
                'updated_at' => $cpUpdated?->toIso8601String(),
                'post_id' => $cpId,
            ],
        ]);

        $maxPerRound = $limit !== null ? max(1, $limit) : max(1, (int) config('services.editorial_supervisor.max_per_round', 20));
        $effectiveLimit = min($maxPerRound, $dailyLimit - $todayReviewed);
        $maxSeconds = max(5, (int) config('services.editorial_supervisor.max_seconds', 60));
        $maxRetries = max(1, (int) config('services.editorial_supervisor.max_retries', 3));

        $reviewedCount = 0;
        $findingsCreated = 0;
        $skippedUnchanged = 0;
        $errorsCount = 0;
        $runStatus = 'completed';
        $lastError = null;

        try {
            $posts = $this->fetchCandidatePosts($cpUpdated, $cpId, $effectiveLimit);

            foreach ($posts as $post) {
                if ((microtime(true) - $startedMono) >= $maxSeconds) {
                    $runStatus = 'partial_timeout';
                    break;
                }

                try {
                    $postState = EditorialSupervisorPostState::query()->firstOrNew([
                        'post_id' => $post->id,
                    ]);

                    $analysis = $this->analyzer->analyze($post);
                    $fingerprint = $analysis['fingerprint'];

                    $postState->consecutive_errors = 0;
                    $postState->last_error = null;

                    if (! $force && $postState->last_fingerprint === $fingerprint) {
                        $postState->last_checked_at = now();
                        $postState->save();

                        $skippedUnchanged++;
                        $cpUpdated = $post->updated_at;
                        $cpId = (int) $post->id;
                        continue;
                    }

                    $findingsCreated += $this->syncFindingsForPost($post, $run, $fingerprint, $analysis['findings']);

                    $postState->last_fingerprint = $fingerprint;
                    $postState->last_checked_at = now();
                    $postState->save();

                    $reviewedCount++;
                    $todayReviewed++;
                    $cpUpdated = $post->updated_at;
                    $cpId = (int) $post->id;
                } catch (\Throwable $e) {
                    $errorsCount++;
                    $lastError = Str::limit($e->getMessage(), 500);

                    $postState = EditorialSupervisorPostState::query()->firstOrNew([
                        'post_id' => $post->id,
                    ]);
                    if (! $postState->last_fingerprint) {
                        $postState->last_fingerprint = $this->analyzer->fingerprintFor($post);
                    }
                    $postState->consecutive_errors = ((int) $postState->consecutive_errors) + 1;
                    $postState->last_error = $lastError;
                    $postState->last_checked_at = now();
                    $postState->save();

                    if ($postState->consecutive_errors < $maxRetries) {
                        $runStatus = 'partial_error';
                        break;
                    }

                    $cpUpdated = $post->updated_at;
                    $cpId = (int) $post->id;
                }
            }

            $finishedAt = now();

            $run->update([
                'status' => $runStatus,
                'finished_at' => $finishedAt,
                'reviewed_count' => $reviewedCount,
                'findings_created_count' => $findingsCreated,
                'skipped_unchanged_count' => $skippedUnchanged,
                'errors_count' => $errorsCount,
                'checkpoint_to' => [
                    'updated_at' => $cpUpdated?->toIso8601String(),
                    'post_id' => $cpId,
                ],
                'notes' => $lastError,
            ]);

            $state->update([
                'checkpoint_updated_at' => $cpUpdated,
                'checkpoint_post_id' => $cpId,
                'daily_date' => $today,
                'daily_reviewed_count' => $todayReviewed,
                'last_run_started_at' => $startedAt,
                'last_run_finished_at' => $finishedAt,
                'last_run_status' => $runStatus,
                'last_run_summary' => [
                    'reviewed_count' => $reviewedCount,
                    'findings_created' => $findingsCreated,
                    'skipped_unchanged' => $skippedUnchanged,
                    'errors_count' => $errorsCount,
                    'last_error' => $lastError,
                ],
            ]);

            return [
                'status' => $runStatus,
                'run_id' => $run->id,
                'reviewed_count' => $reviewedCount,
                'findings_created' => $findingsCreated,
                'skipped_unchanged' => $skippedUnchanged,
                'errors_count' => $errorsCount,
            ];
        } finally {
            $lock->release();
        }
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, Post>
     */
    private function fetchCandidatePosts(?CarbonInterface $cpUpdated, int $cpId, int $limit)
    {
        $query = Post::query()
            ->orderBy('updated_at', 'asc')
            ->orderBy('id', 'asc');

        if ($cpUpdated === null) {
            $windowHours = max(1, (int) config('services.editorial_supervisor.initial_window_hours', 48));
            $cutoff = now()->subHours($windowHours);

            $query->where(function ($q) use ($cutoff): void {
                $q->where('updated_at', '>=', $cutoff)
                    ->orWhere('created_at', '>=', $cutoff);
            });
        } else {
            $query->where(function ($q) use ($cpUpdated, $cpId): void {
                $q->where('updated_at', '>', $cpUpdated)
                    ->orWhere(function ($sub) use ($cpUpdated, $cpId): void {
                        $sub->where('updated_at', '=', $cpUpdated)
                            ->where('id', '>', $cpId);
                    });
            });
        }

        return $query->limit($limit)->get();
    }

    /**
     * @param  list<array<string, mixed>>  $detected
     */
    private function syncFindingsForPost(Post $post, EditorialSupervisorRun $run, string $fingerprint, array $detected): int
    {
        $created = 0;

        $detectedByKey = [];
        foreach ($detected as $item) {
            $key = $item['language'].'|'.$item['reason_code'];
            $detectedByKey[$key] = $item;
        }

        $openFindings = EditorialSupervisorFinding::query()
            ->where('post_id', $post->id)
            ->where('status', EditorialSupervisorFinding::STATUS_OPEN)
            ->get();

        $openByKey = [];
        foreach ($openFindings as $existing) {
            $key = $existing->language.'|'.$existing->reason_code;
            if (! isset($detectedByKey[$key])) {
                $existing->update([
                    'status' => EditorialSupervisorFinding::STATUS_RESOLVED,
                    'resolved_at' => now(),
                    'resolved_by_fingerprint' => $fingerprint,
                ]);
                continue;
            }
            $openByKey[$key] = $existing;
        }

        foreach ($detectedByKey as $key => $item) {
            if (isset($openByKey[$key])) {
                $existing = $openByKey[$key];
                if ($existing->content_fingerprint === $fingerprint) {
                    continue;
                }

                $existing->update([
                    'run_id' => $run->id,
                    'content_fingerprint' => $fingerprint,
                    'severity' => $item['severity'],
                    'title' => Str::limit((string) $item['summary'], 255, ''),
                    'evidence' => $item['evidence'],
                    'private_suggestion' => $item['suggested_action'],
                ]);
                continue;
            }

            EditorialSupervisorFinding::query()->create([
                'post_id' => $post->id,
                'run_id' => $run->id,
                'language' => $item['language'],
                'reason_code' => $item['reason_code'],
                'severity' => $item['severity'],
                'status' => EditorialSupervisorFinding::STATUS_OPEN,
                'content_fingerprint' => $fingerprint,
                'title' => Str::limit((string) $item['summary'], 255, ''),
                'evidence' => $item['evidence'],
                'private_suggestion' => $item['suggested_action'],
                'detected_at' => now(),
            ]);
            $created++;
        }

        return $created;
    }
}
