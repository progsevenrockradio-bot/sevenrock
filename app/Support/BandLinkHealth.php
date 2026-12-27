<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/** Bounded public-page checks. A timeout or social login wall is not proof of a dead link. */
class BandLinkHealth
{
    public function filter(array $links): array
    {
        $result = [];
        $seen = [];
        $deadline = microtime(true) + 3;
        foreach (array_slice($links, 0, 12) as $link) {
            $raw = is_string($link) ? $link : ($link['url'] ?? $link['href'] ?? '');
            $url = trim((string) $raw);
            if ($url !== '' && ! preg_match('#^[a-z][a-z0-9+.-]*:#i', $url)) {
                $url = 'https://'.ltrim($url, '/');
            }
            $parts = parse_url($url);
            if (! filter_var($url, FILTER_VALIDATE_URL) || ! in_array(strtolower($parts['scheme'] ?? ''), ['https', 'http'], true)
                || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
                continue;
            }
            $host = strtolower(preg_replace('/^www\./i', '', $parts['host'] ?? ''));
            $path = rtrim($parts['path'] ?? '', '/');
            if (in_array($host, ['facebook.com', 'instagram.com', 'twitter.com', 'x.com', 'youtube.com', 'open.spotify.com'], true) && $path === '') {
                continue;
            }
            parse_str($parts['query'] ?? '', $query);
            foreach (array_keys($query) as $key) {
                if (preg_match('/^(utm_|fbclid$|gclid$)/i', $key)) unset($query[$key]);
            }
            ksort($query);
            $suffix = $query ? '?'.http_build_query($query) : '';
            $key = $host.$path.$suffix;
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $url = strtolower($parts['scheme']).'://'.strtolower($parts['host']).($path ?: '/').$suffix;
            $cacheKey = 'radio_band_link_v1:'.hash('sha256', $url);
            $health = Cache::get($cacheKey);
            if ($health === null && microtime(true) < $deadline) {
                $health = $this->check($url);
                Cache::put($cacheKey, $health, $health === 'unknown' ? 600 : 43200);
            }
            if ($health === 'broken' || $health === 'unsafe') continue;
            $label = is_array($link) ? trim((string) ($link['label'] ?? $link['name'] ?? '')) : '';
            $result[] = ['url' => $url, 'label' => $label === '' || preg_match('/^(web|website|enlace)$/i', $label) ? $host : $label];
        }
        return $result;
    }

    protected function check(string $url): string
    {
        $response = $this->request($url);
        $status = $response['status'];
        if ($status === -1) return 'unsafe';
        if (in_array($status, [404, 410], true)) return 'broken';
        if ($status >= 200 && $status < 300) {
            $body = trim($response['body']);
            if ($body === '') return 'broken';
            if (preg_match('/<title[^>]*>\s*(?:404\b|page not found\b|domain (?:for sale|expired)\b|página no encontrada\b)/iu', $body)) return 'broken';
            return 'available';
        }
        return 'unknown';
    }

    /** No automatic redirects, proxies, private networks or unbounded bodies. */
    protected function request(string $url): array
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        $ips = array_values(array_filter(array_map(fn ($r) => $r['ip'] ?? $r['ipv6'] ?? null, $records)));
        if (filter_var($host, FILTER_VALIDATE_IP)) $ips = [$host];
        if ($ips === []) return ['status' => 0, 'body' => ''];
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return ['status' => -1, 'body' => ''];
        }
        if (! function_exists('curl_init')) return ['status' => 0, 'body' => ''];
        $port = parse_url($url, PHP_URL_SCHEME) === 'https' ? 443 : 80;
        $ip = str_contains($ips[0], ':') ? '['.$ips[0].']' : $ips[0];
        $body = '';
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RESOLVE => [$host.':'.$port.':'.$ip], CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT_MS => 400, CURLOPT_TIMEOUT_MS => 700,
            CURLOPT_USERAGENT => 'SevenRockRadio-LinkCheck/1.0',
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                $remaining = 32768 - strlen($body);
                $body .= substr($chunk, 0, max(0, $remaining));
                return strlen($chunk) <= $remaining ? strlen($chunk) : 0;
            },
        ]);
        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_errno($curl);
        curl_close($curl);
        if ($ok === false && ! ($error === CURLE_WRITE_ERROR && strlen($body) === 32768)) $status = 0;
        return ['status' => $status, 'body' => $body];
    }
}
