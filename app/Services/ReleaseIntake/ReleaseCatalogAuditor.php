<?php

declare(strict_types=1);

namespace App\Services\ReleaseIntake;

use App\Models\NewRelease;
use App\Services\ReleaseScheduleManager;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Auditoría integral en solo lectura del catálogo de Nuevos lanzamientos.
 * Detecta reseñas faltantes/crudas/duplicadas, contradicciones de hechos frente al correo original,
 * discrepancias de enlaces, mojibake, portadas ausentes, duplicados y problemas editoriales/embargo.
 */
class ReleaseCatalogAuditor
{
    private const MOJIBAKE_REGEX = '/(?:Ã¡|Ã©|Ã­|Ã³|Ãº|Ã±|Ã¼|Ã€|Ã‰|Ã“|â€|Â¿|Â¡|\x{FFFD}|&amp;#\d+;)/u';

    public function __construct(
        protected ReleaseBilingualReviewGenerator $reviewGenerator,
        protected ReleaseScheduleManager $scheduleManager,
        protected ReleaseEmailIntakeService $intakeService,
    ) {}

    /**
     * @param  Collection<int, NewRelease>  $releases
     * @return array{
     *     summary: array<string, int>,
     *     items: array<int, array<string, mixed>>,
     *     duplicates: array<string, array<int, array{id: int, slug: string}>>,
     *     non_public_breakdown: array<string, int>,
     *     non_public_items: array<int, array<string, mixed>>
     * }
     */
    public function auditCollection(Collection $releases, bool $verifyLinks = false): array
    {
        $duplicateBuckets = [];
        foreach ($releases as $release) {
            $key = $this->buildIdentityKey((string) $release->artist_name, (string) $release->title);
            if ($key === '|') {
                continue;
            }
            $duplicateBuckets[$key][] = [
                'id' => (int) $release->id,
                'slug' => (string) $release->slug,
            ];
        }

        $duplicates = array_filter(
            $duplicateBuckets,
            static fn (array $rows): bool => count($rows) > 1
        );

        $summary = [
            'total' => 0,
            'public_catalog' => 0,
            'non_public_or_deleted' => 0,
            'ok' => 0,
            'needs_translation_en' => 0,
            'needs_translation_es' => 0,
            'needs_both_reviews' => 0,
            'manual_review' => 0,
            'non_public' => 0,
            'with_incidents' => 0,
            'duplicate_groups' => count($duplicates),
        ];

        $items = [];
        $nonPublicBreakdown = [];
        $nonPublicItems = [];

        foreach ($releases as $release) {
            $key = $this->buildIdentityKey((string) $release->artist_name, (string) $release->title);
            $peers = array_values(array_filter(
                $duplicateBuckets[$key] ?? [],
                static fn (array $peer): bool => $peer['id'] !== (int) $release->id
            ));

            $audit = $this->auditRelease($release, $peers, $verifyLinks);
            $items[] = $audit;

            $summary['total']++;
            $summary[$audit['category']] = ($summary[$audit['category']] ?? 0) + 1;

            if ($audit['visibility_state'] === 'public_catalog') {
                $summary['public_catalog']++;
            } else {
                $summary['non_public_or_deleted']++;
                $state = (string) $audit['visibility_state'];
                $nonPublicBreakdown[$state] = ($nonPublicBreakdown[$state] ?? 0) + 1;
                $nonPublicItems[] = [
                    'id' => $audit['id'],
                    'slug' => $audit['slug'],
                    'artist_name' => $audit['artist_name'],
                    'title' => $audit['title'],
                    'visibility_state' => $state,
                    'is_trashed' => $audit['is_trashed'],
                    'deleted_at' => $audit['deleted_at'],
                    'review_status' => $audit['review_status'],
                    'security_status' => $audit['security_status'],
                    'is_active' => $audit['is_active'],
                    'show_in_feed' => $audit['show_in_feed'],
                    'released_at' => $audit['released_at'],
                    'has_es' => $audit['has_es'],
                    'has_en' => $audit['has_en'],
                    'incidents' => $audit['incidents'],
                ];
            }

            if ($audit['incidents'] !== [] || $audit['blocking_issues'] !== []) {
                $summary['with_incidents']++;
            }
        }

        ksort($nonPublicBreakdown);

        return [
            'summary' => $summary,
            'items' => $items,
            'duplicates' => $duplicates,
            'non_public_breakdown' => $nonPublicBreakdown,
            'non_public_items' => $nonPublicItems,
        ];
    }

    /**
     * @param  array<int, array{id: int, slug: string}>  $duplicatePeers
     * @return array<string, mixed>
     */
    public function auditRelease(NewRelease $release, array $duplicatePeers = [], bool $verifyLinks = false): array
    {
        $es = $release->cleanReviewEs();
        $en = $release->cleanReviewEn();
        $hasEs = $es !== '';
        $hasEn = $en !== '';

        $blocking = [];
        $incidents = [];

        // 1. Calidad de reseñas existentes (nunca inventar ni sobrescribir reseñas válidas)
        $esIssues = $hasEs ? $this->reviewGenerator->validateSingleReview($release, 'español', $es) : [];
        $enIssues = $hasEn ? $this->reviewGenerator->validateSingleReview($release, 'inglés', $en) : [];

        if ($esIssues !== [] || $enIssues !== []) {
            foreach (array_merge($esIssues, $enIssues) as $msg) {
                $blocking[] = 'review_issue: ' . $msg;
                $incidents[] = 'review_issue: ' . $msg;
            }
        }

        if ($hasEs && $hasEn && mb_strtolower($es) === mb_strtolower($en)) {
            $blocking[] = 'review_issue: Las reseñas en español e inglés son idénticas.';
            $incidents[] = 'review_issue: Las reseñas en español e inglés son idénticas.';
        }

        if ($hasEs && $hasEn && $esIssues === [] && $enIssues === []) {
            $pairCheck = $this->reviewGenerator->validateBilingualReviews(
                $release,
                $es,
                $en,
                trim((string) ($release->proposal_summary ?? ''))
            );
            foreach ($pairCheck['issues'] as $msg) {
                $blocking[] = 'review_issue: ' . $msg;
                $incidents[] = 'review_issue: ' . $msg;
            }
        }

        // 2. Concordancia entre artista, título, formato y fecha frente al material original
        $proposalSummary = trim((string) ($release->proposal_summary ?? ''));
        $sourceSubject = trim((string) ($release->source_subject ?? ''));
        $sanitizedSource = $this->reviewGenerator->sanitizeSourceMaterial($proposalSummary);
        $sourceForChecks = $sanitizedSource !== '' ? $sanitizedSource : $proposalSummary;

        $titleContradiction = $this->detectTitleContradiction((string) $release->title, $proposalSummary);
        if ($titleContradiction !== null) {
            $blocking[] = 'title_contradiction: ' . $titleContradiction;
            $incidents[] = 'title_contradiction: ' . $titleContradiction;
        }

        if (mb_strlen($proposalSummary) >= 60) {
            $artistNorm = $this->normalizeText((string) $release->artist_name);
            $haystackNorm = $this->normalizeText($proposalSummary . ' ' . $sourceSubject);
            if ($artistNorm !== '' && mb_strlen($artistNorm) >= 3 && ! str_contains($haystackNorm, $artistNorm)) {
                $msg = "El artista «{$release->artist_name}» no aparece en el material original guardado.";
                if (! $hasEs && ! $hasEn) {
                    $blocking[] = 'artist_mismatch_warning: ' . $msg;
                }
                $incidents[] = 'artist_mismatch_warning: ' . $msg;
            }
        }

        if ($proposalSummary !== '' || $sourceSubject !== '') {
            $detectedType = $this->intakeService->detectReleaseType($sourceSubject, $proposalSummary);
            $currentType = mb_strtolower(trim((string) ($release->release_type ?? '')));
            if ($currentType !== '' && $detectedType !== 'other' && $currentType !== $detectedType) {
                $incidents[] = "release_type_contradiction: Ficha indica '{$currentType}', pero el correo original sugiere '{$detectedType}'.";
            }
        }

        if ($release->released_at === null) {
            $incidents[] = 'unconfirmed_date: Sin fecha real confirmada (released_at NULL).';
        } elseif ($proposalSummary !== '' || $sourceSubject !== '') {
            try {
                $referenceDate = $release->received_at ?? $release->published_at ?? $release->created_at ?? now();
                $schedule = $this->scheduleManager->evaluateSchedule($sourceSubject, $proposalSummary, $referenceDate);
                $detectedDate = $schedule['musical_release_date'] instanceof Carbon
                    ? $schedule['musical_release_date']->toDateString()
                    : null;
                if ($detectedDate !== null && $detectedDate !== $release->released_at->toDateString()) {
                    $msg = "Fecha real {$release->released_at->toDateString()} difiere de la detectada en origen ({$detectedDate}).";
                    $blocking[] = 'date_contradiction: ' . $msg;
                    $incidents[] = 'date_contradiction: ' . $msg;
                }
            } catch (Throwable) {
            }
        }

        // 3. Enlaces, portada, codificación (mojibake) y duplicados
        $this->auditLinks($release, $verifyLinks, $incidents);

        $cover = trim((string) ($release->cover_image ?? ''));
        if ($cover === '' || str_contains(mb_strtolower($cover), 'placeholder')) {
            $incidents[] = 'missing_cover: Portada ausente o placeholder.';
        }

        foreach (['title' => $release->title, 'artist_name' => $release->artist_name, 'description' => $es, 'description_en' => $en] as $field => $val) {
            if (is_string($val) && $val !== '' && preg_match(self::MOJIBAKE_REGEX, $val)) {
                $incidents[] = "mojibake: Posibles caracteres dañados en {$field}.";
            }
        }

        if ($duplicatePeers !== []) {
            $peerLabels = array_map(
                static fn (array $p): string => "#{$p['id']} ({$p['slug']})",
                $duplicatePeers
            );
            $incidents[] = 'potential_duplicate: Coincide artista+título con ' . implode(', ', $peerLabels);
        }

        // 4. Estado editorial, visibilidad y embargo
        $isActive = (bool) $release->is_active;
        $securityStatus = trim((string) ($release->security_status ?? ''));
        $embargoActive = (bool) $release->is_embargo_active;
        $embargoFuture = $release->embargo_until === null || $release->embargo_until->isFuture();

        if ($isActive && $embargoActive && $embargoFuture) {
            $msg = 'Ficha activa mientras mantiene embargo vigente.';
            $blocking[] = 'active_embargo_visible: ' . $msg;
            $incidents[] = 'active_embargo_visible: ' . $msg;
        }

        if ($isActive && in_array($securityStatus, ['held_security', 'held_embargo', 'needs_review'], true)) {
            $msg = "Ficha activa con estado de seguridad pendiente ({$securityStatus}).";
            $blocking[] = 'active_with_security_hold: ' . $msg;
            $incidents[] = 'active_with_security_hold: ' . $msg;
        }

        // 5. Clasificación operativa y elegibilidad automática para lote
        $visibilityState = $this->resolveVisibilityState($release);
        $hasValidMaterial = mb_strlen($sourceForChecks) >= 25;
        $category = 'manual_review';
        $autoEligible = false;

        if ($visibilityState !== 'public_catalog') {
            $category = $blocking !== [] ? 'manual_review' : 'non_public';
        } elseif ($blocking === []) {
            if ($hasEs && $hasEn) {
                $category = 'ok';
            } elseif ($hasEs && ! $hasEn) {
                $category = 'needs_translation_en';
                $autoEligible = true;
            } elseif (! $hasEs && $hasEn) {
                $category = 'needs_translation_es';
                $autoEligible = true;
            } elseif ($hasValidMaterial) {
                $category = 'needs_both_reviews';
                $autoEligible = true;
            } else {
                $incidents[] = 'insufficient_material: Sin reseñas ni material original suficiente para redactar sin inventar.';
            }
        } elseif (! $hasEs && ! $hasEn && ! $hasValidMaterial) {
            $incidents[] = 'insufficient_material: Sin reseñas ni material original suficiente para redactar sin inventar.';
        }

        return [
            'id' => (int) $release->id,
            'slug' => (string) $release->slug,
            'title' => (string) $release->title,
            'artist_name' => (string) $release->artist_name,
            'release_type' => (string) ($release->release_type ?? ''),
            'released_at' => $release->released_at?->toDateString(),
            'published_at' => $release->published_at?->toDateTimeString(),
            'visibility_state' => $visibilityState,
            'is_trashed' => $release->trashed(),
            'deleted_at' => $release->deleted_at?->toDateTimeString(),
            'is_active' => $isActive,
            'show_in_feed' => (bool) $release->show_in_feed,
            'review_status' => (string) ($release->review_status ?? ''),
            'security_status' => $securityStatus,
            'is_embargo_active' => $embargoActive,
            'broadcast_approved' => (bool) ($release->broadcast_approved ?? false),
            'has_es' => $hasEs,
            'has_en' => $hasEn,
            'source_length' => mb_strlen($sourceForChecks),
            'category' => $category,
            'auto_eligible' => $autoEligible,
            'blocking_issues' => array_values(array_unique($blocking)),
            'incidents' => array_values(array_unique($incidents)),
        ];
    }

    public function resolveVisibilityState(NewRelease $release): string
    {
        if ($release->trashed()) {
            return 'trashed';
        }

        if ($release->isPubliclyAccessible()) {
            return (bool) $release->show_in_feed ? 'public_catalog' : 'hidden_from_feed';
        }

        $securityStatus = trim((string) ($release->security_status ?? ''));
        if ($securityStatus === 'held_security') {
            return 'held_security';
        }

        $embargoActive = (bool) $release->is_embargo_active
            && ($release->embargo_until === null || $release->embargo_until->isFuture());
        if ($securityStatus === 'held_embargo' || $embargoActive) {
            return 'held_embargo';
        }

        $reviewStatus = $release->effectiveReviewStatus();
        if ($reviewStatus === NewRelease::REVIEW_REJECTED) {
            return 'rejected';
        }

        if ($reviewStatus === NewRelease::REVIEW_PENDING) {
            return 'pending_review';
        }

        return 'inactive_draft';
    }

    /**
     * Detecta contradicciones claras de título frente al correo original
     * (por ejemplo, ficha/asunto "Heavy Metal Heroes" cuando el cuerpo menciona "Heavy Metal Kids").
     */
    public function detectTitleContradiction(string $title, string $rawSource): ?string
    {
        $cleanTitle = trim($title);
        $cleanBody = trim((string) preg_replace('/\s+/u', ' ', strip_tags($rawSource)));

        if ($cleanTitle === '' || mb_strlen($cleanBody) < 40) {
            return null;
        }

        $normTitle = $this->normalizeText($cleanTitle);
        $normBody = $this->normalizeText($cleanBody);

        if ($normTitle === '' || mb_strlen($normTitle) < 4 || str_contains($normBody, $normTitle)) {
            return null;
        }

        $titleWords = array_values(array_filter(explode(' ', $normTitle)));

        // Caso 1: frase vecina que comparte las primeras >= 2 palabras del título pero cambia la siguiente palabra
        if (count($titleWords) >= 3) {
            $prefixPattern = preg_quote($titleWords[0], '/') . '\s+' . preg_quote($titleWords[1], '/');
            if (preg_match('/\b(' . $prefixPattern . '\s+[^\s"\'«».,;:!?()\[\]]{2,})\b/iu', $cleanBody, $rawMatch)) {
                $candidateRaw = trim($rawMatch[1]);
                if ($this->normalizeText($candidateRaw) !== $normTitle) {
                    return "El título de la ficha («{$cleanTitle}») no aparece en el cuerpo del correo, que menciona «{$candidateRaw}».";
                }
            }

            if (preg_match('/\b(' . $prefixPattern . '\s+[a-z0-9]{2,})\b/u', $normBody, $variantMatch)) {
                $candidate = trim($variantMatch[1]);
                if ($candidate !== $normTitle) {
                    return "El título de la ficha («{$cleanTitle}») no aparece en el cuerpo del correo, que menciona «{$candidate}».";
                }
            }
        }

        // Caso 2: cita explícita de título tras "new/debut/second single/album/ep ..." distinta al título guardado
        if (preg_match('/\b(?:new|debut|second|third|lead|latest|upcoming)?\s*(?:single|album|ep|track|song|sencillo|tema|disco)\s*(?:titled|called|named|:)?\s*["\'«“]([^"\'»”]{3,80})["\'»”]/iu', $cleanBody, $quotedMatch)) {
            $quotedNorm = $this->normalizeText($quotedMatch[1]);
            if ($quotedNorm !== '' && $quotedNorm !== $normTitle && ! str_contains($normTitle, $quotedNorm)) {
                return "El título de la ficha («{$cleanTitle}») contradice el título citado en el correo («" . trim($quotedMatch[1]) . "»).";
            }
        }

        return null;
    }

    /**
     * @param  array<int, string>  $incidents
     */
    private function auditLinks(NewRelease $release, bool $verifyLinks, array &$incidents): void
    {
        foreach (['spotify_url', 'youtube_url', 'official_url', 'download_url'] as $field) {
            $url = trim((string) ($release->{$field} ?? ''));
            if ($url !== '' && filter_var($url, FILTER_VALIDATE_URL) === false) {
                $incidents[] = "malformed_{$field}: URL inválida en {$field}.";
            }
        }

        $spotify = trim((string) ($release->spotify_url ?? ''));
        if ($spotify !== '') {
            if (preg_match('~open\.spotify\.com/(?:user|artist)/~i', $spotify)) {
                $incidents[] = 'spotify_non_release_url: El enlace apunta a un perfil de usuario o artista en lugar de un lanzamiento.';
            } elseif (preg_match('~open\.spotify\.com/embed/~i', $spotify)) {
                $incidents[] = 'spotify_non_release_url: El enlace guardado utiliza formato embed de Spotify.';
            }

            if ($verifyLinks) {
                $this->verifyOembedMatch(
                    $release,
                    'https://open.spotify.com/oembed?url=' . urlencode($spotify),
                    'spotify_link_mismatch',
                    $incidents
                );
            }
        }

        $youtube = trim((string) ($release->youtube_url ?? ''));
        if ($verifyLinks && $youtube !== '') {
            if (preg_match('~youtube\.com/embed/([A-Za-z0-9_-]{11})~i', $youtube, $m)) {
                $youtube = 'https://www.youtube.com/watch?v=' . $m[1];
            }
            $this->verifyOembedMatch(
                $release,
                'https://www.youtube.com/oembed?format=json&url=' . urlencode($youtube),
                'youtube_link_mismatch',
                $incidents
            );
        }
    }

    /**
     * @param  array<int, string>  $incidents
     */
    private function verifyOembedMatch(NewRelease $release, string $oembedUrl, string $code, array &$incidents): void
    {
        try {
            $response = Http::timeout(8)->get($oembedUrl);
            if (! $response->successful()) {
                $incidents[] = "{$code}: oEmbed devolvió HTTP {$response->status()}.";

                return;
            }

            $data = $response->json();
            $oembedTitle = trim((string) (($data['title'] ?? '') . ' ' . ($data['author_name'] ?? '')));
            if ($oembedTitle === '') {
                return;
            }

            $normRemote = $this->normalizeText($oembedTitle);
            $normTitle = $this->normalizeText((string) $release->title);
            $normArtist = $this->normalizeText((string) $release->artist_name);

            $titleWords = array_values(array_filter(explode(' ', $normTitle), static fn (string $w): bool => mb_strlen($w) >= 3));
            $artistWords = array_values(array_filter(explode(' ', $normArtist), static fn (string $w): bool => mb_strlen($w) >= 3));

            $matches = ($normTitle !== '' && str_contains($normRemote, $normTitle))
                || ($normArtist !== '' && str_contains($normRemote, $normArtist));

            if (! $matches) {
                foreach (array_slice($titleWords, 0, 2) as $word) {
                    if (str_contains($normRemote, $word)) {
                        $matches = true;
                        break;
                    }
                }
            }
            if (! $matches) {
                foreach (array_slice($artistWords, 0, 2) as $word) {
                    if (str_contains($normRemote, $word)) {
                        $matches = true;
                        break;
                    }
                }
            }

            if (! $matches) {
                $displayTitle = trim((string) ($data['title'] ?? $oembedTitle));
                $incidents[] = "{$code}: El enlace apunta a «{$displayTitle}».";
            }
        } catch (Throwable $e) {
            $incidents[] = "{$code}: Error de verificación ({$e->getMessage()}).";
        }
    }

    private function buildIdentityKey(string $artist, string $title): string
    {
        return $this->normalizeText($artist) . '|' . $this->normalizeText($title);
    }

    private function normalizeText(string $value): string
    {
        $ascii = Str::ascii(mb_strtolower(trim($value)));
        $clean = (string) preg_replace('/[^a-z0-9]+/', ' ', $ascii);

        return trim((string) preg_replace('/\s+/', ' ', $clean));
    }
}
