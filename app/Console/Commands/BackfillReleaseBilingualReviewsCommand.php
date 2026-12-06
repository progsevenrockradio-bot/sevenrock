<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\NewRelease;
use App\Services\AiUsageTracker;
use App\Services\ReleaseIntake\ReleaseBilingualReviewGenerator;
use App\Services\ReleaseIntake\ReleaseCatalogAuditor;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class BackfillReleaseBilingualReviewsCommand extends Command
{
    protected $signature = 'releases:backfill-bilingual-reviews
                            {--inventory : Lista fichas publicadas sin reseña ES y/o EN sin modificar nada}
                            {--audit : Auditoría completa del catálogo sin modificar base de datos}
                            {--include-all : Incluye borradores, pendientes, retenidas, embargadas y papelera en --audit}
                            {--with-trashed : Incluye también fichas eliminadas en --audit sin restaurarlas}
                            {--verify-links : Verifica enlaces Spotify/YouTube vía oEmbed en --audit (solo lectura)}
                            {--slug= : Procesa únicamente la ficha indicada por su slug}
                            {--dry-run : Muestra vista previa generada sin guardar en base de datos ni avanzar el cursor de aplicación}
                            {--apply : Guarda únicamente idiomas vacíos cuando exista material verificado suficiente}
                            {--apply-batch= : Aplica un archivo JSON exportado previamente sin llamar de nuevo a la IA}
                            {--limit=0 : Máximo de fichas accionables a procesar en el lote (0 = sin límite)}
                            {--after-id=0 : Reanuda a partir de un ID estricto ordenado ascendentemente (0 = usar --resume-file o inicio)}
                            {--resume-file= : Archivo JSON de estado con cursores separados por modo y alcance}
                            {--max-ai-calls=0 : Límite máximo de llamadas a IA por ejecución (0 = sin tope)}
                            {--only-mode=all : Filtra el lote: all|translate|generate}
                            {--log-file= : Ruta JSONL para registrar resultados e incidencias por ficha}
                            {--export-batch= : Exporta lote revisable JSON (ready_updates con snapshot + manual_review_incidents) sin escribir en BD}';

    protected $description = 'Audita el catálogo completo y prepara/aplica reseñas bilingües por lotes pequeños con cursores blindados y aplicación sin re-generar';

    public function handle(
        ReleaseBilingualReviewGenerator $generator,
        ReleaseCatalogAuditor $auditor
    ): int {
        if (! Schema::hasColumn('new_releases', 'description_en')) {
            $this->error('Falta ejecutar la migración de reseñas bilingües (description_en).');

            return self::FAILURE;
        }

        $includeAll = (bool) $this->option('include-all');
        $withTrashed = $includeAll || (bool) $this->option('with-trashed');
        $slug = trim((string) ($this->option('slug') ?? ''));
        $logFile = trim((string) ($this->option('log-file') ?? ''));
        $exportBatchPath = trim((string) ($this->option('export-batch') ?? ''));
        $applyBatchPath = trim((string) ($this->option('apply-batch') ?? ''));

        if ($applyBatchPath !== '') {
            $isPreview = (bool) $this->option('dry-run');

            return $this->applyReviewedBatch($applyBatchPath, $generator, $isPreview, $logFile);
        }

        $baseQuery = $this->option('audit') && $withTrashed
            ? NewRelease::withTrashed()
            : NewRelease::query();

        if (! $includeAll) {
            $baseQuery->publicCatalogBase();
        }
        if ($slug !== '') {
            $baseQuery->where('slug', $slug);
        }

        if ($this->option('audit')) {
            $auditReleases = (clone $baseQuery)->orderBy('id')->get();

            return $this->runAudit($auditReleases, $auditor, (bool) $this->option('verify-links'), $exportBatchPath);
        }

        if ($this->option('inventory')) {
            $invReleases = (clone $baseQuery)->orderByReleaseRecency()->get();

            return $this->renderInventory($invReleases, $generator);
        }

        $onlyMode = strtolower(trim((string) ($this->option('only-mode') ?? 'all')));
        if (! in_array($onlyMode, ['all', 'translate', 'generate'], true)) {
            $this->error("Valor inválido para --only-mode: {$onlyMode}. Usa all, translate o generate.");

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $dryRun = (bool) $this->option('dry-run') || ! $apply;
        $execMode = $dryRun ? 'dry-run' : 'apply';
        $currentScope = [
            'only_mode' => $onlyMode,
            'include_all' => $includeAll,
            'with_trashed' => $withTrashed,
            'slug' => $slug,
        ];

        $resumeFile = trim((string) ($this->option('resume-file') ?? ''));
        $existingResumeState = [];
        $afterId = max(0, (int) ($this->option('after-id') ?? 0));

        if ($resumeFile !== '' && is_file($resumeFile)) {
            $decodedResume = json_decode((string) file_get_contents($resumeFile), true);
            if (! is_array($decodedResume)) {
                $this->error("El archivo de reanudación está dañado o no contiene JSON válido: {$resumeFile}");

                return self::FAILURE;
            }
            $existingResumeState = $decodedResume;

            if ($afterId === 0) {
                $resolvedCursor = $this->resolveCursorForMode($decodedResume, $execMode, $currentScope);
                if (! $resolvedCursor['ok']) {
                    $this->error($resolvedCursor['error']);

                    return self::FAILURE;
                }
                $afterId = $resolvedCursor['last_id'];
            }
        }

        $allForDuplicates = ($includeAll ? NewRelease::query() : NewRelease::query()->publicCatalogBase())
            ->get(['id', 'slug', 'artist_name', 'title']);
        $duplicateIndex = $this->buildDuplicateIndex($allForDuplicates);

        $orderedQuery = (clone $baseQuery);
        if ($afterId > 0 || $resumeFile !== '') {
            if ($afterId > 0) {
                $orderedQuery->where('id', '>', $afterId);
            }
            $orderedQuery->orderBy('id');
        } else {
            $orderedQuery->orderByReleaseRecency();
        }

        $releases = $orderedQuery->get();

        $limit = max(0, (int) ($this->option('limit') ?? 0));
        $maxAiCalls = max(0, (int) ($this->option('max-ai-calls') ?? 0));

        $processed = 0;
        $updated = 0;
        $skippedComplete = 0;
        $separatedReview = 0;
        $aiCallsUsed = 0;
        $lastId = $afterId;
        $stoppedBy = null;
        $readyUpdates = [];
        $manualIncidents = [];
        $usageTracker = app(AiUsageTracker::class);

        foreach ($releases as $release) {
            if ($release->hasCompleteBilingualReviews()) {
                $skippedComplete++;
                $lastId = max($lastId, (int) $release->id);
                continue;
            }

            $peers = $this->findDuplicatePeers($duplicateIndex, $release);
            $audit = $auditor->auditRelease($release, $peers, false);

            if (! $audit['auto_eligible']) {
                $separatedReview++;
                $lastId = max($lastId, (int) $release->id);
                $incidentEntry = [
                    'id' => $release->id,
                    'slug' => $release->slug,
                    'artist_name' => $release->artist_name,
                    'title' => $release->title,
                    'release_type' => $release->release_type,
                    'released_at' => $release->released_at?->toDateString(),
                    'visibility_state' => $audit['visibility_state'],
                    'category' => $audit['category'],
                    'blocking_issues' => $audit['blocking_issues'],
                    'incidents' => $audit['incidents'],
                ];
                $manualIncidents[] = $incidentEntry;
                $this->warn("#{$release->id} {$release->artist_name} — {$release->title} [separada:{$audit['category']}]");
                $this->appendLogEntry($logFile, array_merge($incidentEntry, ['action' => 'separated_manual_review', 'used_ai' => false]));
                continue;
            }

            $isTranslate = in_array($audit['category'], ['needs_translation_en', 'needs_translation_es'], true);
            if (($onlyMode === 'translate' && ! $isTranslate) || ($onlyMode === 'generate' && $isTranslate)) {
                continue;
            }

            if ($limit > 0 && $processed >= $limit) {
                $stoppedBy = 'limit';
                break;
            }

            if ($maxAiCalls > 0 && $aiCallsUsed >= $maxAiCalls) {
                $stoppedBy = 'max_ai_calls';
                break;
            }

            if ($usageTracker->isDailyLimitReached()) {
                $stoppedBy = 'global_daily_ai_limit';
                $this->warn("Límite diario global de llamadas a IA alcanzado antes de procesar #{$release->id}; lote detenido de forma segura.");
                break;
            }

            $existingEs = $release->cleanReviewEs();
            $existingEn = $release->cleanReviewEn();

            if ($existingEs !== '' && $existingEn === '') {
                $result = $generator->translateMissingLanguageForRelease($release, 'en');
                $validationContext = $existingEs;
                $action = 'translate_en';
            } elseif ($existingEs === '' && $existingEn !== '') {
                $result = $generator->translateMissingLanguageForRelease($release, 'es');
                $validationContext = $existingEn;
                $action = 'translate_es';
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
                $action = 'generate_both';
            }

            if (! empty($result['used_ai'])) {
                $aiCallsUsed++;
            }

            if ($result['status'] === 'rate_limited') {
                $stoppedBy = 'global_daily_ai_limit';
                $this->warn("Detenido por límite diario global de IA en #{$release->id} sin avanzar cursor.");
                $this->appendLogEntry($logFile, [
                    'id' => $release->id,
                    'slug' => $release->slug,
                    'action' => $action,
                    'status' => 'rate_limited',
                    'used_ai' => false,
                ]);
                break;
            }

            $processed++;
            $lastId = max($lastId, (int) $release->id);

            $this->line(sprintf(
                '#%d %s — %s [%s/%s]',
                $release->id,
                $release->artist_name,
                $release->title,
                $action,
                $result['status']
            ));

            if (! in_array($result['status'], ['ok', 'reused'], true)) {
                $separatedReview++;
                $reason = $result['reason'] ?? 'material insuficiente';
                $this->warn('  Omitida sin inventar: ' . $reason);
                $manualIncidents[] = [
                    'id' => $release->id,
                    'slug' => $release->slug,
                    'artist_name' => $release->artist_name,
                    'title' => $release->title,
                    'category' => 'manual_review',
                    'blocking_issues' => [$reason],
                    'incidents' => array_values(array_unique(array_merge($audit['incidents'], [$reason]))),
                ];
                $this->appendLogEntry($logFile, [
                    'id' => $release->id,
                    'slug' => $release->slug,
                    'action' => $action,
                    'status' => $result['status'],
                    'used_ai' => (bool) ($result['used_ai'] ?? false),
                    'reason' => $reason,
                ]);
                continue;
            }

            $newEs = $existingEs !== '' ? $existingEs : (string) ($result['review_es'] ?? '');
            $newEn = $existingEn !== '' ? $existingEn : (string) ($result['review_en'] ?? '');

            $pairValidation = $generator->validateBilingualReviews($release, $newEs, $newEn, $validationContext);
            if (! $pairValidation['valid']) {
                $separatedReview++;
                $reason = implode('; ', $pairValidation['issues']);
                $this->warn('  Omitida por validación final de pareja: ' . $reason);
                $manualIncidents[] = [
                    'id' => $release->id,
                    'slug' => $release->slug,
                    'artist_name' => $release->artist_name,
                    'title' => $release->title,
                    'category' => 'manual_review',
                    'blocking_issues' => $pairValidation['issues'],
                    'incidents' => $pairValidation['issues'],
                ];
                $this->appendLogEntry($logFile, [
                    'id' => $release->id,
                    'slug' => $release->slug,
                    'action' => $action,
                    'status' => 'validation_rejected',
                    'used_ai' => (bool) ($result['used_ai'] ?? false),
                    'issues' => $pairValidation['issues'],
                ]);
                continue;
            }

            $readyUpdates[] = [
                'id' => $release->id,
                'slug' => $release->slug,
                'artist_name' => $release->artist_name,
                'title' => $release->title,
                'action' => $action,
                'description' => $newEs,
                'description_en' => $newEn,
                'review_content_hash' => $result['content_hash'],
                'original_snapshot' => $this->buildOriginalSnapshot($release),
                'warnings' => $audit['incidents'],
            ];

            if ($dryRun) {
                $this->line("  [ES] {$newEs}");
                $this->line("  [EN] {$newEn}");
                $this->appendLogEntry($logFile, [
                    'id' => $release->id,
                    'slug' => $release->slug,
                    'action' => $action,
                    'status' => 'dry_run_ready',
                    'used_ai' => (bool) ($result['used_ai'] ?? false),
                ]);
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
            $this->appendLogEntry($logFile, [
                'id' => $release->id,
                'slug' => $release->slug,
                'action' => $action,
                'status' => 'applied',
                'used_ai' => (bool) ($result['used_ai'] ?? false),
            ]);
        }

        if ($resumeFile !== '') {
            $cursors = is_array($existingResumeState['cursors'] ?? null) ? $existingResumeState['cursors'] : [];
            $cursors[$execMode] = [
                'last_id' => $lastId,
                'scope' => $currentScope,
                'updated_at' => now()->toIso8601String(),
                'processed' => $processed,
                'updated' => $updated,
                'skipped_complete' => $skippedComplete,
                'separated_review' => $separatedReview,
                'ai_calls_used' => $aiCallsUsed,
                'stopped_by' => $stoppedBy ?? 'end_of_range',
            ];

            $this->writeJsonFile($resumeFile, [
                'version' => 2,
                'last_mode' => $execMode,
                'apply_last_id' => (int) ($cursors['apply']['last_id'] ?? 0),
                'dry_run_last_id' => (int) ($cursors['dry-run']['last_id'] ?? 0),
                'cursors' => $cursors,
            ]);
        }

        if ($exportBatchPath !== '') {
            $this->writeJsonFile($exportBatchPath, [
                'generated_at' => now()->toIso8601String(),
                'mode' => $execMode,
                'scope' => $currentScope,
                'summary' => [
                    'processed' => $processed,
                    'updated' => $updated,
                    'skipped_complete' => $skippedComplete,
                    'separated_review' => $separatedReview,
                    'ai_calls_used' => $aiCallsUsed,
                    'last_id' => $lastId,
                    'stopped_by' => $stoppedBy ?? 'end_of_range',
                ],
                'ready_updates' => $readyUpdates,
                'manual_review_incidents' => $manualIncidents,
            ]);
        }

        $this->info(sprintf(
            'Proceso finalizado (%s): analizadas=%d, omitidas_completas=%d, separadas_revision=%d, actualizadas=%d, llamadas_ia=%d, cursor_%s=%d%s',
            $execMode,
            $processed,
            $skippedComplete,
            $separatedReview,
            $updated,
            $aiCallsUsed,
            str_replace('-', '_', $execMode),
            $lastId,
            $stoppedBy ? ", detenido_por={$stoppedBy}" : ''
        ));

        return self::SUCCESS;
    }

    /**
     * Resuelve el cursor únicamente para el modo actual y validando alcance exacto.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $currentScope
     * @return array{ok: bool, last_id: int, error: ?string}
     */
    private function resolveCursorForMode(array $state, string $execMode, array $currentScope): array
    {
        if (! isset($state['cursors'])) {
            $legacyMode = (string) ($state['mode'] ?? '');
            if ($legacyMode !== '' && $legacyMode !== $execMode) {
                return [
                    'ok' => false,
                    'last_id' => 0,
                    'error' => "No se puede reutilizar un cursor de modo '{$legacyMode}' para ejecutar '{$execMode}'.",
                ];
            }

            $legacyLastId = max(0, (int) ($state['last_id'] ?? 0));
            if ($legacyLastId > 0) {
                $legacyOnlyMode = (string) ($state['only_mode'] ?? 'all');
                if ($legacyOnlyMode !== $currentScope['only_mode']) {
                    return [
                        'ok' => false,
                        'last_id' => 0,
                        'error' => "Cursor incompatible: guardado con only_mode='{$legacyOnlyMode}', actual='{$currentScope['only_mode']}'.",
                    ];
                }
            }

            return ['ok' => true, 'last_id' => $legacyLastId, 'error' => null];
        }

        $cursorEntry = $state['cursors'][$execMode] ?? null;
        if (! is_array($cursorEntry) || (int) ($cursorEntry['last_id'] ?? 0) === 0) {
            return ['ok' => true, 'last_id' => 0, 'error' => null];
        }

        $storedScope = is_array($cursorEntry['scope'] ?? null) ? $cursorEntry['scope'] : [];
        foreach (['only_mode', 'include_all', 'with_trashed', 'slug'] as $key) {
            if (! array_key_exists($key, $storedScope) || $storedScope[$key] !== $currentScope[$key]) {
                $storedVal = var_export($storedScope[$key] ?? null, true);
                $currentVal = var_export($currentScope[$key], true);

                return [
                    'ok' => false,
                    'last_id' => 0,
                    'error' => "Cursor incompatible para '{$execMode}': '{$key}' guardado={$storedVal}, actual={$currentVal}. Usa otro --resume-file o indica --after-id explícito.",
                ];
            }
        }

        return ['ok' => true, 'last_id' => max(0, (int) $cursorEntry['last_id']), 'error' => null];
    }

    /**
     * Aplica un lote revisado exportado previamente con 0 llamadas a IA,
     * verificando identidad y que el contenido original no cambió desde la exportación.
     */
    private function applyReviewedBatch(
        string $batchPath,
        ReleaseBilingualReviewGenerator $generator,
        bool $isPreview,
        string $logFile
    ): int {
        if (! is_file($batchPath)) {
            $this->error("No existe el archivo de lote: {$batchPath}");

            return self::FAILURE;
        }

        $payload = json_decode((string) file_get_contents($batchPath), true);
        if (! is_array($payload) || ! is_array($payload['ready_updates'] ?? null)) {
            $this->error("Formato inválido en lote JSON (falta ready_updates): {$batchPath}");

            return self::FAILURE;
        }

        $applied = 0;
        $skippedComplete = 0;
        $rejected = 0;

        foreach ($payload['ready_updates'] as $item) {
            if (! is_array($item)) {
                $rejected++;
                continue;
            }

            $id = (int) ($item['id'] ?? 0);
            $expectedSlug = trim((string) ($item['slug'] ?? ''));
            $release = NewRelease::query()->where('id', $id)->first();

            if (! $release) {
                $rejected++;
                $this->warn("#{$id} ({$expectedSlug}) rechazada: ficha inexistente o en papelera.");
                $this->appendLogEntry($logFile, ['id' => $id, 'slug' => $expectedSlug, 'action' => 'apply_batch', 'status' => 'rejected_missing']);
                continue;
            }

            $sameIdentity = $release->slug === $expectedSlug
                && $this->identityKey((string) $release->artist_name, (string) $release->title)
                    === $this->identityKey((string) ($item['artist_name'] ?? ''), (string) ($item['title'] ?? ''));

            if (! $sameIdentity) {
                $rejected++;
                $this->warn("#{$id} rechazada por discordancia de identidad (slug/artista/título).");
                $this->appendLogEntry($logFile, ['id' => $id, 'slug' => $expectedSlug, 'action' => 'apply_batch', 'status' => 'rejected_identity_mismatch']);
                continue;
            }

            if ($release->hasCompleteBilingualReviews()) {
                $skippedComplete++;
                $this->line("#{$id} {$release->slug} omitida: ya cuenta con reseña bilingüe completa.");
                $this->appendLogEntry($logFile, ['id' => $id, 'slug' => $release->slug, 'action' => 'apply_batch', 'status' => 'skipped_complete']);
                continue;
            }

            $snapshot = $item['original_snapshot'] ?? null;
            if (! is_array($snapshot) || $snapshot !== $this->buildOriginalSnapshot($release)) {
                $rejected++;
                $this->warn("#{$id} {$release->slug} rechazada: el texto original o metadatos base cambiaron tras la vista previa.");
                $this->appendLogEntry($logFile, ['id' => $id, 'slug' => $release->slug, 'action' => 'apply_batch', 'status' => 'rejected_source_changed']);
                continue;
            }

            $existingEs = $release->cleanReviewEs();
            $existingEn = $release->cleanReviewEn();
            $finalEs = $existingEs !== '' ? $existingEs : trim((string) ($item['description'] ?? ''));
            $finalEn = $existingEn !== '' ? $existingEn : trim((string) ($item['description_en'] ?? ''));

            $validationContext = $existingEs !== ''
                ? $existingEs
                : ($existingEn !== '' ? $existingEn : $generator->sanitizeSourceMaterial((string) ($release->proposal_summary ?? '')));

            $validation = $generator->validateBilingualReviews($release, $finalEs, $finalEn, $validationContext);
            if (! $validation['valid']) {
                $rejected++;
                $this->warn("#{$id} {$release->slug} rechazada por validación editorial: " . implode('; ', $validation['issues']));
                $this->appendLogEntry($logFile, ['id' => $id, 'slug' => $release->slug, 'action' => 'apply_batch', 'status' => 'rejected_validation', 'issues' => $validation['issues']]);
                continue;
            }

            if ($isPreview) {
                $this->line("#{$id} {$release->slug} lista para aplicar desde lote (dry-run, 0 llamadas IA).");
                continue;
            }

            $contentHash = trim((string) ($item['review_content_hash'] ?? '')) ?: null;
            NewRelease::withoutEvents(static function () use ($release, $finalEs, $finalEn, $contentHash): void {
                $release->forceFill([
                    'description' => $finalEs,
                    'description_en' => $finalEn,
                    'review_content_hash' => $contentHash,
                    'review_generated_at' => $release->review_generated_at ?? now(),
                ])->save();
            });
            $applied++;
            $this->line("#{$id} {$release->slug} aplicada desde lote revisado (0 llamadas IA).");
            $this->appendLogEntry($logFile, ['id' => $id, 'slug' => $release->slug, 'action' => 'apply_batch', 'status' => 'applied', 'used_ai' => false]);
        }

        $this->info(sprintf(
            'Lote revisado finalizado (%s): aplicadas=%d, omitidas_completas=%d, rechazadas=%d, llamadas_ia=0',
            $isPreview ? 'dry-run' : 'apply-batch',
            $applied,
            $skippedComplete,
            $rejected
        ));

        return self::SUCCESS;
    }

    /**
     * @return array{
     *     description_sha256: string,
     *     description_en_sha256: string,
     *     proposal_summary_sha256: string,
     *     source_subject_sha256: string,
     *     released_at: ?string,
     *     release_type: string
     * }
     */
    private function buildOriginalSnapshot(NewRelease $release): array
    {
        return [
            'description_sha256' => hash('sha256', $release->cleanReviewEs()),
            'description_en_sha256' => hash('sha256', $release->cleanReviewEn()),
            'proposal_summary_sha256' => hash('sha256', trim((string) ($release->proposal_summary ?? ''))),
            'source_subject_sha256' => hash('sha256', trim((string) ($release->source_subject ?? ''))),
            'released_at' => $release->released_at?->toDateString(),
            'release_type' => (string) ($release->release_type ?? ''),
        ];
    }

    /**
     * @param  Collection<int, NewRelease>  $releases
     */
    private function runAudit(Collection $releases, ReleaseCatalogAuditor $auditor, bool $verifyLinks, string $exportBatchPath): int
    {
        $report = $auditor->auditCollection($releases, $verifyLinks);
        $summary = $report['summary'];

        $this->table(
            ['Total', 'Públicas', 'No púb./Elim.', 'OK (ES+EN)', 'Falta EN', 'Falta ES', 'Faltan ambas', 'Rev. manual', 'Con incidencias', 'Duplicados'],
            [[
                $summary['total'],
                $summary['public_catalog'],
                $summary['non_public_or_deleted'],
                $summary['ok'],
                $summary['needs_translation_en'],
                $summary['needs_translation_es'],
                $summary['needs_both_reviews'],
                $summary['manual_review'],
                $summary['with_incidents'],
                $summary['duplicate_groups'],
            ]]
        );

        if ($report['non_public_breakdown'] !== []) {
            $nonPublicRows = [];
            foreach ($report['non_public_breakdown'] as $state => $count) {
                $nonPublicRows[] = [$state, $count];
            }
            $this->table(['Estado no público / papelera', 'Cantidad'], $nonPublicRows);
        }

        $rows = [];
        foreach ($report['items'] as $item) {
            if ($item['category'] === 'ok' && $item['incidents'] === []) {
                continue;
            }
            $rows[] = [
                $item['id'],
                Str::limit($item['slug'], 34),
                $item['category'],
                $item['auto_eligible'] ? 'SI' : 'NO',
                $item['visibility_state'],
                Str::limit(implode(' | ', $item['incidents']), 80),
            ];
        }

        if ($rows !== []) {
            $this->table(['ID', 'Slug', 'Categoría', 'Auto', 'Visibilidad', 'Incidencias'], $rows);
        }

        if ($exportBatchPath !== '') {
            $ready = array_values(array_filter(
                $report['items'],
                static fn (array $item): bool => (bool) $item['auto_eligible']
            ));
            $manual = array_values(array_filter(
                $report['items'],
                static fn (array $item): bool => $item['category'] === 'manual_review' || ($item['visibility_state'] === 'public_catalog' && $item['incidents'] !== [])
            ));

            $this->writeJsonFile($exportBatchPath, [
                'generated_at' => now()->toIso8601String(),
                'mode' => 'audit_readonly',
                'summary' => $summary,
                'non_public_breakdown' => $report['non_public_breakdown'],
                'non_public_items' => $report['non_public_items'],
                'duplicates' => $report['duplicates'],
                'ready_candidates' => $ready,
                'manual_review_incidents' => $manual,
            ]);
        }

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, NewRelease>  $releases
     */
    private function renderInventory(Collection $releases, ReleaseBilingualReviewGenerator $generator): int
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

    /**
     * @param  Collection<int, NewRelease>  $releases
     * @return array<string, array<int, array{id: int, slug: string}>>
     */
    private function buildDuplicateIndex(Collection $releases): array
    {
        $buckets = [];
        foreach ($releases as $release) {
            $key = $this->identityKey((string) $release->artist_name, (string) $release->title);
            if ($key === '|') {
                continue;
            }
            $buckets[$key][] = [
                'id' => (int) $release->id,
                'slug' => (string) $release->slug,
            ];
        }

        return array_filter($buckets, static fn (array $items): bool => count($items) > 1);
    }

    /**
     * @param  array<string, array<int, array{id: int, slug: string}>>  $duplicateIndex
     * @return array<int, array{id: int, slug: string}>
     */
    private function findDuplicatePeers(array $duplicateIndex, NewRelease $release): array
    {
        $key = $this->identityKey((string) $release->artist_name, (string) $release->title);

        return array_values(array_filter(
            $duplicateIndex[$key] ?? [],
            static fn (array $peer): bool => $peer['id'] !== (int) $release->id
        ));
    }

    private function identityKey(string $artist, string $title): string
    {
        $normArtist = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9]+/', ' ', Str::ascii(mb_strtolower(trim($artist))))));
        $normTitle = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9]+/', ' ', Str::ascii(mb_strtolower(trim($title))))));

        return $normArtist . '|' . $normTitle;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function appendLogEntry(string $path, array $entry): void
    {
        if ($path === '') {
            return;
        }

        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $payload = array_merge(['ts' => now()->toIso8601String()], $entry);
        file_put_contents($path, json_encode($payload, JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function writeJsonFile(string $path, array $payload): void
    {
        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        file_put_contents($path, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL);
    }
}
