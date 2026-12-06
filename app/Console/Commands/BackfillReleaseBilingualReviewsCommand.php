<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\NewRelease;
use App\Services\ReleaseIntake\ReleaseBilingualReviewGenerator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class BackfillReleaseBilingualReviewsCommand extends Command
{
    protected $signature = 'releases:backfill-bilingual-reviews
                            {--inventory : Lista fichas publicadas sin reseña ES y/o EN sin modificar nada}
                            {--slug= : Procesa únicamente la ficha indicada por su slug}
                            {--dry-run : Muestra vista previa generada sin guardar en base de datos}
                            {--apply : Guarda únicamente idiomas vacíos cuando exista material verificado suficiente}';

    protected $description = 'Inventaría y prepara reseñas bilingües (Español / English) para fichas existentes sin sobrescribir reseñas guardadas';

    public function handle(ReleaseBilingualReviewGenerator $generator): int
    {
        if (! Schema::hasColumn('new_releases', 'description_en')) {
            $this->error('Falta ejecutar la migración de reseñas bilingües (description_en).');

            return self::FAILURE;
        }

        $query = NewRelease::query()
            ->publicCatalogBase()
            ->orderByReleaseRecency();

        $slug = trim((string) ($this->option('slug') ?? ''));
        if ($slug !== '') {
            $query->where('slug', $slug);
        }

        $releases = $query->get();

        if ($this->option('inventory')) {
            return $this->renderInventory($releases, $generator);
        }

        $apply = (bool) $this->option('apply');
        $dryRun = (bool) $this->option('dry-run') || ! $apply;

        $processed = 0;
        $updated = 0;
        $skipped = 0;

        foreach ($releases as $release) {
            if ($release->hasCompleteBilingualReviews()) {
                $skipped++;
                continue;
            }

            $processed++;
            $existingEs = $release->cleanReviewEs();
            $existingEn = $release->cleanReviewEn();

            if ($existingEs !== '' && $existingEn === '') {
                $result = $generator->translateMissingLanguageForRelease($release, 'en');
                $validationContext = $existingEs;
            } elseif ($existingEs === '' && $existingEn !== '') {
                $result = $generator->translateMissingLanguageForRelease($release, 'es');
                $validationContext = $existingEn;
            } else {
                $sourceText = $this->resolveSourceMaterial($release, $generator);
                $result = $generator->generateForRelease($release, $sourceText, [
                    'artist_name' => $release->artist_name,
                    'title' => $release->title,
                    'release_type' => $release->release_type,
                    'released_at' => $release->released_at?->toDateString(),
                    'spotify_url' => $release->spotify_url,
                    'youtube_url' => $release->youtube_url,
                    'official_url' => $release->official_url,
                ]);
                $validationContext = $generator->sanitizeSourceMaterial($sourceText);
            }

            $this->line(sprintf(
                '#%d %s — %s [%s]',
                $release->id,
                $release->artist_name,
                $release->title,
                $result['status']
            ));

            if (! in_array($result['status'], ['ok', 'reused'], true)) {
                $this->warn('  Omitida sin inventar: ' . ($result['reason'] ?? 'material insuficiente'));
                continue;
            }

            $newEs = $existingEs !== '' ? $existingEs : (string) ($result['review_es'] ?? '');
            $newEn = $existingEn !== '' ? $existingEn : (string) ($result['review_en'] ?? '');

            $pairValidation = $generator->validateBilingualReviews($release, $newEs, $newEn, $validationContext);
            if (! $pairValidation['valid']) {
                $this->warn('  Omitida por validación final de pareja: ' . implode('; ', $pairValidation['issues']));
                continue;
            }

            if ($dryRun) {
                $this->line("  [ES] {$newEs}");
                $this->line("  [EN] {$newEn}");
                continue;
            }

            NewRelease::withoutEvents(static function () use ($release, $newEs, $newEn, $result): void {
                $release->forceFill([
                    'description' => $newEs,
                    'description_en' => $newEn,
                    'review_content_hash' => $result['content_hash'],
                    'review_generated_at' => $release->review_generated_at ?? now(),
                ])->save();
            });
            $updated++;
        }

        $this->info(sprintf(
            'Proceso finalizado (%s): analizadas=%d, omitidas_completas=%d, actualizadas=%d',
            $dryRun ? 'dry-run' : 'apply',
            $processed,
            $skipped,
            $updated
        ));

        return self::SUCCESS;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, NewRelease>  $releases
     */
    private function renderInventory($releases, ReleaseBilingualReviewGenerator $generator): int
    {
        $rows = [];
        foreach ($releases as $release) {
            $existingEs = $release->cleanReviewEs();
            $existingEn = $release->cleanReviewEn();
            $hasEs = $existingEs !== '';
            $hasEn = $existingEn !== '';
            if ($hasEs && $hasEn) {
                continue;
            }

            if ($hasEs) {
                $sourceLength = mb_strlen($existingEs);
                $minRequired = 30;
            } elseif ($hasEn) {
                $sourceLength = mb_strlen($existingEn);
                $minRequired = 30;
            } else {
                $sanitizedSource = $generator->sanitizeSourceMaterial($this->resolveSourceMaterial($release, $generator));
                $sourceLength = mb_strlen($sanitizedSource);
                $minRequired = 25;
            }

            $rows[] = [
                $release->id,
                $release->slug,
                $release->title,
                $release->artist_name,
                $release->released_at?->toDateString() ?? 'sin_fecha',
                $hasEs ? 'OK' : 'FALTA',
                $hasEn ? 'OK' : 'FALTA',
                $sourceLength >= $minRequired ? 'Suficiente (' . $sourceLength . ' car.)' : 'Insuficiente',
            ];
        }

        if ($rows === []) {
            $this->info('Todas las fichas publicadas cuentan ya con reseña en Español e Inglés.');

            return self::SUCCESS;
        }

        $this->table(
            ['ID', 'Slug', 'Título', 'Artista', 'Lanzamiento', 'ES', 'EN', 'Material origen'],
            $rows
        );

        return self::SUCCESS;
    }

    private function resolveSourceMaterial(NewRelease $release, ReleaseBilingualReviewGenerator $generator): string
    {
        $proposalSummary = trim((string) ($release->proposal_summary ?? ''));
        if ($proposalSummary !== '' && mb_strlen($generator->sanitizeSourceMaterial($proposalSummary)) >= 25) {
            return $proposalSummary;
        }

        $parts = array_filter([
            $proposalSummary,
            trim((string) ($release->source_subject ?? '')),
        ]);

        return implode("\n\n", $parts);
    }
}

