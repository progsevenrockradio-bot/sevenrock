<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RadioArtist;
use App\Models\Song;
use App\Models\NewRelease;
use App\Support\BandProfileMatcher;
use App\Support\BandInfoResolver;
use App\Support\LyricsResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class BandInfoController extends Controller
{
    public function __construct(
        private readonly BandInfoResolver $resolver,
        private readonly LyricsResolver $lyricsResolver,
        private readonly BandProfileMatcher $matcher,
    )
    {
    }

    public function show(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'artist' => ['nullable', 'string', 'max:255'],
            'title' => ['nullable', 'string', 'max:255'],
        ]);

        $artist = trim((string) ($validated['artist'] ?? ''));
        $title = trim((string) ($validated['title'] ?? ''));
        [$artist, $title] = $this->normalizeTrackContext($artist, $title);

        // Si estamos en entorno local y hay simulación activa con datos de banda simulados
        if (app()->environment('local') && \Illuminate\Support\Facades\Cache::has('dev_player_simulated_status')) {
            $sim = \Illuminate\Support\Facades\Cache::get('dev_player_simulated_status');
            if (is_array($sim) && !empty($sim['track']) && !empty($sim['track']['band_info'])) {
                $simTrack = $sim['track'];
                $simArtist = trim((string) ($simTrack['artist'] ?? ''));
                if ($artist === '' || mb_strtolower($artist) === mb_strtolower($simArtist)) {
                    return response()->json([
                        'success' => true,
                        'data' => [
                            'summary' => $simTrack['band_info'] ?? '',
                            'biography' => $simTrack['band_biography'] ?? $simTrack['band_info'] ?? '',
                            'biography_source' => $simTrack['band_biography_source'] ?? 'editorial',
                            'thumbnail' => $simTrack['band_thumbnail'] ?? $simTrack['cover'] ?? '',
                            'logo_path' => '',
                            'country' => $simTrack['band_country'] ?? '',
                            'genre' => $simTrack['band_genre'] ?? '',
                            'members_count' => null,
                            'status' => $simTrack['band_status'] ?? '',
                            'labels' => '',
                            'social_links' => [],
                            'formed_year' => $simTrack['band_founded_year'] ?? null,
                            'formed_label' => $simTrack['band_founded_label'] ?? '',
                            'facts' => [],
                            'lyrics' => $simTrack['lyrics'] ?? '',
                        ],
                    ]);
                }
            }
        }

        if (($artist === '' && $title === '') || $this->isProgramOrHost($artist, $title)) {
            return response()->json([
                'success' => true,
                'data' => [
                    'summary' => 'No hay información ampliada disponible en este momento.',
                    'thumbnail' => '',
                    'logo_path' => '',
                    'country' => '',
                    'genre' => '',
                    'members_count' => null,
                    'status' => '',
                    'labels' => '',
                    'social_links' => [],
                    'formed_year' => null,
                    'formed_label' => '',
                    'facts' => [],
                    'biography' => '',
                    'biography_source' => 'none',
                    'lyrics' => '',
                ],
            ]);
        }

        $lyrics = '';
        $bandProfile = null;

        // Lookup in NewReleases FIRST (Multimedia Hub tracks bypass all external APIs)
        $newRelease = null;
        if ($title !== '' && $artist !== '') {
            $newRelease = NewRelease::query()
                ->where('is_active', true)
                ->whereRaw('LOWER(title) = ?', [mb_strtolower($title)])
                ->whereRaw('LOWER(artist_name) = ?', [mb_strtolower($artist)])
                ->first();
        }
        if (!$newRelease && $title !== '') {
            $newRelease = NewRelease::query()
                ->where('is_active', true)
                ->whereRaw('LOWER(title) = ?', [mb_strtolower($title)])
                ->first();
        }

        if ($newRelease) {
            // For Multimedia Hub tracks: start from a completely clean payload,
            // never call external APIs (Last.fm, Discogs, etc.)
            $payload = [
                'summary'          => '',
                'biography'        => '',
                'biography_source' => 'real',
                'thumbnail'        => '',
                'logo_path'        => '',
                'country'          => '',
                'genre'            => '',
                'members_count'    => null,
                'status'           => '',
                'labels'           => '',
                'social_links'     => [],
                'formed_year'      => null,
                'formed_label'     => '',
                'facts'            => [],
                'lyrics'           => '',
            ];
            if ($newRelease->description && trim((string) $newRelease->description) !== '') {
                $payload['summary']   = $this->formatSummaryText((string) $newRelease->description);
                $payload['biography'] = $payload['summary'];
            }
            if ($newRelease->cover_image) {
                $payload['thumbnail'] = $newRelease->cover_image_url;
            }
            $socials = [];
            if ($newRelease->spotify_url) {
                $socials[] = ['label' => 'Spotify', 'url' => $newRelease->spotify_url];
            }
            if ($newRelease->youtube_url) {
                $socials[] = ['label' => 'YouTube', 'url' => $newRelease->youtube_url];
            }
            if (!empty($socials)) {
                $payload['social_links'] = $socials;
            }
        } else {
            // Regular radio track: use the external resolver (Last.fm / Discogs)
            $payload = $this->resolver->resolve($artist);
        }

        try {
            $songMatchesArtist = false;
            $bandProfile = null;

            if ($newRelease) {
                // Multimedia Hub track — never expose formed_year or external metadata
                $song = null;
                $bandProfile = $newRelease->radioArtist;
                if ($bandProfile) {
                    // Only use the artist image if the release itself has no cover
                    if (empty($payload['thumbnail'])) {
                        $payload['thumbnail'] = $bandProfile->normalizedImageUrl() ?: '';
                    }
                    // Merge social links but never overwrite Spotify/YouTube already set
                    if (empty($payload['social_links'])) {
                        $payload['social_links'] = $bandProfile->official_links ?: [];
                    }
                }
                // Always clear year — we never show founding date for catalog releases
                $payload['formed_year']  = null;
                $payload['formed_label'] = '';
            } else {
                $song = $this->resolveSong($artist, $title);
                if ($song && $artist === '') {
                    $artist = trim((string) $song->artist);
                }
                $songMatchesArtist = $song ? $this->songArtistMatchesLookup($song, $artist) : false;
                $songBandProfileMatchesArtist = $song?->bandProfile
                    ? $this->bandProfileMatchesArtist($song->bandProfile, $artist)
                    : true;

                if ($songMatchesArtist && $songBandProfileMatchesArtist && $song?->band_info && trim((string) $song->band_info) !== '' && ! $this->isFallbackSummary((string) $song->band_info, $artist)) {
                    $payload['summary'] = $this->formatSummaryText((string) $song->band_info);
                    $bioPayload = $this->resolveBiographyPayload($song?->bandProfile, (string) $payload['summary']);
                    $payload['biography'] = $bioPayload['biography'];
                    $payload['biography_source'] = $bioPayload['biography_source'];
                } elseif ($songMatchesArtist && $songBandProfileMatchesArtist && $song?->bandProfile) {
                    $bandProfile = $song->bandProfile;
                    $payload['summary'] = $this->formatSummaryText((string) ($song->bandProfile->editorial_summary ?: $song->bandProfile->biography ?: $payload['summary']));
                    $bioPayload = $this->resolveBiographyPayload($song->bandProfile, (string) $payload['summary']);
                    $payload['biography'] = $bioPayload['biography'];
                    $payload['biography_source'] = $bioPayload['biography_source'];
                    $payload['thumbnail'] = $song->bandProfile->normalizedImageUrl() ?: $payload['thumbnail'];
                    $payload['social_links'] = $song->bandProfile->official_links ?: $payload['social_links'];
                } else {
                    $bandProfile = $this->resolveBandProfile($artist);
                    if ($bandProfile) {
                        $payload['summary'] = $this->formatSummaryText((string) ($bandProfile->editorial_summary ?: $bandProfile->biography ?: $payload['summary']));
                        $bioPayload = $this->resolveBiographyPayload($bandProfile, (string) $payload['summary']);
                        $payload['biography'] = $bioPayload['biography'];
                        $payload['biography_source'] = $bioPayload['biography_source'];
                        $payload['thumbnail'] = $bandProfile->normalizedImageUrl() ?: $payload['thumbnail'];
                        $payload['social_links'] = $bandProfile->official_links ?: $payload['social_links'];
                        $payload['formed_year'] = $payload['formed_year'] ?: $this->yearFromBandProfile($bandProfile);
                        $payload['formed_label'] = $payload['formed_label'] ?: ($payload['formed_year'] ? sprintf('Se formó en %d', $payload['formed_year']) : '');
                    }
                }

                if (! isset($payload['biography_source']) || ! is_string($payload['biography_source'])) {
                    $bioPayload = $this->resolveBiographyPayload($bandProfile, (string) ($payload['summary'] ?? ''));
                    $payload['biography'] = $bioPayload['biography'];
                    $payload['biography_source'] = $bioPayload['biography_source'];
                }
            }

            if ($songMatchesArtist && $song?->lyrics) {
                $lyrics = trim((string) $song->lyrics);
            } elseif ($artist !== '' && $title !== '') {
                $lyrics = trim((string) $this->lyricsResolver->resolve($artist, $title));
            }

            $this->persistResolvedMetadata($song, $bandProfile, $payload, $lyrics);
        } catch (\Throwable) {
            $song = null;
        }

        $payload['lyrics'] = $lyrics;
        $payload['social_links'] = app(\App\Support\BandLinkHealth::class)->filter((array) ($payload['social_links'] ?? []));
        foreach (['summary', 'biography'] as $field) {
            $payload[$field] = $this->formatSummaryText((string) ($payload[$field] ?? ''));
        }

        return response()->json([
            'success' => true,
            'data' => $payload,
        ]);
    }

    private function resolveBandProfile(string $artist): ?RadioArtist
    {
        $artist = trim($artist);
        if ($artist === '') {
            return null;
        }

        return $this->matcher->exactMatch($artist);
    }

    private function resolveSong(string $artist, string $title): ?Song
    {
        if (! $this->hasTable('songs')) {
            return null;
        }

        $title = trim($title);
        $artist = trim($artist);

        $query = Song::query()->with('bandProfile');

        if ($title !== '' && $artist !== '') {
            /** @var Song|null $song */
            $song = (clone $query)
                ->whereRaw('LOWER(title) = ?', [mb_strtolower($title)])
                ->whereRaw('LOWER(artist) = ?', [mb_strtolower($artist)])
                ->first();

            if ($song instanceof Song) {
                return $song;
            }
        }

        if ($title !== '') {
            /** @var Song|null $song */
            $song = (clone $query)
                ->whereRaw('LOWER(title) = ?', [mb_strtolower($title)])
                ->first();

            if ($song instanceof Song) {
                return $song;
            }
        }

        if ($artist !== '') {
            /** @var Song|null $song */
            $song = (clone $query)
                ->whereRaw('LOWER(artist) = ?', [mb_strtolower($artist)])
                ->first();

            if ($song instanceof Song) {
                return $song;
            }
        }

        if ($title !== '') {
            /** @var Song|null $song */
            $song = (clone $query)
                ->whereRaw('LOWER(title) LIKE ?', ['%' . mb_strtolower($title) . '%'])
                ->orderByRaw('CHAR_LENGTH(title) ASC')
                ->first();

            if ($song instanceof Song) {
                return $song;
            }
        }

        if ($artist !== '') {
            return (clone $query)
                ->whereRaw('LOWER(artist) LIKE ?', ['%' . mb_strtolower($artist) . '%'])
                ->orderByRaw('CHAR_LENGTH(artist) ASC')
                ->first();
        }

        return null;
    }

    private function songArtistMatchesLookup(Song $song, string $artist): bool
    {
        $artist = trim($artist);
        if ($artist === '') {
            return true;
        }

        $songArtist = $this->normalizeContextValue((string) $song->artist);
        $lookupArtist = $this->normalizeContextValue($artist);

        if ($songArtist === '' || $lookupArtist === '') {
            return false;
        }

        return $songArtist === $lookupArtist
            || str_contains($songArtist, $lookupArtist)
            || str_contains($lookupArtist, $songArtist);
    }

    private function bandProfileMatchesArtist(RadioArtist $bandProfile, string $artist): bool
    {
        $artist = trim($artist);
        if ($artist === '') {
            return false;
        }

        $profileName = $this->normalizeContextValue((string) $bandProfile->name);
        $lookupArtist = $this->normalizeContextValue($artist);

        if ($profileName === '' || $lookupArtist === '') {
            return false;
        }

        return $profileName === $lookupArtist
            || str_contains($profileName, $lookupArtist)
            || str_contains($lookupArtist, $profileName);
    }

    /**
     * @return array{0:string,1:string}
     */
    private function normalizeTrackContext(string $artist, string $title): array
    {
        $artist = $this->normalizeTrackArtist($artist);
        $title = $this->normalizeTrackTitle($title);

        if ($this->isPlaceholderArtist($artist)) {
            $parsed = $this->parseCompoundTrackTitle($title);
            if ($parsed !== null) {
                return [$parsed['artist'], $parsed['title']];
            }
        }

        return [$artist, $title];
    }

    private function isProgramOrHost(string $artist, string $title): bool
    {
        $normalizedArtist = $this->normalizeContextValue($artist);
        $normalizedTitle = $this->normalizeContextValue($title);

        if ($this->isPlaceholderArtist($artist)) {
            return true;
        }

        foreach (['conducido por', 'conduce', 'locucion', 'locutor', 'programa', 'podcast', 'radio show'] as $marker) {
            if (str_contains($normalizedArtist, $marker) || str_contains($normalizedTitle, $marker)) {
                return true;
            }
        }

        try {
            if (class_exists(\App\Models\MasterProgram::class) && Schema::hasTable('master_programs')) {
                $exists = \App\Models\MasterProgram::query()->where('activo', true)->where(function ($q) use ($normalizedArtist, $normalizedTitle) {
                    $q->whereRaw('LOWER(nombre) LIKE ?', ['%' . $normalizedTitle . '%'])
                      ->orWhereRaw('LOWER(conductor) LIKE ?', ['%' . $normalizedArtist . '%']);
                })->exists();

                if ($exists) {
                    return true;
                }
            }
        } catch (\Throwable) {
            // ignore
        }

        return false;
    }

    private function isPlaceholderArtist(string $artist): bool
    {
        $normalized = $this->normalizeContextValue($artist);
        if ($normalized === '') {
            return true;
        }

        foreach (['transmision en vivo', 'senal al aire', 'seven rock radio', 'rock', 'live', 'conducido por', 'conduce'] as $marker) {
            if ($normalized === $marker || str_contains($normalized, $marker)) {
                return true;
            }
        }

        return false;
    }

    private function normalizeTrackArtist(string $artist): string
    {
        $artist = trim($artist);
        if ($artist === '') {
            return '';
        }

        $artist = preg_replace('/^\s*(?:remasterizado|remastered)\s*\d{0,4}\s*[-:]\s*/iu', '', $artist) ?? $artist;
        $artist = preg_replace('/\s*\((?:feat\.?|ft\.?|with)[^)]+\)\s*$/iu', '', $artist) ?? $artist;
        $artist = preg_replace('/\s+(?:feat\.?|ft\.?|featuring|with)\b.*$/iu', '', $artist) ?? $artist;
        $artist = preg_replace('/\s{2,}/u', ' ', $artist) ?? $artist;

        return trim($artist);
    }

    private function normalizeTrackTitle(string $title): string
    {
        $title = trim($title);
        if ($title === '') {
            return '';
        }

        $title = preg_replace('/\s*\((?:feat\.?|ft\.?|with)[^)]+\)\s*$/iu', '', $title) ?? $title;
        $title = preg_replace('/\s+(?:feat\.?|ft\.?|featuring|with)\b.*$/iu', '', $title) ?? $title;
        $title = preg_replace('/\s{2,}/u', ' ', $title) ?? $title;

        return trim($title);
    }

    private function parseCompoundTrackTitle(string $title): ?array
    {
        if (! str_contains($title, ' - ')) {
            return null;
        }

        $parts = array_values(array_filter(array_map('trim', explode(' - ', $title)), fn (string $part): bool => $part !== ''));
        if (count($parts) < 2) {
            return null;
        }

        $artist = (string) array_pop($parts);
        $trackTitle = trim(implode(' - ', $parts));

        if ($artist === '' || $trackTitle === '') {
            return null;
        }

        return [
            'artist' => $artist,
            'title' => $trackTitle,
        ];
    }

    private function normalizeContextValue(string $value): string
    {
        $normalized = \Illuminate\Support\Str::of($value)
            ->ascii()
            ->lower()
            ->replaceMatches('/[^a-z0-9\s:]+/', ' ')
            ->replaceMatches('/\s+/', ' ')
            ->trim();

        return (string) $normalized;
    }

    private function hasTable(string $table): bool
    {
        try {
            return Schema::hasTable($table);
        } catch (\Throwable) {
            return false;
        }
    }

    private function persistResolvedMetadata(?Song $song, ?RadioArtist $bandProfile, array $payload, string $lyrics): void
    {
        if (! $song) {
            return;
        }

        $updates = [];

        if ($bandProfile && (int) $song->band_profile_id !== (int) $bandProfile->id) {
            $updates['band_profile_id'] = $bandProfile->id;
        }

        $summary = $this->formatSummaryText((string) ($payload['summary'] ?? ''));
        if ($summary !== '' && trim((string) $song->band_info) === '' && ! $this->isFallbackSummary($summary, (string) $song->artist)) {
            $updates['band_info'] = $summary;
        }

        if ($lyrics !== '' && $lyrics !== 'Letra no disponible' && trim((string) $song->lyrics) === '') {
            $updates['lyrics'] = $lyrics;
        }

        if ($updates !== []) {
            Song::query()->whereKey($song->getKey())->update($updates);
        }
    }

    private function yearFromBandProfile(RadioArtist $bandProfile): ?int
    {
        $summary = trim((string) ($bandProfile->editorial_summary ?: $bandProfile->biography ?: ''));
        if ($summary !== '' && preg_match('/\b((?:18|19|20)\d{2})\b/u', $summary, $matches)) {
            return (int) $matches[1];
        }

        return null;
    }

    /**
     * @return array{biography:string, biography_source:string}
     */
    private function resolveBiographyPayload(?RadioArtist $bandProfile, string $summary): array
    {
        $biography = '';
        $source = 'none';

        if ($bandProfile && trim((string) $bandProfile->biography) !== '') {
            $biography = $this->formatSummaryText((string) $bandProfile->biography);
            $source = 'real';
        } elseif ($bandProfile && trim((string) $bandProfile->editorial_summary) !== '') {
            $biography = $this->formatSummaryText((string) $bandProfile->editorial_summary);
            $source = 'summary';
        } elseif (trim($summary) !== '') {
            $biography = $this->formatSummaryText($summary);
            $source = 'fallback';
        }

        return [
            'biography' => $biography,
            'biography_source' => $source,
        ];
    }
    private function isFallbackSummary(string $summary, string $artist = ''): bool
    {
        $summary = trim($summary);
        if ($summary === '') {
            return true;
        }

        if (str_starts_with($summary, 'No hay información ampliada disponible')) {
            return true;
        }

        if ($artist !== '' && str_contains(mb_strtolower($summary), mb_strtolower($artist))) {
            return false;
        }

        return false;
    }

    private function formatSummaryText(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = trim(strip_tags($text));
        $text = preg_replace('/\[(?:a|url)=[^\]]+\](.*?)\[\/(?:a|url)\]/isu', '$1', $text) ?? $text;
        $text = preg_replace('/\[\/?(?:b|i|u|s|strong|em|quote|list|li|center|size|color|font)(?:=[^\]]*)?\]/iu', '', $text) ?? $text;
        
        // Remove Discogs artist links: [a=Artist Name] or [a=Artist Name (2)] -> Artist Name
        $text = preg_replace('/\[a=([^\]]+?)(\s+\(\d+\))?\]/u', '$1', $text) ?? $text;
        
        // Remove Last.fm "Read more on Last.fm" trailing link text
        $text = preg_replace('/(Read more on Last\.fm|User-contributed text is available under the Creative Commons By-SA License; additional terms may apply\.)/iu', '', $text) ?? $text;

        $text = preg_replace('/\[(?:[A-Za-z]{1,3}\d+|\d+)\]/u', '', $text) ?? $text;
        $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/ *\n */u', "\n", $text) ?? $text;
        $text = preg_replace('/\n{3,}/u', "\n\n", $text) ?? $text;
        $text = preg_replace('/\b(Contexto de catalogo|Contexto de catálogo|Miembros relacionados|Alias \/ variaciones)\b/iu', "\n\n$1", $text) ?? $text;
        $text = preg_replace('/\n\s*\n\s*\n+/u', "\n\n", $text) ?? $text;

        return trim($text);
    }
}
