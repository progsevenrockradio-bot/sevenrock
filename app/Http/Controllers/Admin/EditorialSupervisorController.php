<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\EditorialSupervisorFinding;
use App\Models\EditorialSupervisorRun;
use App\Models\EditorialSupervisorState;
use App\Services\Editorial\EditorialSupervisorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class EditorialSupervisorController extends Controller
{
    public function index(Request $request): View
    {
        $state = EditorialSupervisorState::current();
        $statusFilter = trim((string) $request->query('status', 'open'));
        $severityFilter = trim((string) $request->query('severity', ''));
        $languageFilter = trim((string) $request->query('language', ''));

        $findingsQuery = EditorialSupervisorFinding::query()
            ->with(['post:id,title,title_en,slug,status,updated_at', 'reviewer:id,name,email'])
            ->orderByDesc('detected_at')
            ->orderByDesc('id');

        if ($statusFilter !== '' && $statusFilter !== 'all') {
            $findingsQuery->where('status', $statusFilter);
        }
        if ($severityFilter !== '') {
            $findingsQuery->where('severity', $severityFilter);
        }
        if ($languageFilter !== '') {
            $findingsQuery->where('language', $languageFilter);
        }

        $findings = $findingsQuery->paginate(30)->withQueryString();
        $groupedFindings = $findings->getCollection()->groupBy('post_id');
        $recentRuns = EditorialSupervisorRun::query()->orderByDesc('id')->limit(10)->get();

        $counts = [
            'open' => EditorialSupervisorFinding::query()->where('status', EditorialSupervisorFinding::STATUS_OPEN)->count(),
            'reviewed' => EditorialSupervisorFinding::query()->where('status', EditorialSupervisorFinding::STATUS_REVIEWED)->count(),
            'resolved' => EditorialSupervisorFinding::query()->where('status', EditorialSupervisorFinding::STATUS_RESOLVED)->count(),
            'dismissed' => EditorialSupervisorFinding::query()->where('status', EditorialSupervisorFinding::STATUS_DISMISSED)->count(),
        ];

        return view('admin.editorial-supervisor.index', [
            'state' => $state,
            'configEnabled' => (bool) config('services.editorial_supervisor.enabled', false),
            'findings' => $findings,
            'groupedFindings' => $groupedFindings,
            'recentRuns' => $recentRuns,
            'counts' => $counts,
            'filters' => [
                'status' => $statusFilter,
                'severity' => $severityFilter,
                'language' => $languageFilter,
            ],
        ]);
    }

    public function toggle(Request $request): RedirectResponse
    {
        $state = EditorialSupervisorState::current();
        $state->enabled = ! $state->enabled;
        $state->save();

        return redirect()
            ->route('admin.editorial-supervisor.index')
            ->with('status', $state->enabled ? 'Supervisor editorial activado.' : 'Supervisor editorial pausado.');
    }

    public function run(Request $request, EditorialSupervisorService $supervisor): RedirectResponse
    {
        $result = $supervisor->run(limit: 20, force: (bool) $request->boolean('force'));

        return redirect()
            ->route('admin.editorial-supervisor.index')
            ->with('status', sprintf(
                'Ronda manual (%s): %d revisados, %d incidencias nuevas, %d sin cambios.',
                (string) ($result['status'] ?? 'unknown'),
                (int) ($result['reviewed_count'] ?? 0),
                (int) ($result['findings_created'] ?? 0),
                (int) ($result['skipped_unchanged'] ?? 0),
            ));
    }

    public function reviewFinding(Request $request, EditorialSupervisorFinding $finding): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'in:reviewed,dismissed,open'],
            'review_note' => ['nullable', 'string', 'max:1000'],
        ]);

        // Only updates supervisor finding tracking; never touches Post.
        $finding->status = $validated['status'];
        $finding->review_note = isset($validated['review_note']) ? trim((string) $validated['review_note']) : null;
        $finding->reviewed_by = $request->user()?->id;
        $finding->reviewed_at = now();
        $finding->save();

        return redirect()
            ->back()
            ->with('status', 'Seguimiento de incidencia actualizado sin modificar el artículo.');
    }
}

