<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\RadioProgram;
use Illuminate\Console\Command;

class AuditPodcastDownloadExpirationCommand extends Command
{
    protected $signature = 'podcast:audit-download-expiration';

    protected $description = 'Lista en modo solo lectura los episodios históricos publicados que quedarían afectados si se aplicase la caducidad de 7 días.';

    public function handle(): int
    {
        $rows = RadioProgram::query()
            ->with('masterProgram')
            ->whereIn('editorial_status', [
                RadioProgram::EDITORIAL_STATUS_APPROVED,
                RadioProgram::EDITORIAL_STATUS_APPROVED_AUTONOMOUS,
            ])
            ->whereNull('first_published_at')
            ->orderByDesc('id')
            ->get();

        $withPublicDownload = $rows->where('allow_public_download', true)->values();

        $this->info(sprintf(
            'Episodios históricos publicados sin ventana de caducidad asignada: %d total (%d con descarga pública activa actualmente).',
            $rows->count(),
            $withPublicDownload->count()
        ));

        if ($rows->isEmpty()) {
            return self::SUCCESS;
        }

        $this->table(
            ['ID', 'Programa', 'Ep.', 'Título', 'Aprobado el', 'Descarga pública', 'Mayor de 7 días'],
            $rows->map(function (RadioProgram $ep): array {
                $refDate = $ep->editorial_approved_at ?? $ep->updated_at ?? $ep->created_at;
                $olderThan7d = $refDate ? $refDate->copy()->addDays(7)->isPast() : false;

                return [
                    $ep->id,
                    $ep->masterProgram?->nombre ?: $ep->titulo_programa,
                    $ep->numero_episodio,
                    \Illuminate\Support\Str::limit((string) ($ep->live_title ?: $ep->titulo_programa), 40),
                    $refDate?->format('Y-m-d H:i') ?? 'n/a',
                    $ep->allow_public_download ? 'SÍ' : 'no',
                    $olderThan7d ? 'SÍ (vencería)' : 'no (en plazo)',
                ];
            })->all()
        );

        return self::SUCCESS;
    }
}

