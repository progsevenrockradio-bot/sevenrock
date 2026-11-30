<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\UploadRadiobossJob;
use App\Models\MasterProgram;
use App\Models\RadioProgram;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class RadioBossSubstitutionAndRestoreTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.timezone' => 'America/Caracas',
            'services.radioboss.archive_to_respaldo' => true,
            'services.radioboss.backup_root' => 'respaldos_programas',
        ]);
    }

    public function test_upload_replaces_previous_episode_and_restore_never_reactivates_older_over_newer(): void
    {
        // Hora segura fuera de ventana de emisión (domingo 10:00, programa emite lunes 14:00)
        Carbon::setTestNow(Carbon::create(2026, 11, 29, 10, 0, 0, 'America/Caracas'));
        Event::fake();
        Storage::fake('r2');
        Storage::fake('radioboss');

        $folder = '01.- LUNES/14.- TARDES LITERARIAS';
        $backupDir = 'respaldos_programas/' . $folder;

        $master = MasterProgram::factory()->create([
            'nombre' => 'TARDES LITERARIAS',
            'dia_transmision' => 'LUNES',
            'hora_transmision' => '14:00:00',
            'timezone' => 'America/Caracas',
            'storage_folder' => 'tardes-literarias',
            'ruta_ftp' => $folder,
            'activo' => true,
        ]);

        // Episodio 212 ya activo en FTP
        $oldFileName = '212.- TARDES LITERARIAS. 23-11-2026.mp3';
        Storage::disk('radioboss')->put($folder . '/' . $oldFileName, str_repeat('OLD', 1000));

        RadioProgram::query()->create([
            'master_program_id' => $master->id,
            'numero_episodio' => 212,
            'titulo_programa' => 'TARDES LITERARIAS',
            'conductor' => 'Conductor',
            'dia_transmision' => 'LUNES',
            'hora_inicio' => '14:00:00',
            'hora_fin' => '16:00:00',
            'pais' => 'Venezuela',
            'fecha_emision' => '2026-11-23',
            'archivo_mp3' => 'programas_procesados/tardes-literarias/' . $oldFileName,
            'archivo_mp3_disk' => 'r2',
            'ruta_ftp_radioboss' => $folder,
            'editorial_status' => RadioProgram::EDITORIAL_STATUS_NOT_REQUIRED,
            'radioboss_status' => 'radioboss_verified',
            'enviado_radioboss' => true,
        ]);

        // Nuevo episodio 213 procesado en R2
        $newFileName = '213.- TARDES LITERARIAS. 30-11-2026.mp3';
        $r2Path = 'programas_procesados/tardes-literarias/' . $newFileName;
        $mp3Content = "ID3\x03\x00\x00\x00\x00\x00\x21" . str_repeat("\xFF\xFB\x90\x64", 1024);
        Storage::disk('r2')->put($r2Path, $mp3Content);

        $ep213 = RadioProgram::query()->create([
            'master_program_id' => $master->id,
            'numero_episodio' => 213,
            'titulo_programa' => 'TARDES LITERARIAS',
            'conductor' => 'Conductor',
            'dia_transmision' => 'LUNES',
            'hora_inicio' => '14:00:00',
            'hora_fin' => '16:00:00',
            'pais' => 'Venezuela',
            'fecha_emision' => '2026-11-30',
            'archivo_mp3' => $r2Path,
            'archivo_mp3_disk' => 'r2',
            'ruta_ftp_radioboss' => $folder,
            'editorial_status' => RadioProgram::EDITORIAL_STATUS_NOT_REQUIRED,
            'radioboss_status' => 'radioboss_pending',
            'delivery_metadata' => ['r2_verified' => true],
        ]);

        // 1. Subida y sustitución: solo queda el 213 en carpeta activa y el 212 pasa a respaldo
        (new UploadRadiobossJob($ep213->id))->handle();

        $activeFiles = array_map('basename', Storage::disk('radioboss')->files($folder));
        $backupFiles = array_map('basename', Storage::disk('radioboss')->files($backupDir));

        $this->assertSame([$newFileName], $activeFiles);
        $this->assertSame([$oldFileName], $backupFiles);

        $ep213->refresh();
        $this->assertSame('radioboss_verified', $ep213->radioboss_status);
        $this->assertNull($ep213->radioboss_last_error);
        $this->assertSame($folder . '/' . $newFileName, data_get($ep213->radioboss_metadata, 'remote_path'));
        $this->assertSame('complete', data_get($ep213->radioboss_metadata, 'rotation_status'));
        $this->assertTrue((bool) data_get($ep213->radioboss_metadata, 'rotation_completed'));

        // 2. Ejecutar podcast:restore-superseded-episode NO reactiva el 212 ni corrompe la ruta del 213
        $this->artisan('podcast:restore-superseded-episode', [
            'master_program_id' => $master->id,
            '--force' => true,
        ])->assertSuccessful();

        $this->assertSame([$newFileName], array_map('basename', Storage::disk('radioboss')->files($folder)));
        $this->assertSame([$oldFileName], array_map('basename', Storage::disk('radioboss')->files($backupDir)));
        $this->assertSame($folder . '/' . $newFileName, data_get($ep213->fresh()->radioboss_metadata, 'remote_path'));

        // 3. Reintento idempotente de UploadRadiobossJob conserva exactamente el 213 sin duplicar ni alterar respaldo
        (new UploadRadiobossJob($ep213->id))->handle();
        $this->assertSame([$newFileName], array_map('basename', Storage::disk('radioboss')->files($folder)));
        $this->assertSame($folder . '/' . $newFileName, data_get($ep213->fresh()->radioboss_metadata, 'remote_path'));

        // 4. Restauración legítima: si el 213 estuviera en respaldo y el 212 en activa, restaura el 213 y archiva el 212
        Storage::disk('radioboss')->move($folder . '/' . $newFileName, $backupDir . '/' . $newFileName);
        Storage::disk('radioboss')->move($backupDir . '/' . $oldFileName, $folder . '/' . $oldFileName);

        $this->artisan('podcast:restore-superseded-episode', [
            'master_program_id' => $master->id,
            '--force' => true,
        ])->assertSuccessful();

        $this->assertSame([$newFileName], array_map('basename', Storage::disk('radioboss')->files($folder)));
        $this->assertSame([$oldFileName], array_map('basename', Storage::disk('radioboss')->files($backupDir)));
        $this->assertSame($folder . '/' . $newFileName, data_get($ep213->fresh()->radioboss_metadata, 'remote_path'));

        Carbon::setTestNow();
    }
}
