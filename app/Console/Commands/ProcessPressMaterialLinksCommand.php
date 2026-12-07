<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\PressMaterialLink;
use App\Services\PressMaterials\PressMaterialDownloadService;
use App\Services\PressMaterials\PressMaterialTelegramNotifier;
use Illuminate\Console\Command;

class ProcessPressMaterialLinksCommand extends Command
{
    protected $signature = 'press-materials:process
        {--limit=10 : Máximo de enlaces elegibles por ronda (sin descargas masivas)}
        {--link-id= : ID específico de enlace de material de prensa a procesar}
        {--notify : Enviar resumen editorial único en Telegram si hay enlaces que requieren atención}
        {--force : Ignorar bandera desactivada (solo pruebas/ejecución manual explícita)}
        {--dry-run : Simular sin realizar descargas HTTP ni cambiar estado}';

    protected $description = 'Procesa de forma acotada y privada los enlaces de material de prensa registrados, sin usar IA ni tocar catálogos históricos.';

    public function handle(
        PressMaterialDownloadService $downloadService,
        PressMaterialTelegramNotifier $telegramNotifier,
    ): int {
        $force = (bool) $this->option('force');
        $dryRun = (bool) $this->option('dry-run');
        $linkId = $this->option('link-id');

        if ($linkId !== null && $linkId !== '') {
            $link = PressMaterialLink::query()->find((int) $linkId);
            if ($link === null) {
                $this->error("Enlace #{$linkId} no encontrado.");

                return self::FAILURE;
            }

            $res = $downloadService->processLink($link, force: $force, dryRun: $dryRun);
            $this->line(json_encode([
                'id' => $link->id,
                'provider' => $link->provider,
                'status' => $res['status'],
                'reason' => $res['reason'],
            ], JSON_UNESCAPED_UNICODE));
        } else {
            $limit = max(1, min(25, (int) $this->option('limit')));
            $summary = $downloadService->processBatch($limit, force: $force, dryRun: $dryRun);

            $this->info(sprintf(
                'Material de prensa (%s): procesados=%d, descargados=%d, reintentos=%d, atención=%d',
                (string) ($summary['status'] ?? 'ok'),
                (int) ($summary['processed'] ?? 0),
                (int) ($summary['downloaded'] ?? 0),
                (int) ($summary['retry_scheduled'] ?? 0),
                (int) ($summary['attention_required'] ?? 0)
            ));
        }

        if ($this->option('notify') && ! $dryRun) {
            $tg = $telegramNotifier->sendPendingAttentionSummary(force: $force);
            $this->line(sprintf(
                'Telegram editorial: enviado=%s, enlaces=%d (%s)',
                ! empty($tg['sent']) ? 'sí' : 'no',
                (int) ($tg['count'] ?? 0),
                (string) ($tg['reason'] ?? '')
            ));
        }

        return self::SUCCESS;
    }
}
