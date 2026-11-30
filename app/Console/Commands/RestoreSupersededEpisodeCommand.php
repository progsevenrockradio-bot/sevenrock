<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\UploadRadiobossJob;
use App\Models\MasterProgram;
use App\Models\RadioProgram;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class RestoreSupersededEpisodeCommand extends Command
{
    protected $signature = 'podcast:restore-superseded-episode
                            {master_program_id : ID del programa maestro}
                            {--force : Forzar la operación ignorando la ventana de protección en vivo}';

    protected $description = 'Restaura manualmente el episodio más reciente desde respaldo si falta en emisión activa, sin reactivar nunca episodios anteriores sobre uno más reciente';

    public function handle(): int
    {
        $masterId = (int) $this->argument('master_program_id');
        $master = MasterProgram::find($masterId);

        if (! $master) {
            $this->error("Programa maestro ID {$masterId} no encontrado.");
            return self::FAILURE;
        }

        // Episodio más reciente válido (excluyendo cancelados y borradores)
        $latestEpisode = RadioProgram::query()
            ->excludingCancelled()
            ->where('master_program_id', $masterId)
            ->where(function ($q): void {
                $q->whereNull('editorial_status')
                    ->orWhereIn('editorial_status', [
                        RadioProgram::EDITORIAL_STATUS_NOT_REQUIRED,
                        RadioProgram::EDITORIAL_STATUS_APPROVED,
                        RadioProgram::EDITORIAL_STATUS_APPROVED_AUTONOMOUS,
                    ]);
            })
            ->whereNotNull('fecha_emision')
            ->orderByDesc('fecha_emision')
            ->orderByDesc('numero_episodio')
            ->orderByDesc('id')
            ->first();

        if (! $latestEpisode) {
            $this->info("No se encontró un episodio vigente para {$master->nombre}.");
            return self::SUCCESS;
        }

        $folder = trim((string) ($latestEpisode->ruta_ftp_radioboss ?: $master->ruta_ftp ?: ''), '/\\');
        if ($folder === '') {
            $this->error("El programa '{$master->nombre}' no tiene carpeta RadioBOSS configurada.");
            return self::FAILURE;
        }

        $backupRoot = trim((string) config('services.radioboss.backup_root', 'respaldos_programas'), '/');
        $backupDir = $backupRoot . '/' . $folder;
        $expectedBaseName = $latestEpisode->archivo_mp3
            ? basename(str_replace('\\', '/', (string) $latestEpisode->archivo_mp3))
            : null;
        $latestEpNum = (int) ($latestEpisode->numero_episodio ?? 0);
        $latestDate = $latestEpisode->fecha_emision ? Carbon::parse($latestEpisode->fecha_emision)->format('Y-m-d') : null;

        $this->line(sprintf(
            "Verificando '%s': episodio vigente #%d (Ep. %d, %s) en '%s'",
            $master->nombre,
            $latestEpisode->id,
            $latestEpNum,
            $latestDate ?? 'sin fecha',
            $folder
        ));

        // 1. Respetar ventana de protección de emisión en vivo
        $job = new UploadRadiobossJob($latestEpisode->id);
        $window = $job->isInsideLiveBroadcastProtectionWindow($latestEpisode);

        if ($window !== null && ($window['status'] ?? '') === 'inside_window' && ! $this->option('force')) {
            $remaining = (int) ($window['remaining_seconds'] ?? 0);
            $this->warn(sprintf(
                "[VENTANA EN VIVO ACTIVA] '%s' está en protección (%s a %s). Restan %d s. Operación pospuesta.",
                $master->nombre,
                $window['window_start'],
                $window['window_end'],
                $remaining
            ));
            return self::SUCCESS;
        }

        try {
            $ftpDisk = Storage::disk('radioboss');
            $activeFiles = array_values(array_filter(
                (array) $ftpDisk->files($folder),
                fn (string $f): bool => $this->isAudioFile($f)
            ));
            $backupFiles = [];
            try {
                $backupFiles = array_values(array_filter(
                    (array) $ftpDisk->files($backupDir),
                    fn (string $f): bool => $this->isAudioFile($f)
                ));
            } catch (Throwable) {
                $backupFiles = [];
            }

            // Localizar el archivo real del episodio vigente en emisión activa o en respaldo
            $latestInActive = $this->findMatchingEpisodeFile($activeFiles, $expectedBaseName, $latestEpNum, $latestDate);
            $latestInBackup = $latestInActive === null
                ? $this->findMatchingEpisodeFile($backupFiles, $expectedBaseName, $latestEpNum, $latestDate)
                : null;

            // Protección estricta: si en emisión activa ya existe un archivo MÁS RECIENTE que $latestEpisode, abortar sin tocar nada
            foreach ($activeFiles as $af) {
                $identity = UploadRadiobossJob::extractEpisodeIdentity(basename($af));
                if ($latestDate && $identity['broadcast_date'] && $identity['broadcast_date'] > $latestDate) {
                    $this->warn("Protección activada: en emisión activa ya existe un archivo más reciente ('{$af}'). No se restaura nada.");
                    return self::SUCCESS;
                }
                if ($latestEpNum > 0 && $identity['episode_number'] && (int) $identity['episode_number'] > $latestEpNum) {
                    $this->warn("Protección activada: en emisión activa ya existe un episodio superior ('{$af}'). No se restaura nada.");
                    return self::SUCCESS;
                }
            }

            $activeAudioToArchive = array_values(array_filter(
                $activeFiles,
                fn (string $af): bool => $latestInActive === null || basename($af) !== basename($latestInActive)
            ));

            if ($latestInActive !== null && empty($activeAudioToArchive)) {
                $this->info("'{$master->nombre}' ya tiene únicamente su episodio vigente en emisión activa ({$latestInActive}).");
                return self::SUCCESS;
            }

            if ($latestInActive === null && $latestInBackup === null) {
                $this->warn("No se encontró el archivo del episodio vigente #{$latestEpisode->id} (Ep. {$latestEpNum}) ni en emisión activa ni en respaldo.");
                return self::FAILURE;
            }

            // Paso A: Si el episodio vigente está en respaldo, moverlo a emisión activa primero solo tras archivar anteriores
            if (! empty($activeAudioToArchive)) {
                $ftpDisk->makeDirectory($backupDir);
                foreach ($activeAudioToArchive as $oldFile) {
                    $target = $backupDir . '/' . basename($oldFile);
                    if ($ftpDisk->exists($target)) {
                        $target = $backupDir . '/' . pathinfo(basename($oldFile), PATHINFO_FILENAME) . '_' . date('Ymd_His') . '.mp3';
                    }
                    $this->line("  Trasladando episodio anterior ({$oldFile}) a respaldo: {$target}");
                    $ftpDisk->move($oldFile, $target);
                }
            }

            $finalActivePath = $latestInActive;
            if ($latestInActive === null && $latestInBackup !== null) {
                $finalActivePath = $folder . '/' . basename($latestInBackup);
                $this->line("  Restaurando episodio vigente ({$latestInBackup}) a emisión activa: {$finalActivePath}");
                $ftpDisk->move($latestInBackup, $finalActivePath);
            }

            if ($finalActivePath !== null) {
                $finalSize = null;
                try {
                    $finalSize = $ftpDisk->size($finalActivePath);
                } catch (Throwable) {
                }

                RadioProgram::withoutEvents(function () use ($latestEpisode, $finalActivePath, $finalSize, $latestInBackup): void {
                    $meta = array_merge((array) ($latestEpisode->radioboss_metadata ?? []), [
                        'status' => 'radioboss_verified',
                        'remote_path' => $finalActivePath,
                        'rotation_status' => 'complete',
                        'rotation_completed' => true,
                        'unrotated_legacy_files' => [],
                    ]);
                    if ($finalSize !== null) {
                        $meta['size'] = $finalSize;
                    }
                    if ($latestInBackup !== null) {
                        $meta['restored_at'] = now()->toIso8601String();
                    }

                    $latestEpisode->forceFill([
                        'radioboss_status' => 'radioboss_verified',
                        'enviado_radioboss' => true,
                        'radioboss_last_error' => null,
                        'status_message' => sprintf('Episodio %d verificado como único archivo activo en RadioBOSS.', (int) $latestEpisode->numero_episodio),
                        'radioboss_metadata' => $meta,
                    ])->saveQuietly();
                });
            }

            $this->info("✓ Carpeta activa normalizada para '{$master->nombre}': {$finalActivePath}");
            Log::info('RestoreSupersededEpisodeCommand: carpeta activa normalizada.', [
                'master_program_id' => $master->id,
                'episode_id' => $latestEpisode->id,
                'final_active_path' => $finalActivePath,
            ]);

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Error durante la operación FTP: ' . $e->getMessage());
            Log::error('RestoreSupersededEpisodeCommand: fallo durante operación FTP', ['exception' => $e]);
            return self::FAILURE;
        }
    }

    private function isAudioFile(string $path): bool
    {
        $fname = basename($path);
        $ext = strtolower(pathinfo($fname, PATHINFO_EXTENSION));

        return in_array($ext, ['mp3', 'm4a', 'aac', 'ogg', 'wav'], true)
            && ! str_starts_with($fname, '.tmp_')
            && ! str_ends_with($fname, '.part');
    }

    /**
     * @param  array<int, string>  $files
     */
    private function findMatchingEpisodeFile(array $files, ?string $expectedBaseName, int $episodeNumber, ?string $broadcastDate): ?string
    {
        if ($expectedBaseName !== null) {
            foreach ($files as $f) {
                if (strcasecmp(basename($f), $expectedBaseName) === 0) {
                    return $f;
                }
            }
        }

        foreach ($files as $f) {
            $identity = UploadRadiobossJob::extractEpisodeIdentity(basename($f));
            $numMatches = $episodeNumber > 0 && (int) ($identity['episode_number'] ?? 0) === $episodeNumber;
            $dateMatches = $broadcastDate !== null && ($identity['broadcast_date'] ?? null) === $broadcastDate;
            if ($numMatches && ($broadcastDate === null || $dateMatches)) {
                return $f;
            }
        }

        return null;
    }
}
