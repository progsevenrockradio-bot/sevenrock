<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\RadioProgram;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Registro agregado de métricas públicas de podcasts.
 *
 * - Acumulados históricos: delivery_metadata.public_metrics (views_count, download_requests_count).
 * - Recuentos por día: tabla podcast_metric_daily (desde DAILY_TRACKING_SINCE).
 *
 * Cada acción se registra una sola vez en cada almacén; nunca se suman ambos almacenes
 * porque contabilizan la misma acción. No se guarda IP, usuario ni identificadores personales.
 */
class PodcastMetricRecorder
{
    public const METRIC_VIEW = 'view';
    public const METRIC_PLAY = 'play';
    public const METRIC_DOWNLOAD_REQUEST = 'download_request';

    /** Fecha en la que comenzó el registro diario (despliegue de esta funcionalidad). */
    public const DAILY_TRACKING_SINCE = '2026-11-30';

    /** @var array<string, array{0: string, 1: string}> */
    private const CUMULATIVE_KEYS = [
        self::METRIC_VIEW => ['views_count', 'last_viewed_at'],
        self::METRIC_DOWNLOAD_REQUEST => ['download_requests_count', 'last_download_requested_at'],
        self::METRIC_PLAY => ['plays_count', 'last_played_at'],
    ];

    public function record(RadioProgram $episode, string $metric): void
    {
        if (! array_key_exists($metric, self::CUMULATIVE_KEYS)) {
            return;
        }

        $this->incrementCumulative($episode, $metric);
        $this->incrementDaily($episode, $metric);
    }

    public static function dailyTrackingSince(): Carbon
    {
        return Carbon::parse(self::DAILY_TRACKING_SINCE, (string) config('app.timezone', 'UTC'))->startOfDay();
    }

    private function incrementCumulative(RadioProgram $episode, string $metric): void
    {
        try {
            [$counterKey, $timestampKey] = self::CUMULATIVE_KEYS[$metric];
            $metadata = is_array($episode->delivery_metadata) ? $episode->delivery_metadata : [];
            $metrics = is_array($metadata['public_metrics'] ?? null) ? $metadata['public_metrics'] : [];
            $metrics[$counterKey] = ((int) ($metrics[$counterKey] ?? 0)) + 1;
            $metrics[$timestampKey] = now()->toIso8601String();
            if ($metric === self::METRIC_PLAY && empty($metrics['plays_tracking_since'])) {
                $metrics['plays_tracking_since'] = self::DAILY_TRACKING_SINCE;
            }
            $metadata['public_metrics'] = $metrics;

            $episode->forceFill(['delivery_metadata' => $metadata])->saveQuietly();
        } catch (Throwable) {
            // La métrica nunca debe interrumpir la visualización, reproducción ni descarga pública
        }
    }

    private function incrementDaily(RadioProgram $episode, string $metric): void
    {
        try {
            if (! Schema::hasTable('podcast_metric_daily')) {
                return;
            }

            $date = now()->timezone((string) config('app.timezone', 'UTC'))->toDateString();
            $now = now();

            $updated = DB::table('podcast_metric_daily')
                ->where('radio_program_id', $episode->id)
                ->where('metric', $metric)
                ->where('metric_date', $date)
                ->increment('count', 1, ['updated_at' => $now]);

            if ($updated === 0) {
                try {
                    DB::table('podcast_metric_daily')->insert([
                        'radio_program_id' => $episode->id,
                        'master_program_id' => $episode->master_program_id,
                        'metric' => $metric,
                        'metric_date' => $date,
                        'count' => 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                } catch (Throwable) {
                    // Carrera con otra petición: la fila ya existe, incrementar
                    DB::table('podcast_metric_daily')
                        ->where('radio_program_id', $episode->id)
                        ->where('metric', $metric)
                        ->where('metric_date', $date)
                        ->increment('count', 1, ['updated_at' => $now]);
                }
            }
        } catch (Throwable) {
            // Silencioso: nunca romper la página pública
        }
    }
}

