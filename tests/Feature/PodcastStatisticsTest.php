<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MasterProgram;
use App\Models\RadioProgram;
use App\Models\User;
use App\Services\PodcastMetricRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PodcastStatisticsTest extends TestCase
{
    use RefreshDatabase;

    private function createProgram(string $name): MasterProgram
    {
        return MasterProgram::create([
            'nombre' => $name,
            'conductor' => 'Locutor',
            'genero' => 'Rock',
            'dia_transmision' => 'LUNES',
            'hora_transmision' => '21:00:00',
            'timezone' => 'America/Caracas',
            'duracion_minutos' => 60,
            'editorial_mode' => MasterProgram::EDITORIAL_MODE_MANDATORY,
            'activo' => true,
        ]);
    }

    private function createEpisode(MasterProgram $program, array $overrides = []): RadioProgram
    {
        return RadioProgram::create(array_merge([
            'master_program_id' => $program->id,
            'numero_episodio' => 1,
            'titulo_programa' => $program->nombre,
            'live_title' => 'Episodio de prueba',
            'dia_transmision' => 'LUNES',
            'hora_inicio' => '21:00:00',
            'fecha_emision' => now()->toDateString(),
            'conductor' => 'Locutor',
            'archivo_mp3' => 'programas_procesados/' . $program->storage_folder . '/010.- EPISODIO TEST. 30-11-2026.mp3',
            'archivo_mp3_disk' => 'r2',
            'editorial_status' => RadioProgram::EDITORIAL_STATUS_APPROVED,
            'editorial_approved_at' => now(),
            'allow_public_download' => false,
            'delivery_metadata' => ['r2_verified' => true],
        ], $overrides));
    }

    public function test_only_admins_can_access_podcast_statistics_and_link_exists_in_podcast_uploads(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $producer = User::factory()->create([
            'is_admin' => false,
            'is_conductor' => true,
        ]);

        $this->get(route('admin.podcast-uploads.statistics'))->assertRedirect(route('admin.login'));
        $this->actingAs($producer)->get(route('admin.podcast-uploads.statistics'))->assertForbidden();

        $this->actingAs($admin)
            ->get(route('admin.podcast-uploads.index'))
            ->assertOk()
            ->assertSee('Estadísticas de podcasts')
            ->assertSee(route('admin.podcast-uploads.statistics'), false);

        $this->actingAs($admin)
            ->get(route('admin.podcast-uploads.statistics'))
            ->assertOk()
            ->assertSee('Todavía no hay datos de interés para esta selección');
    }

    public function test_public_view_and_deduplicated_play_store_metrics_without_personal_data(): void
    {
        $program = $this->createProgram('Programa Alpha');
        $episode = $this->createEpisode($program, ['numero_episodio' => 10]);

        // 1. Public view increments views_count & daily once (does NOT double-count)
        $this->get(route('public.podcasts.episode', [
            'programSlug' => $program->publicSlug(),
            'episodeNumber' => 10,
        ]))->assertOk();

        $episode->refresh();
        $this->assertSame(1, (int) data_get($episode->delivery_metadata, 'public_metrics.views_count'));
        $this->assertSame(1, (int) DB::table('podcast_metric_daily')
            ->where('radio_program_id', $episode->id)
            ->where('metric', PodcastMetricRecorder::METRIC_VIEW)
            ->sum('count'));

        // 2. First play records play; pause/resume in same session is deduplicated
        $playUrl = route('public.podcasts.play', [
            'programSlug' => $program->publicSlug(),
            'episodeNumber' => 10,
        ]);

        $this->postJson($playUrl)->assertOk()->assertJson(['recorded' => true]);
        $this->postJson($playUrl)->assertOk()->assertJson(['recorded' => false, 'reason' => 'duplicate']);

        $episode->refresh();
        $this->assertSame(1, (int) data_get($episode->delivery_metadata, 'public_metrics.plays_count'));
        $this->assertSame(1, (int) DB::table('podcast_metric_daily')
            ->where('radio_program_id', $episode->id)
            ->where('metric', PodcastMetricRecorder::METRIC_PLAY)
            ->sum('count'));

        // Confirm no PII columns exist on podcast_metric_daily
        $cols = Schema::getColumnListing('podcast_metric_daily');
        $this->assertNotContains('ip', $cols);
        $this->assertNotContains('ip_address', $cols);
        $this->assertNotContains('user_id', $cols);
        $this->assertNotContains('user_agent', $cols);
    }

    public function test_historical_range_shows_sin_datos_separately_from_cumulative_totals(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $program = $this->createProgram('Programa Historico');
        $this->createEpisode($program, [
            'numero_episodio' => 5,
            'live_title' => 'Episodio Previo',
            'editorial_approved_at' => '2026-11-29 20:00:00',
            'allow_public_download' => false,
            'delivery_metadata' => [
                'r2_verified' => true,
                'public_metrics' => [
                    'views_count' => 7,
                    'last_viewed_at' => '2026-11-29T20:15:00+00:00',
                ],
            ],
        ]);

        $response = $this->actingAs($admin)->get(route('admin.podcast-uploads.statistics', [
            'from' => '2026-11-20',
            'to' => '2026-11-25',
        ]));

        $response->assertOk()
            ->assertSee('Episodio Previo')
            ->assertSee('Sin datos')
            ->assertSee('el registro por fecha comenzó el 30/11/2026')
            ->assertViewHas('totals', function (array $totals): bool {
                return $totals['views_period'] === null
                    && $totals['plays_period'] === null
                    && $totals['downloads_period'] === null
                    && $totals['views_total'] === 7
                    && $totals['plays_total'] === null
                    && $totals['downloads_total'] === null;
            });
    }

    public function test_archive_org_collection_stats_shown_per_program_not_per_episode(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $programWithStats = $this->createProgram('Tardes Literarias');
        $programWithStats->update([
            'archive_identifier' => 'tardes-literarias-test',
            'vistas_archive' => 2510,
            'stats_updated_at' => '2026-11-30 15:08:00',
        ]);

        $programNoStats = $this->createProgram('Rebobinado');
        $programNoStats->update([
            'archive_identifier' => 'rebobinado-test',
            'vistas_archive' => 0,
            'stats_updated_at' => null,
        ]);

        $programNoIdentifier = $this->createProgram('Programa Sin Archive');
        // No archive_identifier set — should NOT appear in archive section

        // Create episodes so the page loads data
        $this->createEpisode($programWithStats, [
            'numero_episodio' => 1,
            'delivery_metadata' => ['r2_verified' => true, 'public_metrics' => ['views_count' => 10]],
        ]);

        $response = $this->actingAs($admin)->get(route('admin.podcast-uploads.statistics', [
            'show_all' => 1,
        ]));

        $response->assertOk()
            // Archive.org section header
            ->assertSee('Interés en Archive.org')
            ->assertSee('Accesos en Archive.org')
            // Program with data shows the count
            ->assertSee('Tardes Literarias')
            ->assertSee('2.510')  // number_format with dots
            ->assertSee('30/11/2026 15:08')
            ->assertSee('https://archive.org/details/tardes-literarias-test')
            // Program without data shows "Sin datos"
            ->assertSee('Rebobinado')
            ->assertSee('Sin datos')
            // Program without archive_identifier should NOT be in the archive section
            ->assertViewHas('archiveStats', function ($stats) use ($programNoIdentifier): bool {
                // Confirm it only contains programs with archive_identifier
                return $stats->where('id', $programNoIdentifier->id)->isEmpty();
            })
            // Archive data must NOT appear in per-episode table rows
            ->assertDontSee('tardes-literarias-test</td>');
    }

    public function test_archive_org_stats_filtered_by_program(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $progA = $this->createProgram('Programa Alpha Archive');
        $progA->update([
            'archive_identifier' => 'alpha-archive',
            'vistas_archive' => 500,
            'stats_updated_at' => now(),
        ]);

        $progB = $this->createProgram('Programa Beta Archive');
        $progB->update([
            'archive_identifier' => 'beta-archive',
            'vistas_archive' => 300,
            'stats_updated_at' => now(),
        ]);

        // Filter by program A
        $response = $this->actingAs($admin)->get(route('admin.podcast-uploads.statistics', [
            'master_program_id' => $progA->id,
            'show_all' => 1,
        ]));

        $response->assertOk()
            ->assertViewHas('archiveStats', function ($stats) use ($progA, $progB): bool {
                return $stats->where('id', $progA->id)->isNotEmpty()
                    && $stats->where('id', $progB->id)->isEmpty();
            });
    }

    public function test_program_filter_date_range_and_sorting_work_accurately(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $progA = $this->createProgram('Rock Clásico');
        $progB = $this->createProgram('Metal Extremo');

        $epA1 = $this->createEpisode($progA, [
            'numero_episodio' => 11,
            'live_title' => 'Episodio Menos Visto',
            'allow_public_download' => true,
            'delivery_metadata' => [
                'r2_verified' => true,
                'public_metrics' => ['views_count' => 3, 'plays_count' => 1, 'download_requests_count' => 0],
            ],
        ]);
        $epA2 = $this->createEpisode($progA, [
            'numero_episodio' => 12,
            'live_title' => 'Episodio Más Visto',
            'allow_public_download' => true,
            'delivery_metadata' => [
                'r2_verified' => true,
                'public_metrics' => ['views_count' => 15, 'plays_count' => 9, 'download_requests_count' => 4],
            ],
        ]);
        $epB1 = $this->createEpisode($progB, [
            'numero_episodio' => 99,
            'live_title' => 'Episodio Otro Programa',
            'delivery_metadata' => [
                'r2_verified' => true,
                'public_metrics' => ['views_count' => 50, 'plays_count' => 25],
            ],
        ]);

        DB::table('podcast_metric_daily')->insert([
            [
                'radio_program_id' => $epA1->id,
                'master_program_id' => $progA->id,
                'metric' => PodcastMetricRecorder::METRIC_VIEW,
                'metric_date' => '2026-11-30',
                'count' => 2,
            ],
            [
                'radio_program_id' => $epA2->id,
                'master_program_id' => $progA->id,
                'metric' => PodcastMetricRecorder::METRIC_VIEW,
                'metric_date' => '2026-11-30',
                'count' => 8,
            ],
            [
                'radio_program_id' => $epA2->id,
                'master_program_id' => $progA->id,
                'metric' => PodcastMetricRecorder::METRIC_PLAY,
                'metric_date' => '2026-12-01',
                'count' => 4,
            ],
            [
                'radio_program_id' => $epB1->id,
                'master_program_id' => $progB->id,
                'metric' => PodcastMetricRecorder::METRIC_VIEW,
                'metric_date' => '2026-11-30',
                'count' => 50,
            ],
        ]);

        $response = $this->actingAs($admin)->get(route('admin.podcast-uploads.statistics', [
            'master_program_id' => $progA->id,
            'from' => '2026-11-30',
            'to' => '2026-11-30',
            'sort' => 'views_period',
        ]));

        $response->assertOk()
            ->assertSee('Episodio Más Visto')
            ->assertSee('Episodio Menos Visto')
            ->assertDontSee('Episodio Otro Programa')
            ->assertSee($epA2->publicShareUrl(), false)
            ->assertViewHas('totals', function (array $totals): bool {
                // Only 2026-11-30 for Program A: views = 2+8=10 (NOT 3+15=18 cumulative), plays=0 on Nov 30
                return $totals['views_period'] === 10
                    && $totals['plays_period'] === 0
                    && $totals['views_total'] === 18
                    && $totals['plays_total'] === 10
                    && $totals['downloads_total'] === 4;
            })
            ->assertViewHas('rows', function ($paginator) use ($epA2): bool {
                $first = $paginator->items()[0] ?? null;

                return $first !== null && $first['id'] === $epA2->id;
            });
    }
}
