<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MasterProgram;
use App\Models\RadioProgram;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class PublicPodcastEpisodeShareTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $compiledPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sevenrock-view-cache';
        if (! is_dir($compiledPath)) {
            mkdir($compiledPath, 0777, true);
        }

        config([
            'view.compiled' => $compiledPath,
            'app.timezone' => 'America/Caracas',
        ]);
    }

    public function test_public_episode_visibility_blocks_non_approved_statuses(): void
    {
        $polucion = MasterProgram::factory()->create([
            'nombre' => 'POLUCION',
            'storage_folder' => 'polucion',
            'activo' => true,
        ]);

        $nonPublicStatuses = [
            10 => RadioProgram::EDITORIAL_STATUS_DRAFT,
            11 => RadioProgram::EDITORIAL_STATUS_PENDING,
            12 => RadioProgram::EDITORIAL_STATUS_CHANGES_REQUESTED,
            13 => RadioProgram::EDITORIAL_STATUS_RETAINED,
            14 => RadioProgram::EDITORIAL_STATUS_CANCELLED,
        ];

        foreach ($nonPublicStatuses as $num => $status) {
            $this->createEpisode($polucion, [
                'numero_episodio' => $num,
                'live_title' => "No Publico {$status}",
                'editorial_status' => $status,
                'allow_public_download' => true,
            ]);

            $this->get("/podcasts/polucion/{$num}")->assertNotFound();
            $this->get("/podcasts/polucion/{$num}/descargar")->assertNotFound();
        }
    }

    public function test_public_download_blocked_by_default_and_uses_r2_temporary_url_when_authorized(): void
    {
        Storage::fake('r2');
        Storage::disk('r2')->buildTemporaryUrlsUsing(
            fn (string $path, $expiration, array $options = []): string => 'https://r2-signed.example.test/' . ltrim($path, '/') . '?sig=temp'
        );

        $polucion = MasterProgram::factory()->create([
            'nombre' => 'POLUCION',
            'storage_folder' => 'polucion',
            'activo' => true,
        ]);

        $processedPath = 'programas_procesados/polucion/056.- POLUCION 03-12-2026.mp3';
        Storage::disk('r2')->put($processedPath, "ID3\x03\x00\x00\x00\x00\x00\x21" . str_repeat("\x00", 128));

        $episode = $this->createEpisode($polucion, [
            'numero_episodio' => 56,
            'live_title' => 'Especial Rock Nacional',
            'editorial_summary' => 'Resumen editorial del episodio 56.',
            'resena' => 'Reseña completa con bandas y entrevista.',
            'biografia_invitado' => 'Invitado: Banda X',
            'editorial_status' => RadioProgram::EDITORIAL_STATUS_APPROVED,
            'editorial_approved_version' => 1,
            'editorial_approved_at' => now(),
            'allow_public_download' => false,
            'archivo_mp3' => $processedPath,
            'archivo_mp3_disk' => 'r2',
            'delivery_metadata' => ['r2_verified' => true],
        ]);

        // 1. Descarga deshabilitada por defecto: ficha visible con compartir, sin botón de descarga y 403 en /descargar
        $this->get('/podcasts/polucion/56')
            ->assertOk()
            ->assertSee('POLUCION')
            ->assertSee('Especial Rock Nacional')
            ->assertSee('Resumen editorial del episodio 56.')
            ->assertSee('Invitado: Banda X')
            ->assertSee('Compartir / Copiar enlace')
            ->assertDontSee('Descargar MP3');

        $this->assertSame(1, (int) data_get($episode->fresh()->delivery_metadata, 'public_metrics.views_count'));
        $this->assertSame(0, (int) data_get($episode->fresh()->delivery_metadata, 'public_metrics.download_requests_count'));

        $this->get('/podcasts/polucion/56/descargar')->assertForbidden();

        // 2. Descarga habilitada por administración: redirige a URL temporal firmada de R2 (sin streaming por PHP)
        $episode->refresh()->forceFill(['allow_public_download' => true])->save();

        $this->get('/podcasts/polucion/56')
            ->assertOk()
            ->assertSee('Descargar MP3');

        $downloadResp = $this->get('/podcasts/polucion/56/descargar');
        $downloadResp->assertRedirect('https://r2-signed.example.test/' . $processedPath . '?sig=temp');

        $fresh = $episode->fresh();
        $this->assertSame(2, (int) data_get($fresh->delivery_metadata, 'public_metrics.views_count'));
        $this->assertSame(1, (int) data_get($fresh->delivery_metadata, 'public_metrics.download_requests_count'));

        // 3. Si el archivo no existe en R2 o es ruta de inbox, muestra explicación útil sin enlace roto
        Storage::disk('r2')->delete($processedPath);
        $this->get('/podcasts/polucion/56/descargar')
            ->assertRedirect(route('public.podcasts.episode', ['programSlug' => 'polucion', 'episodeNumber' => 56]))
            ->assertSessionHas('download_error');
    }

    public function test_cancelled_and_pending_revisions_do_not_hide_or_replace_approved_public_episode(): void
    {
        $polucion = MasterProgram::factory()->create([
            'nombre' => 'POLUCION',
            'storage_folder' => 'polucion',
            'activo' => true,
        ]);

        // 1. Episodio cancelado con el mismo número 56 y menor ID (como prueba #473 retirada)
        $this->createEpisode($polucion, [
            'numero_episodio' => 56,
            'live_title' => 'Prueba del portal — no emitir',
            'editorial_status' => RadioProgram::EDITORIAL_STATUS_CANCELLED,
            'editorial_version' => 1,
        ]);

        // 2. Versión aprobada y publicada (v1)
        $this->createEpisode($polucion, [
            'numero_episodio' => 56,
            'live_title' => 'Polución 56 — Versión Aprobada Pública',
            'editorial_status' => RadioProgram::EDITORIAL_STATUS_APPROVED,
            'editorial_version' => 1,
            'editorial_approved_version' => 1,
            'editorial_approved_at' => now()->subHour(),
            'archivo_mp3' => 'programas_procesados/polucion/56-aprobado.mp3',
            'archivo_mp3_disk' => 'r2',
            'delivery_metadata' => ['r2_verified' => true],
        ]);

        // 3. Revisión pendiente posterior con ID más alto (v2 aún no aprobada)
        $this->createEpisode($polucion, [
            'numero_episodio' => 56,
            'live_title' => 'Polución 56 — Revisión Pendiente NO Pública',
            'editorial_status' => RadioProgram::EDITORIAL_STATUS_PENDING,
            'editorial_version' => 2,
            'archivo_mp3' => 'podcast-inbox/polucion/56-borrador-v2.mp3',
            'archivo_mp3_disk' => 'r2',
        ]);

        // El enlace estable /podcasts/polucion/56 sigue sirviendo EXCLUSIVAMENTE la versión aprobada
        $this->get('/podcasts/polucion/56')
            ->assertOk()
            ->assertSee('Polución 56 — Versión Aprobada Pública')
            ->assertDontSee('Prueba del portal — no emitir')
            ->assertDontSee('Revisión Pendiente NO Pública')
            ->assertDontSee('podcast-inbox');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createEpisode(MasterProgram $master, array $overrides = []): RadioProgram
    {
        return RadioProgram::query()->create(array_merge([
            'master_program_id' => $master->id,
            'numero_episodio' => 1,
            'titulo_programa' => $master->nombre,
            'live_title' => $master->nombre . ' #1',
            'conductor' => 'José Font',
            'dia_transmision' => 'JUEVES',
            'hora_inicio' => '18:00:00',
            'hora_fin' => '20:00:00',
            'pais' => 'Venezuela',
            'fecha_emision' => '2026-12-03',
            'editorial_status' => RadioProgram::EDITORIAL_STATUS_PENDING,
            'editorial_version' => 1,
            'allow_public_download' => false,
        ], $overrides));
    }
}
