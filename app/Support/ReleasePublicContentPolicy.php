<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\NewRelease;
use Illuminate\Support\Str;

/**
 * Política común y reutilizable de presentación pública para Nuevos lanzamientos
 * (antiguos y nuevos, en español e inglés).
 *
 * Depura exclusivamente la presentación pública (ficha, tarjetas, hover, metadatos y
 * validación de nuevas publicaciones) SIN modificar los datos originales guardados
 * para administración ni mezclarse con sanitizeSourceMaterial()/buildContentHash().
 */
class ReleasePublicContentPolicy
{
    /** @var array<int, string> */
    private const DISALLOWED_PUBLIC_HOSTS = [
        'bandcamp.com',
        'dropbox.com',
        'dropboxusercontent.com',
        'dl.dropboxusercontent.com',
        'drive.google.com',
        'docs.google.com',
        'wetransfer.com',
        'we.tl',
        'fromsmash.com',
        'transfernow.net',
        'mega.nz',
        'mega.co.nz',
        'mediafire.com',
        'box.com',
        'onedrive.live.com',
        '1drv.ms',
        'pcloud.link',
        'swisstransfer.com',
        'filemail.com',
        'sendspace.com',
        'zippyshare.com',
        'hightail.com',
        'sendgb.com',
        'fatdrop.co.uk',
        'promo.ly',
        'plaympe.com',
        'mailchimp.com',
        'list-manage.com',
        'safelinks.protection.outlook.com',
    ];

    /** @var array<string, array<int, string>> */
    private const PLATFORM_HOSTS = [
        'spotify' => [
            'open.spotify.com',
            'play.spotify.com',
            'spotify.com',
            'www.spotify.com',
            'spotify.link',
            'spoti.fi',
        ],
        'youtube' => [
            'youtube.com',
            'www.youtube.com',
            'm.youtube.com',
            'music.youtube.com',
            'youtu.be',
            'www.youtu.be',
            'youtube-nocookie.com',
            'www.youtube-nocookie.com',
        ],
        'facebook' => [
            'facebook.com',
            'www.facebook.com',
            'm.facebook.com',
            'fb.com',
            'www.fb.com',
            'fb.me',
        ],
        'instagram' => [
            'instagram.com',
            'www.instagram.com',
            'm.instagram.com',
            'instagr.am',
        ],
    ];

    /** @var array<int, string> */
    private const STANDALONE_DIRECTORY_HEADER_REGEXES = [
        '/^(?:sigue|síguenos|sigue a|follow|connect with|encuentra a|more from|más sobre)\b[^.\n]{0,80}(?:redes(?:\s+sociales)?|social(?:\s+media)?|enlaces|links|plataformas)\s*:?\s*$/iu',
        '/^(?:redes\s+sociales|social\s+(?:links|media)|enlaces(?:\s+oficiales)?|links|contacto(?:\s+de\s+prensa)?|press\s+contact|media\s+(?:contact|inquiries)|press\s*kit|material\s+promocional|mp3s?|descargas?)\s*:?\s*$/iu',
    ];

    /** @var array<int, string> */
    private const STANDALONE_DIRECTORY_LINE_REGEXES = [
        '/^(?:bandcamp|facebook|fb|instagram|ig|youtube|yt|spotify|twitter|x|tiktok|soundcloud|apple\s*music|deezer|tidal|amazon\s*music|amazon|web(?:site)?|sitio\s+web|official\s+(?:site|page|link)|enlace\s+oficial|press\s*(?:kit|contact|link)|contact(?:o)?|email|correo|e-mail|pr|dropbox|google\s+drive|drive|wetransfer|mp3s?|zip|download|descarga)\s*[:\-–—]\s*.+$/iu',
        '/^https?:\/\/\S+$/iu',
        '/^[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}$/iu',
    ];

    public static function isDisallowedPublicUrl(?string $url): bool
    {
        $trimmed = trim((string) $url);
        if ($trimmed === '') {
            return false;
        }

        $parsed = parse_url($trimmed);
        if (! is_array($parsed)) {
            return false;
        }

        $host = strtolower(trim((string) ($parsed['host'] ?? '')));
        if ($host !== '') {
            foreach (self::DISALLOWED_PUBLIC_HOSTS as $blockedHost) {
                if ($host === $blockedHost || str_ends_with($host, '.' . $blockedHost)) {
                    return true;
                }
            }
        }

        $path = strtolower((string) ($parsed['path'] ?? ''));
        if ($path !== '' && preg_match('/\.(?:zip|rar|7z|tar|gz|mp3|wav|flac|aiff|m4a|pdf)$/i', $path)) {
            return true;
        }

        $lowerFull = strtolower($trimmed);

        return str_contains($lowerFull, 'unsubscribe')
            || str_contains($lowerFull, 'manage-preferences')
            || str_contains($lowerFull, 'presskit')
            || str_contains($lowerFull, 'press-kit');
    }

    public static function filterOfficialPublicUrl(?string $url): ?string
    {
        $safe = NewRelease::safeExternalUrl($url);
        if ($safe === null) {
            return null;
        }

        $parsed = parse_url($safe);
        if (! is_array($parsed) || isset($parsed['user']) || isset($parsed['pass'])) {
            return null;
        }

        return self::isDisallowedPublicUrl($safe) ? null : $safe;
    }

    public static function filterPlatformPublicUrl(?string $url, string $platform): ?string
    {
        $safe = NewRelease::safeExternalUrl($url);
        if ($safe === null || self::isDisallowedPublicUrl($safe)) {
            return null;
        }

        $allowedHosts = self::PLATFORM_HOSTS[$platform] ?? null;
        if ($allowedHosts === null) {
            return null;
        }

        $parsed = parse_url($safe);
        if (! is_array($parsed) || isset($parsed['user']) || isset($parsed['pass'])) {
            return null;
        }

        $host = strtolower(trim((string) ($parsed['host'] ?? '')));
        if ($host === '' || ! in_array($host, $allowedHosts, true)) {
            return null;
        }

        $path = trim((string) ($parsed['path'] ?? ''));
        if ($path === '' || $path === '/') {
            return null;
        }

        if (in_array($platform, ['facebook', 'instagram'], true)
            && preg_match('~^/(?:sharer|share|intent|login|accounts|dialog|redirect|l\.php)(?:/|$)~i', $path)) {
            return null;
        }

        return $safe;
    }

    public static function filterSpotifyPublicUrl(?string $url): ?string
    {
        return self::filterPlatformPublicUrl($url, 'spotify');
    }

    public static function filterYoutubePublicUrl(?string $url): ?string
    {
        return self::filterPlatformPublicUrl($url, 'youtube');
    }

    public static function filterFacebookPublicUrl(?string $url): ?string
    {
        return self::filterPlatformPublicUrl($url, 'facebook');
    }

    public static function filterInstagramPublicUrl(?string $url): ?string
    {
        return self::filterPlatformPublicUrl($url, 'instagram');
    }

    /**
     * Limpia una reseña en español o inglés para presentación pública sin borrar hechos
     * editoriales ni destruir la lista legítima de integrantes.
     */
    public static function sanitizePublicReview(?string $rawText): string
    {
        $text = self::unwrapLegacySerializedContent((string) ($rawText ?? ''));
        if ($text === '') {
            return '';
        }

        $text = (string) preg_replace('/<\/(?:p|div|li|tr|h[1-6])>|<br\s*\/?>/iu', "\n", $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace(["\\r\\n", "\\r", "\\n", "\r\n", "\r", "\xC2\xA0"], ["\n", "\n", "\n", "\n", "\n", ' '], $text);
        $text = (string) preg_replace("/\n{3,}/", "\n\n", $text);

        $blocks = preg_split("/\n\s*\n+/", $text) ?: [];
        $cleanBlocks = [];

        foreach ($blocks as $block) {
            $lines = preg_split("/\n+/", trim($block)) ?: [];
            $cleanLines = [];

            foreach ($lines as $line) {
                $line = trim((string) preg_replace('/[ \t]+/u', ' ', $line));
                if ($line === '' || preg_match('/^[-_*=]{3,}$/u', $line)) {
                    continue;
                }

                if (self::matchesAnyRegex($line, self::STANDALONE_DIRECTORY_HEADER_REGEXES)
                    || self::matchesAnyRegex($line, self::STANDALONE_DIRECTORY_LINE_REGEXES)) {
                    continue;
                }

                // Conservar líneas de formación de banda o listas editoriales si no contienen enlaces privados ni Bandcamp
                if (preg_match('/^[-•*]\s+/u', $line)) {
                    if (self::lineHasDisallowedHostOrPromoOnly($line)) {
                        continue;
                    }
                    $cleanedBullet = self::cleanNarrativeText($line);
                    if ($cleanedBullet !== '' && ! preg_match('/^[-•*]\s*$/u', $cleanedBullet)) {
                        $cleanLines[] = $cleanedBullet;
                    }
                    continue;
                }

                $cleanedLine = self::cleanNarrativeText($line);
                if ($cleanedLine !== '') {
                    $cleanLines[] = $cleanedLine;
                }
            }

            if ($cleanLines !== []) {
                $cleanBlocks[] = implode("\n", $cleanLines);
            }
        }

        return trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n\n", $cleanBlocks)));
    }

    public static function excerpt(?string $rawText, int $limit = 150): string
    {
        $clean = self::sanitizePublicReview($rawText);
        if ($clean === '') {
            return '';
        }

        $singleLine = trim((string) preg_replace('/\s+/u', ' ', $clean));

        return Str::limit($singleLine, $limit);
    }

    /**
     * Detecta violaciones explícitas de la política pública para impedir publicar o aprobar
     * reseñas nuevas con enlaces privados, Bandcamp, listados de redes o directivas de escucha con URL.
     *
     * @return array<int, string>
     */
    public static function detectPublicPolicyViolations(?string $rawText): array
    {
        $text = self::unwrapLegacySerializedContent((string) ($rawText ?? ''));
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim($text);
        if ($text === '') {
            return [];
        }

        $issues = [];

        if (preg_match('/\b(?:dropbox|drive\.google\.com|google\s+drive|wetransfer|we\.tl|fromsmash|transfernow|mediafire|mega\.nz|swisstransfer|press[\s\-]?kit)\b/iu', $text)) {
            $issues[] = 'Contiene enlaces o referencias de descarga privada para prensa (Dropbox/Drive/WeTransfer/press kit).';
        }

        if (preg_match('/\b(?:carpeta\s+de\s+mp3|mp3s?\b[^.\n]{0,40}(?:portada|fotos|logo|biograf[ií]a|descarga|zip)|archivo\s+zip|zip\s+(?:file|folder|download))\b/iu', $text)) {
            $issues[] = 'Contiene referencias a carpetas de MP3, ZIP o material interno para prensa.';
        }

        if (preg_match('/\bbandcamp\b|bandcamp\.com/iu', $text)) {
            $issues[] = 'Contiene menciones o enlaces a Bandcamp no permitidos en la presentación pública.';
        }

        if (preg_match('~https?://[^\s<>"\')]+~iu', $text)) {
            $issues[] = 'Contiene URLs sueltas dentro del texto de la reseña.';
        }

        if (preg_match('/\b[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}\b/iu', $text)) {
            $issues[] = 'Contiene direcciones de correo de contacto en la reseña.';
        }

        if (preg_match('/(?:sigue|síguenos|follow)\b[^.\n]{0,60}(?:redes|social)|^(?:facebook|instagram|youtube|spotify|bandcamp)\s*:/imu', $text)) {
            $issues[] = 'Contiene listado de redes sociales dentro del texto.';
        }

        if (preg_match('/\b(?:escucha|listen|stream)\b[^.\n]{0,50}\b(?:[aá]lbum|disco|tema|sencillo|album|single|track)\s+(?:completo|full|entire)\s+(?:en|on)\s+youtube\b/iu', $text)) {
            $issues[] = 'Contiene directiva redundante de escucha en YouTube (ya existe botón/vídeo estructurado).';
        }

        return array_values(array_unique($issues));
    }

    private static function cleanNarrativeText(string $line): string
    {
        // Dividir en oraciones sin partir dentro de URLs (https://...) ni correos
        $tokens = [];
        $masked = (string) preg_replace_callback('~https?://\S+|[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}~iu', static function (array $m) use (&$tokens): string {
            $raw = $m[0];
            $trailing = '';
            if (preg_match('/^(.*?)([.!?,;:]+)$/u', $raw, $parts) && $parts[1] !== '') {
                $raw = $parts[1];
                $trailing = $parts[2];
            }

            $key = '@@URLTOK' . count($tokens) . '@@';
            $tokens[$key] = $raw;

            return $key . $trailing;
        }, $line);

        $sentences = preg_split('/(?<=[.!?])\s+/u', trim($masked)) ?: [$masked];
        $keptSentences = [];

        foreach ($sentences as $maskedSentence) {
            $sentence = strtr($maskedSentence, $tokens);
            $trimmed = trim($sentence);
            if ($trimmed === '') {
                continue;
            }

            if (self::isPurePromoOrDirectorySentence($trimmed)) {
                continue;
            }

            $sanitizedSentence = self::stripInlineDisallowedFragments($trimmed);
            if ($sanitizedSentence !== '') {
                $keptSentences[] = $sanitizedSentence;
            }
        }

        $joined = trim(implode(' ', $keptSentences));
        $joined = (string) preg_replace('/\s+([,.;!?])/u', '$1', $joined);
        $joined = (string) preg_replace('/([,.;])\s*\1+/u', '$1', $joined);
        $joined = (string) preg_replace('/\s{2,}/u', ' ', $joined);

        return trim($joined);
    }

    private static function isPurePromoOrDirectorySentence(string $sentence): bool
    {
        // Frases puramente de material de prensa / descarga privada (Dropbox, Drive, WeTransfer, MP3/ZIP, press kit)
        if (preg_match('/^(?:para\s+(?:m[aá]s\s+informaci[oó]n|descargar|obtener|prensa|medios|entrevistas|rese[nñ]as)|for\s+(?:more\s+info(?:rmation)?|press|media|review|airplay|promo)|download\s+(?:the\s+)?(?:press|promo|mp3|zip)|access\s+(?:the\s+)?(?:press|promo|dropbox|drive))\b/iu', $sentence)
            && preg_match('/\b(?:dropbox|drive\.google|google\s+drive|wetransfer|we\.tl|fromsmash|mediafire|mega\.nz|swisstransfer|press[\s\-]?kit|material\s+promocional|promo\s+material|mp3s?|zip|portada,\s*fotos|contacto|contact|inquiries|https?:\/\/)\b/iu', $sentence)) {
            return true;
        }

        if (preg_match('/\b(?:dropbox|drive\.google|google\s+drive|wetransfer|we\.tl|fromsmash|transfernow|mediafire|mega\.nz|swisstransfer)\b/iu', $sentence)
            && ! preg_match('/\b(?:grabado|producido|mezclado|masterizado|inspirado|recorded|produced|mixed|mastered|inspired|influenc)\b/iu', $sentence)) {
            return true;
        }

        if (preg_match('/\b(?:est[aá]\s+disponible\s+para\s+su\s+difusi[oó]n\s+y\s+rese[nñ]a|for\s+review\s+and\s+(?:radio\s+)?airplay|please\s+do\s+not\s+share|embargoed\s+until|para\s+su\s+difusi[oó]n\s+en\s+medios)\b/iu', $sentence)) {
            // Si la oración principal presenta el lanzamiento ("ha lanzado su nuevo álbum..."), conservar la parte inicial
            if (preg_match('/^[^.!?]+\b(?:ha\s+lanzado|presenta|publica|estrena|released|presents|unveils)\b/iu', $sentence)) {
                return false;
            }

            return true;
        }

        // Frases dedicadas exclusivamente a dirigir al oyente a YouTube/Spotify/Bandcamp con texto de enlace o URL
        if (preg_match('/^(?:tambi[eé]n\s+puedes\s+escuchar|puedes\s+escuchar(?:lo|la)?|esc[uú]cha(?:lo|la)?|escucha|disponible\s+en|you\s+can\s+(?:also\s+)?(?:listen|stream)|listen(?:\s+to\s+the\s+full)?|stream(?:\s+the\s+full)?)\b[^.!?]*\b(?:youtube|bandcamp|spotify|soundcloud|apple\s*music)\b/iu', $sentence)) {
            return true;
        }

        // Frases de "Sigue a X en sus redes", "Follow X on social", o contacto por email
        if (preg_match('/^(?:sigue|s[ií]guenos|follow|connect\s+with|find\s+us|contact(?:a|\s+us)?|press\s+contact|contacto\s+de\s+prensa|media\s+inquiries)\b/iu', $sentence)
            && preg_match('/\b(?:redes|social|facebook|instagram|youtube|bandcamp|spotify|twitter|tiktok|@|https?:\/\/)\b/iu', $sentence)) {
            return true;
        }

        return false;
    }

    private static function stripInlineDisallowedFragments(string $sentence): string
    {
        $original = trim($sentence);
        $isBulletLine = (bool) preg_match('/^[-•*]\s+/u', $original);
        $clean = $original;

        // 1. Paréntesis que contienen URLs o referencias privadas/Bandcamp/press kit
        $clean = (string) preg_replace(
            '/\s*\([^)]*(?:bandcamp|dropbox|drive\.google|google\s+drive|wetransfer|we\.tl|press[\s\-]?kit|mp3s?|zip|https?:\/\/|@)[^)]*\)/iu',
            '',
            $clean
        );

        // 2. Cláusulas finales de promoción/difusión añadida al final de una oración musical válida
        $clean = (string) preg_replace(
            '/,?\s*(?:buscando\s+captar\s+la\s+atenci[oó]n\s+de\s+los\s+medios\s+especializados(?:\s+y\s+los\s+fans\s+del\s+rock)?|disponible\s+para\s+(?:su\s+)?difusi[oó]n\s+y\s+rese[nñ]a|for\s+press\s+(?:coverage|and\s+airplay)|available\s+for\s+review\s+and\s+airplay)\.?$/iu',
            '.',
            $clean
        );

        // 3. Cláusulas internas con escucha/descarga/disponibilidad en Bandcamp o enlaces privados/URL
        $clean = (string) preg_replace(
            '/(?:,\s*|\s+)(?:(?:y|e|o|que|and|or|which|that)\s+)?(?:(?:ya|now)\s+)?(?:(?:est[aá]|estar[aá]|se\s+encuentra|se\s+puede|puedes|podr[aá]s|is(?:\s+now)?|are(?:\s+now)?|will\s+be|can\s+be|you\s+can(?:\s+now)?)\s+)?(?:disponible|esc[uú]cha(?:lo|la|r(?:lo|la|se)?)?|desc[aá]rga(?:lo|la|r(?:lo|la|se)?)?|available|listen(?:\s+to(?:\s+it)?)?|stream(?:ed)?(?:\s+it)?|download(?:ed)?(?:\s+it)?|pre-?order(?:ed)?|order(?:ed)?|buy|out\s+now)\b(?:https?:\/\/[^\s<>"\'\)\]]+|[a-z0-9\-]+\.bandcamp\.com(?:\/[^\s<>"\'\)\]]*)?|[^.!?])*?(?:bandcamp(?:\.com)?|dropbox|drive\.google|google\s+drive|wetransfer|we\.tl|fromsmash|mediafire|mega\.nz|press[\s\-]?kit|https?:\/\/[^\s<>"\'\)\]]+)(?:https?:\/\/[^\s<>"\'\)\]]+|[a-z0-9\-]+\.bandcamp\.com(?:\/[^\s<>"\'\)\]]*)?|[^.!?])*/iu',
            '',
            $clean
        );

        // 4. Eliminar URLs sueltas, dominios Bandcamp y correos de contacto inline
        $clean = (string) preg_replace('~https?://[^\s<>"\'\)\]]+~iu', '', $clean);
        $clean = (string) preg_replace('/\b[a-z0-9\-]+\.bandcamp\.com(?:\/\S*)?\b/iu', '', $clean);
        $clean = (string) preg_replace('/\bvia\s+bandcamp\b|\bv[ií]a\s+bandcamp\b|\bon\s+bandcamp\b|\ben\s+bandcamp\b|\bbandcamp\b/iu', '', $clean);
        $clean = (string) preg_replace('/\b[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}\b/iu', '', $clean);

        $wasModified = ($clean !== $original);

        // 5. Limpiar conectores y restos copulativos huérfanos solo cuando hubo recorte real
        if ($wasModified) {
            $clean = (string) preg_replace('/(?:\s+(?:en|v[ií]a|via|desde|at|on|in|to|from|here|aqu[ií]|por))\s*:?\s*(?=[,.;!?]|$)/iu', '', $clean);
            $clean = (string) preg_replace(
                '/(?:,\s*|\s+)(?:y|e|o|que|and|or|which|that)(?:\s+(?:ya|now))?(?:\s+(?:est[aá]|estar[aá]|se\s+encuentra|se\s+puede|puedes|podr[aá]s|is|are|will\s+be|can\s+be|you\s+can))?\s*(?=[,.;!?]|$)/iu',
                '',
                $clean
            );
        }

        $clean = (string) preg_replace('/,\s*,+/u', ',', $clean);
        $clean = (string) preg_replace('/,\s*([.!?])/u', '$1', $clean);
        $clean = (string) preg_replace('/\s+([,.;!?])/u', '$1', $clean);
        $clean = (string) preg_replace('/\s{2,}/u', ' ', $clean);

        $clean = trim($clean);
        if ($clean === '' || preg_match('/^[,.;:!?\-–—]+$/u', $clean)) {
            return '';
        }

        // Si solo quedó un prefijo vacío tras quitar una cláusula promocional (nunca en líneas intactas ni viñetas de formación), descartarlo si < 18 car.
        if ($wasModified && ! $isBulletLine && mb_strlen($clean) < 18 && ! preg_match('/\b(?:lanz|estren|public|present|album|single|rock|metal|released|band|duo)\b/iu', $clean)) {
            return '';
        }

        if (! preg_match('/[.!?]$/u', $clean) && str_ends_with($original, '.')) {
            $clean .= '.';
        }

        return $clean;
    }

    private static function lineHasDisallowedHostOrPromoOnly(string $line): bool
    {
        if (preg_match('/\b(?:bandcamp|dropbox|drive\.google|google\s+drive|wetransfer|we\.tl|press[\s\-]?kit)\b/iu', $line)) {
            return true;
        }

        if (preg_match('~https?://[^\s]+~iu', $line, $m)) {
            return self::isDisallowedPublicUrl($m[0]);
        }

        return false;
    }

    private static function unwrapLegacySerializedContent(string $raw): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '';
        }

        if (str_starts_with($trimmed, '[')) {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                $parts = array_filter(array_map(
                    static fn ($item): string => is_string($item) ? trim($item) : '',
                    $decoded
                ));

                return implode("\n\n", $parts);
            }
        }

        return $trimmed;
    }

    /**
     * @param  array<int, string>  $regexes
     */
    private static function matchesAnyRegex(string $value, array $regexes): bool
    {
        foreach ($regexes as $regex) {
            if (preg_match($regex, $value)) {
                return true;
            }
        }

        return false;
    }
}
