<?php

namespace App\Services\ReleaseIntake;

use Illuminate\Support\Str;

class ReleaseSocialLinks
{
    public const HOSTS = ['facebook' => ['facebook.com', 'www.facebook.com', 'm.facebook.com'], 'instagram' => ['instagram.com', 'www.instagram.com'], 'youtube' => ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtu.be'], 'spotify' => ['open.spotify.com']];

    public function normalize(string $url, string $platform): ?string
    {
        $url = html_entity_decode(trim($url), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $p = parse_url($url);
        if (! $p || ! in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true) || isset($p['user']) || isset($p['pass']) || isset($p['port']) || strlen($url) > 2048) {
            return null;
        }
        $host = strtolower($p['host'] ?? '');
        if (! in_array($host, self::HOSTS[$platform] ?? [], true)) {
            return null;
        }
        $path = $p['path'] ?? '/';
        if ($path === '/' || preg_match('~^/(?:sharer|share|intent|login|accounts|dialog|redirect|l\.php)(?:/|$)~i', $path)) {
            return null;
        }
        parse_str($p['query'] ?? '', $q);
        foreach (array_keys($q) as $k) {
            if (preg_match('/^(utm_|fbclid$|igshid$|si$)/i', $k)) {
                unset($q[$k]);
            }
        }

        return 'https://'.$host.$path.($q ? '?'.http_build_query($q) : '');
    }

    public function extract(string $text, string $html, string $artist): array
    {
        $urls = [];
        preg_match_all('~https?://[^\s<>"\x27]+~iu', $text, $m);
        foreach ($m[0] as $u) {
            $urls[] = ['url' => rtrim($u, '.,;)]'), 'label' => ''];
        }
        if ($html !== '') {
            $d = new \DOMDocument;
            $old = libxml_use_internal_errors(true);
            $d->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            libxml_clear_errors();
            libxml_use_internal_errors($old);
            foreach ($d->getElementsByTagName('a') as $a) {
                $urls[] = ['url' => $a->getAttribute('href'), 'label' => $a->textContent.' '.$a->getAttribute('title')];
            }
        }
        $selected = array_fill_keys(array_keys(self::HOSTS), null);
        $candidates = [];
        $compact = fn ($s) => preg_replace('/[^a-z0-9]/', '', strtolower(Str::ascii($s)));
        $needle = $compact($artist);
        foreach ($urls as $item) {
            $raw = html_entity_decode($item['url'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $p = parse_url($raw);
            $host = strtolower($p['host'] ?? '');
            if (str_ends_with($host, '.safelinks.protection.outlook.com')) {
                parse_str($p['query'] ?? '', $q);
                $raw = (string) ($q['url'] ?? '');
            }
            foreach (self::HOSTS as $platform => $hosts) {
                $url = $this->normalize($raw, $platform);
                if (! $url) {
                    continue;
                }$identity = $compact((parse_url($url, PHP_URL_PATH) ?: '').' '.$item['label']);
                $match = strlen($needle) >= 3 && str_contains($identity, $needle);
                $candidates[$platform][$url] = ['url' => $url, 'attribution' => $match ? 'artist_name_match' : 'requires_editor_review'];
                if (($match || in_array($platform, ['youtube', 'spotify'], true)) && $selected[$platform] === null) {
                    $selected[$platform] = $url;
                }
            }
        }

        return ['selected' => $selected, 'candidates' => $candidates];
    }
}
