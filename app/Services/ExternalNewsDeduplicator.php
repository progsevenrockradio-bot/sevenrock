<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\BandNewsBrief;
use App\Models\ExternalNewsIngestion;
use App\Models\NewRelease;
use App\Models\Post;
use App\Support\TextNormalizer;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Deduplicación compartida entre los buzones editoriales (sevenrockradio@gmail.com
 * y press.sevenrockradio@gmail.com), artículos (Post) y avisos breves (BandNewsBrief).
 */
class ExternalNewsDeduplicator
{
    /**
     * Calcula las huellas normalizadas compartidas para un mensaje entrante.
     *
     * @return array{
     *   normalized_content_hash: string,
     *   canonical_url: ?string,
     *   canonical_url_hash: ?string,
     *   is_generic_url: bool,
     *   entity_event_key: ?string,
     *   lock_key: string,
     * }
     */
    public function computeFingerprints(
        string $subject,
        string $cleanText,
        ?string $primaryUrl = null,
        ?string $bandName = null,
        ?string $releaseTitle = null,
        ?string $eventDate = null
    ): array {
        $normBody = TextNormalizer::normalizeSlug(preg_replace('/https?:\/\/\S+/i', '', $cleanText) ?? $cleanText);
        $normSubject = TextNormalizer::normalizeSlug(
            preg_replace('/^(?:re|rv|fwd|press\s+release|nota\s+de\s+prensa|comunicado)\s*[:\-–—]?\s*/iu', '', $subject) ?? $subject
        );

        $contentSeed = $normBody !== '' ? $normBody : $normSubject;
        $contentHash = hash('sha256', $contentSeed);

        $canonicalUrl = $this->canonicalizeUrl($primaryUrl);
        $isGenericUrl = $canonicalUrl !== null && $this->isGenericProfileUrl($canonicalUrl);
        // No deduplicar únicamente por URL genérica (web principal, perfil artista Spotify, canal YouTube)
        $dedupeUrl = ($canonicalUrl !== null && ! $isGenericUrl) ? $canonicalUrl : null;
        $canonicalUrlHash = $dedupeUrl !== null ? hash('sha256', $dedupeUrl) : null;

        $entityEventKey = $this->buildEntityEventKey($bandName, $releaseTitle, $eventDate, $normSubject);

        // Priorizar entity_event_key y luego contenido/URL específica para que dos noticias equivalentes
        // con enlaces distintos (p. ej. Spotify vs YouTube) compartan el mismo bloqueo atómico.
        $lockSeed = $entityEventKey ?? $canonicalUrlHash ?? $contentHash;
        $lockKey = 'external_news_dedupe:' . hash('sha256', $lockSeed);

        return [
            'normalized_content_hash' => $contentHash,
            'canonical_url'           => $dedupeUrl,
            'canonical_url_hash'      => $canonicalUrlHash,
            'is_generic_url'          => $isGenericUrl,
            'entity_event_key'        => $entityEventKey,
            'lock_key'                => $lockKey,
        ];
    }

    /**
     * Busca si el mensaje ya fue ingerido, publicado o convertido en aviso breve en cualquier buzón,
     * o si corresponde a un aviso breve previo ampliable a noticia completa.
     *
     * @param array<string, mixed> $fingerprints
     * @return array{
     *   status: string, // 'unique' | 'duplicate' | 'promote_brief' | 'same_mailbox_seen' | 'reevaluate_embargo'
     *   existing_ingestion: ?ExternalNewsIngestion,
     *   post: ?Post,
     *   brief: ?BandNewsBrief,
     *   reason: ?string,
     * }
     */
    public function checkShared(
        string $mailbox,
        string $normalizedMessageId,
        string $classification,
        array $fingerprints,
        string $subject
    ): array {
        // 1. Ya procesado exactamente en el mismo buzón con ese Message-ID
        //    Permite reevaluar deferred_limit, deferred_lock, failed y held_embargo ya vencido.
        $sameMailbox = ExternalNewsIngestion::query()
            ->where('mailbox', $mailbox)
            ->where('message_id', $normalizedMessageId)
            ->whereNotIn('result_status', ['deferred_limit', 'deferred_lock', 'failed'])
            ->first();

        if ($sameMailbox) {
            if ($sameMailbox->result_status === 'held_embargo' && $this->isEmbargoElapsedForIngestion($sameMailbox)) {
                return [
                    'status'             => 'reevaluate_embargo',
                    'existing_ingestion' => $sameMailbox,
                    'post'               => $sameMailbox->post_id ? Post::find($sameMailbox->post_id) : null,
                    'brief'              => $sameMailbox->band_news_brief_id ? BandNewsBrief::find($sameMailbox->band_news_brief_id) : null,
                    'reason'             => 'Embargo vencido; procede reevaluación para publicación.',
                ];
            }

            return [
                'status'             => 'same_mailbox_seen',
                'existing_ingestion' => $sameMailbox,
                'post'               => $sameMailbox->post_id ? Post::find($sameMailbox->post_id) : null,
                'brief'              => $sameMailbox->band_news_brief_id ? BandNewsBrief::find($sameMailbox->band_news_brief_id) : null,
                'reason'             => "Mensaje ya registrado previamente en el buzón {$mailbox}.",
            ];
        }

        $window = now()->subDays(30);
        $contentHash = (string) ($fingerprints['normalized_content_hash'] ?? '');
        $urlHash = $fingerprints['canonical_url_hash'] ?? null;
        $entityEventKey = $fingerprints['entity_event_key'] ?? null;
        $dedupeUrl = $fingerprints['canonical_url'] ?? null;

        // 2. Coincidencia compartida entre ambos buzones en external_news_ingestions
        $matchQuery = ExternalNewsIngestion::query()
            ->where('created_at', '>=', $window)
            ->whereIn('result_status', [
                'published_post',
                'published_brief',
                'held_review',
                'held_embargo',
                'held_security',
                'promoted_brief_to_post',
            ])
            ->where(function ($q) use ($contentHash, $urlHash, $entityEventKey): void {
                $q->where('normalized_content_hash', $contentHash);
                if ($urlHash !== null) {
                    $q->orWhere('canonical_url_hash', $urlHash);
                }
                if ($entityEventKey !== null) {
                    $q->orWhere('entity_event_key', $entityEventKey);
                }
            })
            ->orderBy('id');

        $existing = $matchQuery->first();
        if ($existing) {
            if ($classification === 'article' && $existing->band_news_brief_id !== null && $existing->post_id === null) {
                $brief = BandNewsBrief::find($existing->band_news_brief_id);
                if ($brief && $brief->promoted_post_id === null) {
                    return [
                        'status'             => 'promote_brief',
                        'existing_ingestion' => $existing,
                        'post'               => null,
                        'brief'              => $brief,
                        'reason'             => "Ampliación de aviso breve #{$brief->id} a artículo completo.",
                    ];
                }
            }

            return [
                'status'             => 'duplicate',
                'existing_ingestion' => $existing,
                'post'               => $existing->post_id ? Post::find($existing->post_id) : null,
                'brief'              => $existing->band_news_brief_id ? BandNewsBrief::find($existing->band_news_brief_id) : null,
                'reason'             => "Duplicado detectado respecto a recepción #{$existing->id} (buzón {$existing->mailbox}).",
            ];
        }

        // 3. Verificación directa contra BandNewsBrief activos ÚNICAMENTE cuando exista criterio real de identidad
        if (Schema::hasTable('band_news_briefs') && ($entityEventKey !== null || $dedupeUrl !== null)) {
            $briefMatch = BandNewsBrief::query()
                ->where('created_at', '>=', $window)
                ->whereNull('promoted_post_id')
                ->where(function ($q) use ($dedupeUrl, $entityEventKey): void {
                    if ($entityEventKey !== null) {
                        $q->where('entity_event_key', $entityEventKey);
                        if ($dedupeUrl !== null) {
                            $q->orWhere('link_url', $dedupeUrl);
                        }
                    } else {
                        $q->where('link_url', $dedupeUrl);
                    }
                })
                ->first();

            if ($briefMatch) {
                if ($classification === 'article') {
                    return [
                        'status'             => 'promote_brief',
                        'existing_ingestion' => null,
                        'post'               => null,
                        'brief'              => $briefMatch,
                        'reason'             => "Ampliación de aviso breve #{$briefMatch->id} a artículo completo.",
                    ];
                }

                return [
                    'status'             => 'duplicate',
                    'existing_ingestion' => null,
                    'post'               => null,
                    'brief'              => $briefMatch,
                    'reason'             => "Novedad ya publicada como aviso breve #{$briefMatch->id}.",
                ];
            }
        }

        // 4. Verificación contra Posts recientes cuando exista una URL específica no genérica
        if ($dedupeUrl !== null) {
            $postByUrl = Post::query()
                ->where('created_at', '>=', $window)
                ->where('source_url', $dedupeUrl)
                ->first();

            if ($postByUrl) {
                return [
                    'status'             => 'duplicate',
                    'existing_ingestion' => null,
                    'post'               => $postByUrl,
                    'brief'              => null,
                    'reason'             => "Publicación existente #{$postByUrl->id} con la misma URL específica de origen.",
                ];
            }
        }

        // 5. Verificación contra Nuevos Lanzamientos (NewRelease, p. ej. Gates Open #273, EDERNY #274)
        if (Schema::hasTable('new_releases') && ($entityEventKey !== null || $dedupeUrl !== null)) {
            $selectCols = array_values(array_intersect(
                ['id', 'artist_name', 'title', 'spotify_url', 'youtube_url', 'official_url', 'external_link_url', 'bandcamp_url'],
                Schema::getColumnListing('new_releases')
            ));
            $recentReleases = NewRelease::query()
                ->publiclyAccessible()
                ->get($selectCols);

            foreach ($recentReleases as $rel) {
                $relKey = Str::slug((string) $rel->artist_name . ' ' . (string) $rel->title, ' ');
                $entityNorm = $entityEventKey !== null ? Str::slug(str_replace([':', '|', '_'], ' ', $entityEventKey), ' ') : '';
                $sameEntity = $relKey !== '' && $entityNorm !== '' && ($relKey === $entityNorm || str_contains($entityNorm, $relKey));
                $sameUrl = $dedupeUrl !== null && in_array($dedupeUrl, array_filter([
                    $rel->spotify_url ?? null,
                    $rel->youtube_url ?? null,
                    $rel->official_url ?? null,
                    $rel->external_link_url ?? null,
                    $rel->bandcamp_url ?? null,
                ]), true);

                if ($sameEntity || $sameUrl) {
                    return [
                        'status'             => 'duplicate',
                        'existing_ingestion' => null,
                        'post'               => null,
                        'brief'              => null,
                        'new_release'        => $rel,
                        'reason'             => "Novedad ya registrada en Nuevos lanzamientos #{$rel->id} ({$rel->artist_name} - {$rel->title}).",
                    ];
                }
            }
        }

        return [
            'status'             => 'unique',
            'existing_ingestion' => null,
            'post'               => null,
            'brief'              => null,
            'reason'             => null,
        ];
    }

    /**
     * Ejecuta una sección crítica bajo bloqueo atómico sin repetir nunca el callback ante excepciones.
     *
     * - Si NO puede adquirirse el bloqueo (`LockTimeoutException`), devuelve `['acquired' => false, 'result' => null]`.
     * - Si el callback lanza una excepción durante el procesamiento, se propaga sin reintento ciego.
     *
     * @template T
     * @param callable(): T $callback
     * @return array{acquired: bool, result: T|null}
     */
    public function withLock(string $lockKey, callable $callback, int $ttlSeconds = 600, int $waitSeconds = 5): array
    {
        $lock = Cache::lock($lockKey, max(30, $ttlSeconds));

        try {
            $acquired = false;
            $result = $lock->block(max(0, $waitSeconds), function () use ($callback, &$acquired) {
                $acquired = true;

                return $callback();
            });

            return [
                'acquired' => $acquired,
                'result'   => $result,
            ];
        } catch (LockTimeoutException $e) {
            Log::info('ExternalNewsDeduplicator: bloqueo ocupado; aplazando sin doble ejecución.', [
                'lock_key' => $lockKey,
            ]);

            return [
                'acquired' => false,
                'result'   => null,
            ];
        }
    }

    public function isEmbargoElapsedForIngestion(ExternalNewsIngestion $ingestion): bool
    {
        if ($ingestion->band_news_brief_id !== null) {
            $brief = BandNewsBrief::find($ingestion->band_news_brief_id);
            $embargoUntilRaw = data_get($brief?->meta, 'embargo_until') ?? data_get($ingestion->details, 'embargo_until');
            if ($embargoUntilRaw) {
                try {
                    return Carbon::parse((string) $embargoUntilRaw)->lessThanOrEqualTo(now());
                } catch (\Throwable) {
                    return false;
                }
            }
        }

        if ($ingestion->post_id !== null) {
            $post = Post::with('sanitizedMeta')->find($ingestion->post_id);
            $until = $post?->sanitizedMeta?->embargo_until;
            if ($until !== null) {
                return $until->lessThanOrEqualTo(now());
            }
        }

        return false;
    }

    /**
     * Determina si una URL apunta únicamente a un perfil genérico o página raíz de banda
     * (insuficiente por sí sola para identificar de forma unívoca un lanzamiento o noticia).
     */
    public function isGenericProfileUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['host'])) {
            return true;
        }

        $host = strtolower((string) $parts['host']);
        if (str_starts_with($host, 'www.')) {
            $host = substr($host, 4);
        }
        $path = trim((string) ($parts['path'] ?? ''), '/');
        $query = (string) ($parts['query'] ?? '');

        if ($host === 'open.spotify.com' || $host === 'spotify.com') {
            return ! preg_match('#^(?:intl-[a-z-]+/)?(?:track|album|episode|show)/[A-Za-z0-9]+#i', $path);
        }

        if ($host === 'youtube.com' || $host === 'm.youtube.com') {
            return ! (str_starts_with($path, 'watch') || str_starts_with($path, 'shorts/') || str_starts_with($path, 'live/'));
        }

        if ($host === 'youtu.be') {
            return $path === '';
        }

        if (str_ends_with($host, '.bandcamp.com') || $host === 'bandcamp.com') {
            return ! preg_match('#^(?:track|album)/[^/]+#i', $path);
        }

        if (in_array($host, ['facebook.com', 'fb.com', 'instagram.com', 'x.com', 'twitter.com', 'tiktok.com', 'linktr.ee', 'taplink.cc'], true)) {
            return ! preg_match('#/(?:posts?|videos?|status|p|reel|track)/#i', '/' . $path);
        }

        // Sitio web genérico sin ruta de noticia/lanzamiento específica ni query identificativa
        if ($path === '' && $query === '') {
            return true;
        }

        return false;
    }

    public function canonicalizeUrl(?string $url): ?string
    {
        $url = trim((string) $url);
        if ($url === '' || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }

        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['host'])) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = strtolower((string) $parts['host']);
        if (str_starts_with($host, 'www.')) {
            $host = substr($host, 4);
        }
        $path = rtrim((string) ($parts['path'] ?? ''), '/');

        $queryStr = '';
        if (! empty($parts['query'])) {
            parse_str($parts['query'], $params);
            foreach (array_keys($params) as $k) {
                $lk = strtolower((string) $k);
                if (str_starts_with($lk, 'utm_') || in_array($lk, ['fbclid', 'gclid', 'si', 'mc_cid', 'mc_eid'], true)) {
                    unset($params[$k]);
                }
            }
            if ($params !== []) {
                ksort($params);
                $queryStr = '?' . http_build_query($params);
            }
        }

        return "{$scheme}://{$host}{$path}{$queryStr}";
    }

    public function buildEntityEventKey(?string $bandName, ?string $releaseTitle, ?string $eventDate, string $fallbackSubject): ?string
    {
        $normBand = $bandName ? TextNormalizer::normalizeSlug($bandName) : '';
        $normRelease = $releaseTitle ? TextNormalizer::normalizeSlug($releaseTitle) : '';
        $normDate = $eventDate ? TextNormalizer::normalizeSlug($eventDate) : '';

        if ($normBand !== '' && $normRelease !== '') {
            $key = $normBand . '|' . $normRelease . ($normDate !== '' ? '|' . $normDate : '');

            return Str::limit($key, 185, '');
        }

        if ($normBand !== '' && $fallbackSubject !== '') {
            return Str::limit($normBand . '|' . hash('sha1', $fallbackSubject), 185, '');
        }

        return null;
    }
}
