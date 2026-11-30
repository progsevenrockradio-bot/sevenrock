<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MasterProgram;
use App\Models\RadioProgram;
use App\Services\PodcastMetricRecorder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class PodcastStatisticsController extends Controller
{
    /** @var array<string, string> */
    public const SORT_OPTIONS = [
        'views_period' => 'Visitas en el período',
        'plays_period' => 'Reproducciones en el período',
        'downloads_period' => 'Solicitudes de descarga en el período',
        'views_total' => 'Visitas acumuladas',
        'plays_total' => 'Reproducciones acumuladas',
        'downloads_total' => 'Solicitudes de descarga acumuladas',
        'emission' => 'Fecha de emisión (más reciente)',
    ];

    public function index(Request $request): View
    {
        $validated = $request->validate([
            'master_program_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'sort' => ['nullable', 'string'],
            'show_all' => ['nullable', 'boolean'],
        ]);

        $tz = (string) config('app.timezone', 'UTC');
        $today = now()->timezone($tz)->startOfDay();
        $to = ! empty($validated['to']) ? Carbon::parse($validated['to'], $tz)->startOfDay() : $today->copy();
        $from = ! empty($validated['from']) ? Carbon::parse($validated['from'], $tz)->startOfDay() : $to->copy()->subDays(29);
        if ($from->gt($to)) {
            [$from, $to] = [$to->copy(), $from->copy()];
        }

        $sort = array_key_exists((string) ($validated['sort'] ?? ''), self::SORT_OPTIONS) ? (string) $validated['sort'] : 'views_period';
        $programId = (int) ($validated['master_program_id'] ?? 0);
        $showAll = (bool) ($validated['show_all'] ?? false);

        $trackingSince = PodcastMetricRecorder::dailyTrackingSince();
        $dailyTableExists = Schema::hasTable('podcast_metric_daily');
        $periodAvailable = $dailyTableExists && $to->gte($trackingSince);
        $effectiveFrom = $from->lt($trackingSince) ? $trackingSince->copy() : $from->copy();
        $periodPartial = $periodAvailable && $from->lt($trackingSince);

        $episodesQuery = RadioProgram::query()
            ->with('masterProgram:id,nombre,storage_folder')
            ->where(function ($q): void {
                $q->whereNull('editorial_status')->orWhere('editorial_status', '!=', RadioProgram::EDITORIAL_STATUS_CANCELLED);
            });
        if ($programId > 0) {
            $episodesQuery->where('master_program_id', $programId);
        }

        $episodes = $episodesQuery->get([
            'id', 'master_program_id', 'numero_episodio', 'titulo_programa', 'live_title',
            'fecha_emision', 'editorial_status', 'editorial_approved_at', 'allow_public_download', 'delivery_metadata',
        ]);

        /** @var array<int, array<string, int>> $periodByEpisode */
        $periodByEpisode = [];
        if ($periodAvailable && $episodes->isNotEmpty()) {
            $dailyQuery = DB::table('podcast_metric_daily')
                ->select('radio_program_id', 'metric', DB::raw('SUM(count) as total'))
                ->whereBetween('metric_date', [$effectiveFrom->toDateString(), $to->toDateString()])
                ->groupBy('radio_program_id', 'metric');
            if ($programId > 0) {
                $dailyQuery->whereIn('radio_program_id', $episodes->pluck('id')->all());
            }
            foreach ($dailyQuery->get() as $row) {
                $periodByEpisode[(int) $row->radio_program_id][(string) $row->metric] = (int) $row->total;
            }
        }

        $rows = $episodes->map(function (RadioProgram $episode) use ($periodByEpisode, $periodAvailable, $trackingSince): array {
            $metrics = (array) data_get($episode->delivery_metadata, 'public_metrics', []);
            $period = $periodByEpisode[(int) $episode->id] ?? [];
            $hasPlaysRecorded = array_key_exists('plays_count', $metrics);
            $lastViewedAt = ! empty($metrics['last_viewed_at']) ? Carbon::parse((string) $metrics['last_viewed_at']) : null;
            $preDailyEpisode = ($episode->editorial_approved_at && $episode->editorial_approved_at->lt($trackingSince))
                || ($lastViewedAt && $lastViewedAt->lt($trackingSince));

            $playsTotal = ($hasPlaysRecorded || ! $preDailyEpisode)
                ? (int) ($metrics['plays_count'] ?? 0)
                : null;

            $downloadsCount = (int) ($metrics['download_requests_count'] ?? 0);
            $downloadTrackingActive = (bool) $episode->allow_public_download || $downloadsCount > 0;
            $downloadsTotal = $downloadTrackingActive ? $downloadsCount : null;
            $downloadsPeriod = ($periodAvailable && $downloadTrackingActive)
                ? (int) ($period[PodcastMetricRecorder::METRIC_DOWNLOAD_REQUEST] ?? 0)
                : null;

            return [
                'id' => (int) $episode->id,
                'program' => (string) ($episode->masterProgram?->nombre ?: $episode->titulo_programa ?: 'Sin programa'),
                'number' => $episode->numero_episodio !== null ? (int) $episode->numero_episodio : null,
                'title' => (string) ($episode->live_title ?: $episode->titulo_programa ?: ''),
                'emission' => $episode->fecha_emision,
                'is_public' => $episode->isApproved(),
                'allow_public_download' => (bool) $episode->allow_public_download,
                'public_url' => $episode->isApproved() ? $episode->publicShareUrl() : null,
                'views_total' => (int) ($metrics['views_count'] ?? 0),
                'plays_total' => $playsTotal,
                'downloads_total' => $downloadsTotal,
                'views_period' => $periodAvailable ? (int) ($period[PodcastMetricRecorder::METRIC_VIEW] ?? 0) : null,
                'plays_period' => $periodAvailable ? (int) ($period[PodcastMetricRecorder::METRIC_PLAY] ?? 0) : null,
                'downloads_period' => $downloadsPeriod,
            ];
        });

        if (! $showAll) {
            $rows = $rows->filter(static fn (array $r): bool => $r['views_total'] + (int) ($r['plays_total'] ?? 0) + (int) ($r['downloads_total'] ?? 0)
                + (int) ($r['views_period'] ?? 0) + (int) ($r['plays_period'] ?? 0) + (int) ($r['downloads_period'] ?? 0) > 0);
        }

        $rows = $sort === 'emission'
            ? $rows->sortByDesc(static fn (array $r) => $r['emission']?->timestamp ?? 0)
            : $rows->sortBy([[$sort, 'desc'], ['views_total', 'desc'], ['id', 'desc']]);
        $rows = $rows->values();

        $sumOrNull = static function ($collection, string $key): ?int {
            $withValues = $collection->filter(static fn (array $r): bool => $r[$key] !== null);
            if ($withValues->isEmpty()) {
                return null;
            }

            return (int) $withValues->sum($key);
        };

        $totals = [
            'views_total' => $rows->isEmpty() ? null : (int) $rows->sum('views_total'),
            'plays_total' => $sumOrNull($rows, 'plays_total'),
            'downloads_total' => $sumOrNull($rows, 'downloads_total'),
            'views_period' => $periodAvailable ? ($rows->isEmpty() && ! $dailyTableExists ? null : (int) $rows->sum('views_period')) : null,
            'plays_period' => $periodAvailable ? (int) $rows->sum('plays_period') : null,
            'downloads_period' => $periodAvailable ? $sumOrNull($rows, 'downloads_period') : null,
        ];

        $perPage = 50;
        $page = max(1, (int) $request->query('page', 1));
        $paginator = new LengthAwarePaginator(
            $rows->forPage($page, $perPage)->values(),
            $rows->count(),
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        // Archive.org collection-level stats (cached in master_programs, no external API calls)
        $archiveQuery = MasterProgram::query()
            ->whereNotNull('archive_identifier')
            ->where('archive_identifier', '!=', '')
            ->where('activo', true);
        if ($programId > 0) {
            $archiveQuery->where('id', $programId);
        }
        $archiveStats = $archiveQuery
            ->orderByDesc('vistas_archive')
            ->get(['id', 'nombre', 'archive_identifier', 'vistas_archive', 'stats_updated_at']);

        return view('admin.podcast-uploads.statistics', [
            'rows' => $paginator,
            'totals' => $totals,
            'programs' => MasterProgram::query()->orderBy('nombre')->get(['id', 'nombre']),
            'archiveStats' => $archiveStats,
            'filters' => [
                'master_program_id' => $programId > 0 ? $programId : null,
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'sort' => $sort,
                'show_all' => $showAll,
            ],
            'sortOptions' => self::SORT_OPTIONS,
            'trackingSince' => $trackingSince,
            'periodAvailable' => $periodAvailable,
            'periodPartial' => $periodPartial,
            'publicEpisodesCount' => $episodes->filter(static fn (RadioProgram $e): bool => $e->isApproved())->count(),
        ]);
    }
}

