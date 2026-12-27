<?php

namespace App\Console\Commands;

use App\Services\Editorial\EditorialSupervisorService;
use Illuminate\Console\Command;

class SuperviseEditorialPostsCommand extends Command
{
    protected $signature = 'editorial:supervise-posts {--limit= : Máximo de artículos a revisar en esta ronda} {--force : Reevaluar artículos aunque su huella no haya cambiado}';

    protected $description = 'Supervisa periódicamente publicaciones nuevas o modificadas sin alterar su contenido ni enviar avisos';

    public function handle(EditorialSupervisorService $supervisor): int
    {
        $limitOption = $this->option('limit');
        $limit = $limitOption !== null && $limitOption !== '' ? max(1, (int) $limitOption) : null;
        $force = (bool) $this->option('force');

        $result = $supervisor->run($limit, $force);

        $this->info(sprintf(
            'Supervisor editorial: estado=%s, revisados=%d, incidencias_nuevas=%d, omitidos_sin_cambios=%d, errores=%d',
            (string) ($result['status'] ?? 'unknown'),
            (int) ($result['reviewed_count'] ?? 0),
            (int) ($result['findings_created'] ?? 0),
            (int) ($result['skipped_unchanged'] ?? 0),
            (int) ($result['errors_count'] ?? 0),
        ));

        return self::SUCCESS;
    }
}

