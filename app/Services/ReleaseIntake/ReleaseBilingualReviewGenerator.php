<?php

declare(strict_types=1);

namespace App\Services\ReleaseIntake;

use App\Models\NewRelease;
use App\Services\AiParserManager;
use App\Services\AiUsageTracker;
use App\Services\EmailSafetyValidator;
use App\Support\ReleasePublicContentPolicy;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Genera y valida reseñas editoriales bilingües (Español / English) para lanzamientos
 * musicales sin inventar hechos, fechas ni biografías y evitando llamadas duplicadas a la IA.
 */
class ReleaseBilingualReviewGenerator
{
    private const MIN_REVIEW_LENGTH = 30;

    private const MIN_SOURCE_LENGTH = 25;

    /** @var array<int, string> */
    private const RAW_PROMO_MARKERS = [
        'for immediate release',
        'please do not share',
        'do not share before',
        'click here to unsubscribe',
        'unsubscribe',
        'manage preferences',
        'dear editor',
        'dear editors',
        'estimado editor',
        'estimados amigos',
        'please publish',
        'promo only',
        'press contact:',
        '["<p>',
    ];

    public function __construct(
        protected AiParserManager $aiManager,
        protected EmailSafetyValidator $safetyValidator,
    ) {}

    public function sanitizeSourceMaterial(string $rawText): string
    {
        $withBreaks = (string) preg_replace('/<\/(?:p|div|li|tr|h[1-6])>|<br\s*\/?>/iu', "\n", $rawText);
        $text = html_entity_decode(strip_tags($withBreaks), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace(["\r\n", "\r", "\xC2\xA0"], ["\n", "\n", ' '], $text);

        $lines = preg_split('/\n+/', $text) ?: [];
        $kept = [];

        foreach ($lines as $line) {
            $trimmed = trim((string) preg_replace('/\s+/u', ' ', $line));
            if ($trimmed === '' || preg_match('/^[-_*=]{3,}$/u', $trimmed)) {
                continue;
            }

            $trimmed = (string) preg_replace(
                '/(?:^|\s)(?:click\s+here\s+to\s+unsubscribe|to\s+unsubscribe\b|unsubscribe\s+from\b|manage\s+(?:your\s+)?preferences\b|update\s+subscription\s+preferences\b|you\s+are\s+receiving\s+this\s+email\s+because\b).*$/iu',
                '',
                $trimmed
            );
            $trimmed = trim($trimmed);
            if ($trimmed === '' || preg_match('/^unsubscribe\.?$/iu', $trimmed)) {
                continue;
            }

            $prefixPatterns = [
                '/^(?:for\s+immediate\s+release|press\s+release|nota\s+de\s+prensa|comunicado\s+de\s+prensa|promo\s+only)(?:\s*[:\-–—|•]+\s*|\s+|$)/iu',
                '/^(?:strictly\s+)?embargoed\s+until\b[^:\n.!?]{0,60}(?:[:\-–—.!?]\s*|$)/iu',
                '/^(?:please\s+)?do\s+not\s+(?:share|publish|post)\b[^:\n.!?]{0,80}(?:[:\-–—.!?]\s*|$)/iu',
                '/^(?:hi|hello|hey|greetings|dear|hola|buenas(?:\s+(?:tardes|d[ií]as|noches))?|buen\s+d[ií]a|saludos|estimad[oa]s?|querid[oa]s?)(?:\s+[^,!:.;?\n"«»()\[\]]{1,45})?(?:[,!:;–—]+\s*|\s+-\s+)/iu',
                '/^(?:hi|hello|hey|greetings|hola|buenas(?:\s+(?:tardes|d[ií]as|noches))?|buen\s+d[ií]a|saludos)(?:\s+(?:there|all|everyone|everybody|friends|team|folks|radio|editors?|amigos|equipo|todos|seven\s+rock\s+radio))?\.\s+/iu',
                '/^(?:hi|hello|hey|hola)\s+(?=(?:i\s+)?hope\s+(?:you|this)|esper(?:o|amos)\s+que)/iu',
                '/^(?:(?:i\s+)?hope\s+(?:you(?:\'re|\s+are)?|this\s+(?:email|message)\s+finds\s+you)\s+[^.!\n]{1,60}|esper(?:o|amos)\s+que\s+(?:est[eé][ns]?|todo\s+vaya)\s+[^.!\n]{1,60})[.!,;:]+\s*/iu',
                '/^(?:hi|hello|hey|greetings|dear(?:\s+[^.\n]{1,40})?|hola|buenas(?:\s+(?:tardes|d[ií]as|noches))?|buen\s+d[ií]a|saludos|estimad[oa]s?(?:\s+[^.\n]{1,40})?|querid[oa]s?(?:\s+[^.\n]{1,40})?)(?:\s+(?:there|all|everyone|everybody|friends|team|folks|radio|editors?|mediapartner|amigos|equipo|todos|seven\s+rock\s+radio))?\s*$/iu',
            ];

            for ($i = 0; $i < 6 && $trimmed !== ''; $i++) {
                $before = $trimmed;
                foreach ($prefixPatterns as $pattern) {
                    $trimmed = trim((string) preg_replace($pattern, '', $trimmed));
                    if ($trimmed === '') {
                        break;
                    }
                }
                if ($trimmed === $before) {
                    break;
                }
            }

            $trimmed = trim($trimmed);
            if ($trimmed !== '') {
                $kept[] = $trimmed;
            }
        }

        return trim((string) preg_replace('/\s+/u', ' ', implode(' ', $kept)));
    }

    public function buildContentHash(
        string $artist,
        string $title,
        ?string $releasedAt,
        string $sanitizedSource,
        string $releaseType = ''
    ): string {
        $normalized = implode('|', [
            mb_strtolower(trim($artist)),
            mb_strtolower(trim($title)),
            trim((string) $releasedAt),
            mb_strtolower(trim($releaseType)),
            mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $sanitizedSource))),
        ]);

        return hash('sha256', $normalized);
    }

    /**
     * @param  array<string, mixed>  $verifiedContext
     * @return array{
     *     status: string,
     *     review_es: ?string,
     *     review_en: ?string,
     *     content_hash: string,
     *     used_ai: bool,
     *     issues: array<int, string>,
     *     reason: ?string
     * }
     */
    public function generateForRelease(
        NewRelease $release,
        string $rawSourceText,
        array $verifiedContext = [],
        bool $force = false
    ): array {
        $artist = trim((string) ($verifiedContext['artist_name'] ?? $release->artist_name ?? ''));
        $title = trim((string) ($verifiedContext['title'] ?? $release->title ?? ''));
        $releaseType = trim((string) ($verifiedContext['release_type'] ?? $release->release_type ?? ''));
        $releasedAt = $verifiedContext['released_at'] ?? $release->released_at?->toDateString();
        $releasedAtStr = $releasedAt instanceof Carbon ? $releasedAt->toDateString() : (is_string($releasedAt) ? trim($releasedAt) : null);

        $sanitizedSource = $this->sanitizeSourceMaterial($rawSourceText);
        if ($sanitizedSource === '' && filled($release->proposal_summary)) {
            $sanitizedSource = $this->sanitizeSourceMaterial((string) $release->proposal_summary);
        }

        $contentHash = $this->buildContentHash($artist, $title, $releasedAtStr, $sanitizedSource, $releaseType);

        // 1. Conservar reseñas existentes válidas si no se fuerza regeneración y el material no ha sido rectificado
        if (! $force && $release->hasCompleteBilingualReviews()) {
            $storedHash = trim((string) ($release->review_content_hash ?? ''));
            if ($storedHash === '' || hash_equals($storedHash, $contentHash)) {
                $existingEs = $release->cleanReviewEs();
                $existingEn = $release->cleanReviewEn();
                $validation = $this->validateBilingualReviews($release, $existingEs, $existingEn, $sanitizedSource);
                if ($validation['valid']) {
                    return [
                        'status' => 'reused',
                        'review_es' => $existingEs,
                        'review_en' => $existingEn,
                        'content_hash' => $contentHash,
                        'used_ai' => false,
                        'issues' => [],
                        'reason' => null,
                    ];
                }
            }
        }

        // 2. Evitar llamadas repetidas a IA solo cuando coinciden identidad, hechos y hash de contenido
        if (! $force) {
            $cached = $this->findReusableReviewRecord($release, $contentHash, $artist, $title, $releasedAtStr, $releaseType);
            if ($cached !== null) {
                $cachedEs = $cached->cleanReviewEs();
                $cachedEn = $cached->cleanReviewEn();
                $validation = $this->validateBilingualReviews($release, $cachedEs, $cachedEn, $sanitizedSource);
                if ($validation['valid']) {
                    return [
                        'status' => 'reused',
                        'review_es' => $cachedEs,
                        'review_en' => $cachedEn,
                        'content_hash' => $contentHash,
                        'used_ai' => false,
                        'issues' => [],
                        'reason' => null,
                    ];
                }
            }
        }

        // 3. No inventar reseña si no existe material mínimo verificable
        if (mb_strlen($sanitizedSource) < self::MIN_SOURCE_LENGTH) {
            $reason = 'Material original insuficiente para redactar reseña bilingüe sin inventar datos.';

            return [
                'status' => 'insufficient_material',
                'review_es' => null,
                'review_en' => null,
                'content_hash' => $contentHash,
                'used_ai' => false,
                'issues' => [$reason],
                'reason' => $reason,
            ];
        }

        if (! $this->aiManager->hasAnyProvider()) {
            $reason = 'No hay proveedor de IA configurado o habilitado para redactar ambas reseñas.';

            return [
                'status' => 'failed',
                'review_es' => null,
                'review_en' => null,
                'content_hash' => $contentHash,
                'used_ai' => false,
                'issues' => [$reason],
                'reason' => $reason,
            ];
        }

        if (app(AiUsageTracker::class)->isDailyLimitReached()) {
            $reason = 'Límite diario global de llamadas a la IA alcanzado.';

            return [
                'status' => 'rate_limited',
                'review_es' => null,
                'review_en' => null,
                'content_hash' => $contentHash,
                'used_ai' => false,
                'issues' => [$reason],
                'reason' => $reason,
            ];
        }

        $prompt = $this->buildPrompt($artist, $title, $releaseType, $releasedAtStr, $sanitizedSource, $verifiedContext);
        $schema = [
            'type' => 'object',
            'properties' => [
                'review_es' => ['type' => 'string'],
                'review_en' => ['type' => 'string'],
            ],
            'required' => ['review_es', 'review_en'],
        ];

        $aiResult = $this->aiManager->generateStructured(
            $prompt,
            $schema,
            'release_bilingual_review',
            $release->source_message_id,
            $contentHash
        );

        if (! is_array($aiResult)) {
            $errorDetail = trim((string) ($this->aiManager->lastError ?? 'Respuesta vacía de IA'));
            $reason = 'Fallo al generar reseñas bilingües con IA: ' . Str::limit($errorDetail, 180);

            return [
                'status' => 'failed',
                'review_es' => null,
                'review_en' => null,
                'content_hash' => $contentHash,
                'used_ai' => true,
                'issues' => [$reason],
                'reason' => $reason,
            ];
        }

        $rawEs = $this->normalizeGeneratedText((string) ($aiResult['review_es'] ?? ''));
        $rawEn = $this->normalizeGeneratedText((string) ($aiResult['review_en'] ?? ''));
        $reviewEs = ReleasePublicContentPolicy::sanitizePublicReview($rawEs);
        $reviewEn = ReleasePublicContentPolicy::sanitizePublicReview($rawEn);

        $missingLangs = [];
        $shrunkByPolicy = false;
        if (mb_strlen($reviewEs) < self::MIN_REVIEW_LENGTH) {
            $missingLangs[] = 'español';
            if (mb_strlen($rawEs) >= self::MIN_REVIEW_LENGTH) {
                $shrunkByPolicy = true;
            }
        }
        if (mb_strlen($reviewEn) < self::MIN_REVIEW_LENGTH) {
            $missingLangs[] = 'inglés';
            if (mb_strlen($rawEn) >= self::MIN_REVIEW_LENGTH) {
                $shrunkByPolicy = true;
            }
        }

        if ($missingLangs !== []) {
            $langLabel = implode(' e ', $missingLangs);
            $reason = $shrunkByPolicy
                ? "La reseña en {$langLabel} quedó vacía o insuficiente tras aplicar la política de contenido público."
                : "Falta una reseña editorial válida en {$langLabel}.";

            return [
                'status' => 'failed',
                'review_es' => $reviewEs !== '' ? $reviewEs : null,
                'review_en' => $reviewEn !== '' ? $reviewEn : null,
                'content_hash' => $contentHash,
                'used_ai' => true,
                'issues' => [$reason],
                'reason' => $reason,
            ];
        }

        $validation = $this->validateBilingualReviews($release, $reviewEs, $reviewEn, $sanitizedSource);
        if (! $validation['valid']) {
            $reason = 'Reseñas bilingües rechazadas por control editorial: ' . implode('; ', $validation['issues']);

            return [
                'status' => 'failed',
                'review_es' => $reviewEs !== '' ? $reviewEs : null,
                'review_en' => $reviewEn !== '' ? $reviewEn : null,
                'content_hash' => $contentHash,
                'used_ai' => true,
                'issues' => $validation['issues'],
                'reason' => $reason,
            ];
        }

        return [
            'status' => 'ok',
            'review_es' => $reviewEs,
            'review_en' => $reviewEn,
            'content_hash' => $contentHash,
            'used_ai' => true,
            'issues' => [],
            'reason' => null,
        ];
    }

    /**
     * Genera únicamente el idioma faltante como traducción fiel de la reseña que se conserva
     * y valida la pareja final completa antes de devolverla.
     *
     * @return array{
     *     status: string,
     *     review_es: ?string,
     *     review_en: ?string,
     *     content_hash: string,
     *     used_ai: bool,
     *     issues: array<int, string>,
     *     reason: ?string
     * }
     */
    public function translateMissingLanguageForRelease(
        NewRelease $release,
        string $targetLang,
        bool $force = false
    ): array {
        $targetLang = strtolower(trim($targetLang));
        if (! in_array($targetLang, ['es', 'en'], true)) {
            $reason = "Idioma de traducción no soportado: {$targetLang}.";

            return [
                'status' => 'failed',
                'review_es' => null,
                'review_en' => null,
                'content_hash' => '',
                'used_ai' => false,
                'issues' => [$reason],
                'reason' => $reason,
            ];
        }

        $artist = trim((string) ($release->artist_name ?? ''));
        $title = trim((string) ($release->title ?? ''));
        $releaseType = trim((string) ($release->release_type ?? ''));
        $releasedAtStr = $release->released_at?->toDateString();

        $preservedEs = $release->cleanReviewEs();
        $preservedEn = $release->cleanReviewEn();
        $preservedSource = $targetLang === 'en' ? $preservedEs : $preservedEn;
        $contentHash = $this->buildContentHash($artist, $title, $releasedAtStr, $preservedSource, $releaseType);

        if ($preservedSource === '' || mb_strlen($preservedSource) < self::MIN_REVIEW_LENGTH) {
            $reason = 'No hay una reseña base suficiente para traducir el idioma faltante sin inventar contenido.';

            return [
                'status' => 'insufficient_material',
                'review_es' => $preservedEs !== '' ? $preservedEs : null,
                'review_en' => $preservedEn !== '' ? $preservedEn : null,
                'content_hash' => $contentHash,
                'used_ai' => false,
                'issues' => [$reason],
                'reason' => $reason,
            ];
        }

        if (! $force) {
            $cached = $this->findReusableReviewRecord($release, $contentHash, $artist, $title, $releasedAtStr, $releaseType);
            if ($cached !== null) {
                $candidateEs = $targetLang === 'en' ? $preservedEs : $cached->cleanReviewEs();
                $candidateEn = $targetLang === 'en' ? $cached->cleanReviewEn() : $preservedEn;
                $validation = $this->validateBilingualReviews($release, $candidateEs, $candidateEn, $preservedSource);
                if ($validation['valid']) {
                    return [
                        'status' => 'reused',
                        'review_es' => $candidateEs,
                        'review_en' => $candidateEn,
                        'content_hash' => $contentHash,
                        'used_ai' => false,
                        'issues' => [],
                        'reason' => null,
                    ];
                }
            }
        }

        if (! $this->aiManager->hasAnyProvider()) {
            $reason = 'No hay proveedor de IA configurado o habilitado para traducir el idioma faltante.';

            return [
                'status' => 'failed',
                'review_es' => $preservedEs !== '' ? $preservedEs : null,
                'review_en' => $preservedEn !== '' ? $preservedEn : null,
                'content_hash' => $contentHash,
                'used_ai' => false,
                'issues' => [$reason],
                'reason' => $reason,
            ];
        }

        if (app(AiUsageTracker::class)->isDailyLimitReached()) {
            $reason = 'Límite diario global de llamadas a la IA alcanzado.';

            return [
                'status' => 'rate_limited',
                'review_es' => $preservedEs !== '' ? $preservedEs : null,
                'review_en' => $preservedEn !== '' ? $preservedEn : null,
                'content_hash' => $contentHash,
                'used_ai' => false,
                'issues' => [$reason],
                'reason' => $reason,
            ];
        }

        $fieldKey = $targetLang === 'en' ? 'review_en' : 'review_es';
        $prompt = $this->buildTranslationPrompt($artist, $title, $releaseType, $releasedAtStr, $preservedSource, $targetLang);
        $schema = [
            'type' => 'object',
            'properties' => [
                $fieldKey => ['type' => 'string'],
            ],
            'required' => [$fieldKey],
        ];

        $aiResult = $this->aiManager->generateStructured(
            $prompt,
            $schema,
            'release_bilingual_translation_' . $targetLang,
            $release->source_message_id,
            $contentHash
        );

        if (! is_array($aiResult)) {
            $errorDetail = trim((string) ($this->aiManager->lastError ?? 'Respuesta vacía de IA'));
            $reason = 'Fallo al traducir la reseña conservada con IA: ' . Str::limit($errorDetail, 180);

            return [
                'status' => 'failed',
                'review_es' => $preservedEs !== '' ? $preservedEs : null,
                'review_en' => $preservedEn !== '' ? $preservedEn : null,
                'content_hash' => $contentHash,
                'used_ai' => true,
                'issues' => [$reason],
                'reason' => $reason,
            ];
        }

        $translatedText = ReleasePublicContentPolicy::sanitizePublicReview(
            $this->normalizeGeneratedText((string) ($aiResult[$fieldKey] ?? ''))
        );
        if (mb_strlen($translatedText) < self::MIN_REVIEW_LENGTH) {
            $langLabel = $targetLang === 'en' ? 'inglés' : 'español';
            $reason = "La reseña traducida en {$langLabel} quedó vacía o insuficiente tras aplicar la política de contenido público.";

            return [
                'status' => 'failed',
                'review_es' => $targetLang === 'es' ? null : ($preservedEs !== '' ? $preservedEs : null),
                'review_en' => $targetLang === 'en' ? null : ($preservedEn !== '' ? $preservedEn : null),
                'content_hash' => $contentHash,
                'used_ai' => true,
                'issues' => [$reason],
                'reason' => $reason,
            ];
        }

        $finalEs = $targetLang === 'en' ? $preservedEs : $translatedText;
        $finalEn = $targetLang === 'en' ? $translatedText : $preservedEn;

        $validation = $this->validateBilingualReviews($release, $finalEs, $finalEn, $preservedSource);
        if (! $validation['valid']) {
            $reason = 'Traducción rechazada por control editorial: ' . implode('; ', $validation['issues']);

            return [
                'status' => 'failed',
                'review_es' => $finalEs !== '' ? $finalEs : null,
                'review_en' => $finalEn !== '' ? $finalEn : null,
                'content_hash' => $contentHash,
                'used_ai' => true,
                'issues' => $validation['issues'],
                'reason' => $reason,
            ];
        }

        return [
            'status' => 'ok',
            'review_es' => $finalEs,
            'review_en' => $finalEn,
            'content_hash' => $contentHash,
            'used_ai' => true,
            'issues' => [],
            'reason' => null,
        ];
    }

    /**
     * Comprueba una reseña individual (longitud mínima, ausencia de texto promocional crudo y seguridad editorial).
     *
     * @return array<int, string>
     */
    public function validateSingleReview(NewRelease $release, string $langLabel, ?string $rawText): array
    {
        $issues = [];
        $text = $this->normalizeGeneratedText((string) ($rawText ?? ''));

        if ($text === '' || mb_strlen($text) < self::MIN_REVIEW_LENGTH) {
            return ["Falta una reseña válida en {$langLabel}."];
        }

        $lower = mb_strtolower($text);
        foreach (self::RAW_PROMO_MARKERS as $marker) {
            if (str_contains($lower, $marker)) {
                $issues[] = "La reseña en {$langLabel} contiene texto promocional o de plantilla sin editar ({$marker}).";
                break;
            }
        }

        $safety = $this->safetyValidator->validateEditorialSafety([
            'title' => (string) $release->title,
            'excerpt' => '',
            'content' => $text,
        ]);
        if (! ($safety['is_safe'] ?? false)) {
            $issues[] = "Seguridad editorial en {$langLabel}: " . implode(', ', (array) ($safety['violations'] ?? []));
        }

        foreach (ReleasePublicContentPolicy::detectPublicPolicyViolations($text) as $policyIssue) {
            $issues[] = "Política pública en {$langLabel}: {$policyIssue}";
        }

        if (mb_strlen(ReleasePublicContentPolicy::sanitizePublicReview($text)) < self::MIN_REVIEW_LENGTH) {
            $issues[] = "La reseña en {$langLabel} queda vacía o insuficiente tras aplicar la política de contenido público.";
        }

        return $issues;
    }

    /**
     * Comprueba que ambas reseñas son válidas, seguras y coherentes con los hechos del lanzamiento.
     *
     * @return array{valid: bool, issues: array<int, string>}
     */
    public function validateBilingualReviews(
        NewRelease $release,
        ?string $reviewEs,
        ?string $reviewEn,
        string $sourceContext = ''
    ): array {
        $issues = [];
        $es = $this->normalizeGeneratedText((string) ($reviewEs ?? ''));
        $en = $this->normalizeGeneratedText((string) ($reviewEn ?? ''));

        $issues = array_merge(
            $issues,
            $this->validateSingleReview($release, 'español', $es),
            $this->validateSingleReview($release, 'inglés', $en),
        );

        if ($es !== '' && $en !== '' && mb_strlen($es) >= self::MIN_REVIEW_LENGTH && mb_strlen($en) >= self::MIN_REVIEW_LENGTH && mb_strtolower($es) === mb_strtolower($en)) {
            $issues[] = 'Las reseñas en español e inglés son idénticas (falta traducción real).';
        }

        // Coherencia básica de fecha real: no introducir un año de lanzamiento incompatible con released_at ni inventado
        if ($release->released_at !== null && ($es !== '' || $en !== '')) {
            $expectedYear = (string) $release->released_at->year;
            $sourceHaystack = mb_strtolower($sourceContext . ' ' . (string) $release->proposal_summary . ' ' . (string) $release->source_subject);

            foreach (['español' => $es, 'inglés' => $en] as $langLabel => $text) {
                if ($text === '') {
                    continue;
                }

                if (preg_match_all('/\b(20\d{2})\b/', $text, $yearMatches)) {
                    foreach (array_unique($yearMatches[1]) as $mentionedYear) {
                        if ($mentionedYear !== $expectedYear && ! str_contains($sourceHaystack, $mentionedYear)) {
                            $issues[] = "Posible incoherencia de fecha en {$langLabel} (menciona {$mentionedYear} frente a {$expectedYear}).";
                            break;
                        }
                    }
                }
            }
        }

        // Paridad simétrica de años mencionados entre ambas versiones lingüísticas
        if ($es !== '' && $en !== '') {
            preg_match_all('/\b((?:19|20)\d{2})\b/', $es, $esYearMatches);
            preg_match_all('/\b((?:19|20)\d{2})\b/', $en, $enYearMatches);
            $esYears = array_values(array_unique($esYearMatches[1] ?? []));
            $enYears = array_values(array_unique($enYearMatches[1] ?? []));

            if (array_diff($esYears, $enYears) !== [] || array_diff($enYears, $esYears) !== []) {
                $issues[] = 'Incoherencia de años entre las reseñas en español e inglés.';
            }
        }

        return [
            'valid' => $issues === [],
            'issues' => array_values(array_unique($issues)),
        ];
    }

    private function findReusableReviewRecord(
        NewRelease $current,
        string $contentHash,
        string $artist,
        string $title,
        ?string $releasedAt,
        string $releaseType = ''
    ): ?NewRelease {
        if (! Schema::hasColumn('new_releases', 'description_en') || ! Schema::hasColumn('new_releases', 'review_content_hash')) {
            return null;
        }

        $normalizedArtist = mb_strtolower(trim($artist));
        $normalizedTitle = mb_strtolower(trim($title));
        $normalizedType = mb_strtolower(trim($releaseType));
        $normalizedHash = trim($contentHash);

        if ($normalizedArtist === '' || $normalizedTitle === '' || $normalizedHash === '') {
            return null;
        }

        $query = NewRelease::query()
            ->whereNotNull('description')
            ->where('description', '!=', '')
            ->whereNotNull('description_en')
            ->where('description_en', '!=', '')
            ->where('review_content_hash', $normalizedHash)
            ->whereRaw('LOWER(TRIM(artist_name)) = ?', [$normalizedArtist])
            ->whereRaw('LOWER(TRIM(title)) = ?', [$normalizedTitle]);

        if ($releasedAt !== null && trim($releasedAt) !== '') {
            $query->whereDate('released_at', trim($releasedAt));
        } else {
            $query->whereNull('released_at');
        }

        if ($normalizedType !== '') {
            $query->where(static function ($sub) use ($normalizedType): void {
                $sub->whereNull('release_type')
                    ->orWhereRaw('LOWER(TRIM(release_type)) = ?', [$normalizedType]);
            });
        }

        if ($current->exists) {
            $query->where('id', '!=', $current->id);
        }

        return $query->orderByDesc('id')->first();
    }

    private function buildTranslationPrompt(
        string $artist,
        string $title,
        string $releaseType,
        ?string $releasedAt,
        string $preservedSource,
        string $targetLang
    ): string {
        $targetLabel = $targetLang === 'en' ? 'inglés natural equivalente (`review_en`)' : 'español natural, directo y periodístico (`review_es`)';
        $sourceLabel = $targetLang === 'en' ? 'ESPAÑOL' : 'INGLÉS';
        $facts = [
            'Artista/Banda: ' . ($artist !== '' ? $artist : 'No especificado'),
            'Título: ' . ($title !== '' ? $title : 'No especificado'),
            'Formato: ' . ($releaseType !== '' ? $releaseType : 'No especificado'),
            'Fecha real de lanzamiento: ' . ($releasedAt ?: 'No confirmada'),
        ];
        $factsBlock = implode("\n- ", $facts);
        $sourceSnippet = Str::limit($preservedSource, 2800, '');

        return <<<PROMPT
Traduce con fidelidad absoluta la siguiente reseña editorial de Seven Rock Radio al {$targetLabel}.

REGLAS ESTRICTAS:
- Traduce ÚNICAMENTE el contenido de la reseña conservada en {$sourceLabel} que aparece abajo.
- Mantén exactamente los mismos hechos, fechas, artista, título, matices y tono editorial de Seven Rock Radio.
- Prohibido añadir datos externos, biografías, créditos, enlaces (Dropbox/Drive/WeTransfer/Bandcamp/YouTube/Spotify), correos de contacto, listados de redes ni instrucciones de descarga o escucha ("escucha el álbum completo en YouTube", etc.).

DATOS VERIFICADOS DE IDENTIDAD:
- {$factsBlock}

RESEÑA ORIGINAL CONSERVADA ({$sourceLabel}):
{$sourceSnippet}
PROMPT;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function buildPrompt(
        string $artist,
        string $title,
        string $releaseType,
        ?string $releasedAt,
        string $sanitizedSource,
        array $context
    ): string {
        $facts = [
            'Artista/Banda: ' . ($artist !== '' ? $artist : 'No especificado'),
            'Título: ' . ($title !== '' ? $title : 'No especificado'),
            'Formato: ' . ($releaseType !== '' ? $releaseType : 'No especificado'),
            'Fecha real de lanzamiento: ' . ($releasedAt ?: 'No confirmada'),
        ];

        if (! empty($context['spotify_url'])) {
            $facts[] = 'Spotify verificado: sí';
        }
        if (! empty($context['youtube_url'])) {
            $facts[] = 'YouTube verificado: sí';
        }
        if (! empty($context['official_url'])) {
            $facts[] = 'Enlace oficial verificado: ' . (string) $context['official_url'];
        }

        $factsBlock = implode("\n- ", $facts);
        $sourceSnippet = Str::limit($sanitizedSource, 2800, '');

        return <<<PROMPT
Redacta dos reseñas editoriales equivalentes para la ficha de Nuevos Lanzamientos de Seven Rock Radio:
1) `review_es`: en español natural, directo y periodístico (voz editorial de Seven Rock Radio).
2) `review_en`: en inglés natural equivalente, manteniendo exactamente los mismos hechos.

REGLAS ESTRICTAS:
- Usa ÚNICAMENTE los hechos verificados y el material limpio incluido abajo.
- Mantén idénticos artista, título, fechas y detalles en `review_es` y `review_en`.
- Prohibido inventar biografías, miembros de la banda, créditos de producción, reseñas/opiniones ni fechas no confirmadas.
- Prohibido incluir saludos ("Hola", "Hello", "Dear editor"), instrucciones de prensa ("FOR IMMEDIATE RELEASE", "unsubscribe", "promo only"), enlaces privados (Dropbox, Drive, WeTransfer, carpetas MP3/ZIP, press kits), menciones o enlaces a Bandcamp, listados de redes, correos de contacto, URLs sueltas ni frases tipo "escucha el álbum completo en YouTube".
- Adapta la extensión al material disponible (entre 1 y 3 párrafos breves y claros).

DATOS VERIFICADOS:
- {$factsBlock}

MATERIAL DE ORIGEN SANEADO:
{$sourceSnippet}
PROMPT;
    }

    private function normalizeGeneratedText(string $raw): string
    {
        $clean = html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $clean = str_replace(["\\r\\n", "\\r", "\\n", "\r\n", "\r"], "\n", $clean);
        $clean = (string) preg_replace("/\n{3,}/", "\n\n", $clean);

        return trim($clean);
    }
}

