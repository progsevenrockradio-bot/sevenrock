<?php

declare(strict_types=1);

namespace App\Services\PressMaterials;

use App\Services\ExternalPrograms\ExternalDeliveryLinkDetector;
use App\Services\LinkSecurityClassifier;
use Carbon\Carbon;

class PressMaterialLinkExtractor
{
    /** @var array<int, string> */
    private const SENSITIVE_PARAMS = [
        'token', 'key', 'rlkey', 'st', 'secret', 'passcode', 'password', 'pwd', 'pass',
        'auth', 'authkey', 'access_token', 'signature', 'sig', 'expires', 'download_code',
        'code', 'k', 'p', 'dl_token', 'session',
    ];

    public function __construct(
        protected LinkSecurityClassifier $securityClassifier,
        protected PressMaterialProviderRegistry $providerRegistry,
        protected ExternalDeliveryLinkDetector $deliveryDetector,
    ) {}

    /**
     * Extrae TODO el inventario de enlaces potenciales de material de prensa desde texto y HTML completos
     * (antes de cualquier truncado), deduplicados por URL canónica normalizada.
     *
     * @return array<int, array{
     *     url: string,
     *     url_hash: string,
     *     redacted_url: string,
     *     host: string,
     *     provider: string,
     *     provider_label: string,
     *     capability: string,
     *     resource_kind: string,
     *     label: ?string,
     *     note: string,
     *     auto_download_supported: bool,
     *     has_sensitive_token: bool,
     *     expires_at: ?Carbon
     * }>
     */
    public function extract(string $bodyText = '', ?string $bodyHtml = null, ?Carbon $receivedAt = null): array
    {
        $candidates = [];

        if ($bodyHtml !== null && trim($bodyHtml) !== '') {
            if (preg_match_all('/<a\b[^>]*\bhref\s*=\s*["\']([^"\']+)["\'][^>]*>(.*?)<\/a>/is', $bodyHtml, $anchorMatches, PREG_SET_ORDER)) {
                foreach ($anchorMatches as $match) {
                    $candidates[] = [
                        'raw' => html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                        'context' => trim(preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'))) ?: ''),
                    ];
                }
            }

            if (preg_match_all('/<a\b[^>]*\bhref\s*=\s*["\']([^"\']+)["\']/i', $bodyHtml, $hrefMatches)) {
                foreach ($hrefMatches[1] as $rawHref) {
                    $candidates[] = [
                        'raw' => html_entity_decode($rawHref, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                        'context' => '',
                    ];
                }
            }

            $plainFromHtml = html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</div>', '</li>'], "\n", $bodyHtml)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $this->collectBareUrlsFromText($plainFromHtml, $candidates);
        }

        if (trim($bodyText) !== '') {
            $this->collectBareUrlsFromText($bodyText, $candidates);
        }

        $expiryText = trim($bodyText . "\n" . ($bodyHtml !== null ? strip_tags($bodyHtml) : ''));
        $globalExpiry = $expiryText !== ''
            ? $this->deliveryDetector->extractExpiryFromContent($expiryText, $receivedAt ? \Illuminate\Support\Carbon::instance($receivedAt) : null)
            : null;

        $results = [];
        $seenHashes = [];

        foreach ($candidates as $item) {
            $cleaned = $this->cleanAndUnwrapUrl($item['raw']);
            if ($cleaned === '') {
                continue;
            }

            $identified = $this->providerRegistry->identify($cleaned, $item['context']);
            if ($identified === null) {
                continue;
            }

            $canonicalForHash = $this->canonicalizeForDedupe($cleaned);
            $hash = hash('sha256', $canonicalForHash);

            if (isset($seenHashes[$hash])) {
                // Conservar etiqueta descriptiva si la primera aparición no la tenía
                if ($results[$seenHashes[$hash]]['label'] === null && $item['context'] !== '') {
                    $results[$seenHashes[$hash]]['label'] = mb_substr($item['context'], 0, 240);
                }
                continue;
            }

            $redaction = $this->redactUrl($cleaned);
            $host = strtolower(trim((string) (parse_url($cleaned, PHP_URL_HOST) ?? '')));

            $index = count($results);
            $seenHashes[$hash] = $index;
            $results[] = [
                'url' => $cleaned,
                'url_hash' => $hash,
                'redacted_url' => mb_substr($redaction['redacted'], 0, 1000),
                'host' => mb_substr($host, 0, 255),
                'provider' => $identified['provider'],
                'provider_label' => $identified['label'],
                'capability' => $identified['capability'],
                'resource_kind' => $identified['resource_kind'],
                'label' => $item['context'] !== '' ? mb_substr($item['context'], 0, 240) : null,
                'note' => $identified['note'],
                'auto_download_supported' => $identified['auto_download_supported'],
                'has_sensitive_token' => $redaction['has_sensitive_token'],
                'expires_at' => $globalExpiry !== null ? Carbon::instance($globalExpiry) : null,
            ];
        }

        return $results;
    }

    /**
     * Enmascara claves, contraseñas embebidas, parámetros sensibles y fragmentos privados (#key en MEGA).
     *
     * @return array{redacted: string, has_sensitive_token: bool}
     */
    public function redactUrl(string $url): array
    {
        $hasToken = false;
        $working = trim($url);

        if (preg_match('#^(https?://)([^:/@\s]+)(?::([^@\s]*))?@#i', $working)) {
            $working = (string) preg_replace('#^(https?://)([^:/@\s]+)(?::([^@\s]*))?@#i', '$1***:***@', $working);
            $hasToken = true;
        }

        // Fragmentos cifrados (ej. MEGA https://mega.nz/file/ABC#SecretKey)
        if (str_contains($working, '#')) {
            [$beforeHash, $fragment] = explode('#', $working, 2);
            if (trim($fragment) !== '') {
                $working = $beforeHash . '#***REDACTED***';
                $hasToken = true;
            }
        }

        // Rutas secretas de SoundCloud u otros tokens inline
        if (preg_match('/\/s-[a-zA-Z0-9_-]+/i', $working)) {
            $working = (string) preg_replace('/(\/s-)[a-zA-Z0-9_-]+/i', '$1***REDACTED***', $working);
            $hasToken = true;
        }

        $parts = parse_url($working);
        if (is_array($parts) && isset($parts['query']) && $parts['query'] !== '') {
            parse_str($parts['query'], $params);
            $queryModified = false;
            foreach ($params as $key => $value) {
                $keyLower = strtolower((string) $key);
                if (in_array($keyLower, self::SENSITIVE_PARAMS, true)) {
                    $params[$key] = '***REDACTED***';
                    $queryModified = true;
                    $hasToken = true;
                }
            }

            if ($queryModified) {
                $parts['query'] = str_replace('%2A', '*', http_build_query($params));
                $rebuilt = ($parts['scheme'] ?? 'https') . '://';
                if (isset($parts['user'])) {
                    $rebuilt .= $parts['user'] . (isset($parts['pass']) ? ':' . $parts['pass'] : '') . '@';
                }
                $rebuilt .= $parts['host'] ?? '';
                if (isset($parts['port'])) {
                    $rebuilt .= ':' . $parts['port'];
                }
                $rebuilt .= $parts['path'] ?? '';
                if (($parts['query'] ?? '') !== '') {
                    $rebuilt .= '?' . $parts['query'];
                }
                if (isset($parts['fragment'])) {
                    $rebuilt .= '#' . $parts['fragment'];
                }
                $working = $rebuilt;
            }
        }

        return [
            'redacted' => $working,
            'has_sensitive_token' => $hasToken,
        ];
    }

    /**
     * @param  array<int, array{raw: string, context: string}>  $candidates
     */
    private function collectBareUrlsFromText(string $text, array &$candidates): void
    {
        if (! preg_match_all('~https?://[^\s<>"\'\)\]]+~iu', $text, $matches, PREG_OFFSET_CAPTURE)) {
            return;
        }

        foreach ($matches[0] as [$rawUrl, $offset]) {
            $pos = (int) $offset;
            $lineStart = strrpos(substr($text, 0, $pos), "\n");
            $lineStart = $lineStart === false ? 0 : $lineStart + 1;
            $lineEnd = strpos($text, "\n", $pos);
            $line = $lineEnd === false ? substr($text, $lineStart) : substr($text, $lineStart, $lineEnd - $lineStart);

            $withoutUrls = (string) preg_replace('~https?://[^\s<>"\'\)\]]+~iu', '', $line);
            $context = trim(preg_replace('/\s+/u', ' ', $withoutUrls) ?: '');

            $candidates[] = [
                'raw' => html_entity_decode($rawUrl, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'context' => mb_substr($context, 0, 200),
            ];
        }
    }

    private function cleanAndUnwrapUrl(string $raw): string
    {
        $url = html_entity_decode(trim($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $url = rtrim($url, ".,;:!?\"'<>)]}");

        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return '';
        }

        // Desenvolver redirecciones estructurales conocidas (Mailchimp/Brevo/Outlook SafeLinks) sin hacer peticiones HTTP
        $unwrapped = $this->securityClassifier->unwrapStructuralRedirect($url);
        $parsed = parse_url($unwrapped);
        $host = strtolower((string) ($parsed['host'] ?? ''));

        if (str_ends_with($host, '.safelinks.protection.outlook.com')) {
            parse_str((string) ($parsed['query'] ?? ''), $q);
            $inner = trim((string) ($q['url'] ?? ''));
            if ($inner !== '' && filter_var($inner, FILTER_VALIDATE_URL) !== false) {
                $unwrapped = $inner;
            }
        }

        $finalScheme = strtolower((string) (parse_url($unwrapped, PHP_URL_SCHEME) ?? ''));
        if (! in_array($finalScheme, ['http', 'https'], true)) {
            return '';
        }

        return $unwrapped;
    }

    private function canonicalizeForDedupe(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return $url;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');
        $query = (string) ($parts['query'] ?? '');
        $fragment = (string) ($parts['fragment'] ?? '');

        $normalized = "{$scheme}://{$host}{$path}";
        if ($query !== '') {
            $normalized .= '?' . $query;
        }
        if ($fragment !== '') {
            $normalized .= '#' . $fragment;
        }

        return $normalized;
    }
}
