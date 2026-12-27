<?php

namespace App\Services;

use App\Models\RadioArtist;
use App\Models\ThemeSetting;
use App\Support\TextNormalizer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Webklex\PHPIMAP\Message;
use DOMDocument;

class PostImageResolver
{
    /**
     * Resuelve la imagen para un post a partir del correo.
     * 
     * Contexto esperado:
     * - 'message': \Webklex\PHPIMAP\Message|null
     * - 'body': string HTML o texto
     * - 'source_url': string|null
     * - 'subject': string
     * - 'clean_title': string titular limpio final
     * - 'is_dark_vader': bool
     * - 'artist_name': string|null
     *
     * @return array{url: ?string, source: ?string, credit: ?string, article_url: ?string, error_reason: ?string}
     */
    public function resolveForPost(array $context): array
    {
        /** @var Message|null $message */
        $message = $context['message'] ?? null;
        $body = $context['body'] ?? '';
        $cleanTitle = $context['clean_title'] ?? '';
        $isDarkVader = $context['is_dark_vader'] ?? false;
        $artistName = $context['artist_name'] ?? null;
        
        $settings = ThemeSetting::current();
        
        $result = [
            'url' => null,
            'source' => null,
            'credit' => null,
            'article_url' => null,
            'error_reason' => null,
        ];

        // Extraer créditos del cuerpo
        $credit = $this->extractCredit($body);
        if ($credit) {
            $result['credit'] = $credit;
        }

        // 1. Si viene URL de FUENTE (o se detecta en el cuerpo), es la prioridad absoluta para Noticias
        $articleUrlFromSource = $context['source_url'] ?? $this->extractSourceUrl($body);
        if ($articleUrlFromSource) {
            $result['article_url'] = $articleUrlFromSource;
            $ogDetails = $this->resolveFromOgImageWithDetails($articleUrlFromSource);
            if ($ogDetails['url']) {
                $result['url'] = $ogDetails['url'];
                $result['source'] = 'source_url';
                $result['error_reason'] = null;
                return $result;
            } else {
                // Si la URL de fuente no tiene imagen o falló, se documenta el motivo y NO se inventa una falsa
                $result['error_reason'] = $ogDetails['error_reason'] ?? 'Sin imagen utilizable en la fuente';
                $result['source'] = 'source_url';
                if ($isDarkVader) {
                    return $result;
                }
            }
        }

        // 2. Adjuntos (para comunicados con fotos adjuntas)
        if ($message) {
            $attachmentUrl = $this->resolveFromAttachment($message, $isDarkVader);
            if ($attachmentUrl) {
                $result['url'] = $attachmentUrl;
                $result['source'] = 'attachment';
                return $result;
            }
        }

        // 3. RSS
        if ($credit) {
            $rssImageInfo = $this->resolveFromRss($credit, $cleanTitle, $settings, $artistName);
            if ($rssImageInfo && $rssImageInfo['url']) {
                $result['url'] = $rssImageInfo['url'];
                $result['source'] = 'rss';
                $result['article_url'] = $rssImageInfo['article_url'] ?? $result['article_url'];
                return $result;
            }
        }

        // 4. Imagenes incrustadas en el cuerpo HTML
        $bodyImageUrl = $this->resolveFromHtmlBody($body, $isDarkVader);
        if ($bodyImageUrl) {
            $result['url'] = $bodyImageUrl;
            $result['source'] = 'html_body';
            return $result;
        }

        // 5. Catálogo de artistas
        if ($artistName) {
            $artistUrl = $this->resolveFromArtistCatalog($artistName);
            if ($artistUrl) {
                $rehosted = $this->rehostExternalImage($artistUrl, 'artist_catalog');
                if ($rehosted) {
                    $result['url'] = $rehosted;
                    $result['source'] = 'artist_catalog';
                    return $result;
                }
            }
        }

        // Si no hay imagen disponible, devolvemos null (NUNCA la genérica del tema)
        return $result;
    }

/**
     * Busca imagenes incrustadas en el cuerpo del correo. Cubre los boletines de discograficas
     * que no adjuntan nada y llevan la foto detras de un redirector (haulix, brevo, sendgrid...).
     */
    private function resolveFromHtmlBody(string $body, bool $isDarkVader): ?string
    {
        if (! preg_match_all('/<img[^>]+src=["\']([^"\']+)["\']/i', $body, $matches)) {
            return null;
        }

        $minSize = $isDarkVader ? 3072 : 5120;
        $skipHosts = ['googleusercontent', 'googleapis', 'paypal.com', 'canva.com', 'mailchimp',
                      'list-manage', 'ct.sendgrid.net', 'sp1-brevo.net', 'sevenrockradio.com'];
        $candidates = [];

        foreach (array_unique($matches[1]) as $url) {
            $url = html_entity_decode(trim($url), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (! preg_match('#^https?://#i', $url)) {
                continue;
            }
            $skip = false;
            foreach ($skipHosts as $host) {
                if (str_contains($url, $host)) { $skip = true; break; }
            }
            if ($skip) {
                continue;
            }

            try {
                $response = Http::withHeaders(\App\Support\HttpBrowser::defaultHeaders())
                    ->timeout(30)
                    ->withOptions(array_merge(\App\Support\HttpBrowser::defaultOptions(), ['allow_redirects' => ['max' => 5]]))
                    ->get($url);
            } catch (\Throwable $e) {
                Log::debug("PostImageResolver HTML: fallo al descargar {$url}: " . $e->getMessage());
                continue;
            }

            if (! $response->successful()) {
                continue;
            }

            $content = $response->body();
            if (strlen($content) < $minSize) {
                continue;
            }

            $info = @getimagesizefromstring($content);
            if ($info === false) {
                continue;
            }

            [$width, $height] = $info;
            if ($width < 400 || $height < 300) {
                continue;
            }

            $realExt = match ($info['mime']) {
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp',
                'image/gif' => 'gif',
                default => null,
            };
            if ($realExt === null) {
                continue;
            }

            $ratio = $width / $height;

            $candidates[] = [
                'content' => $content,
                'ext' => $realExt,
                'width' => $width,
                'height' => $height,
                'area' => $width * $height,
                'is_square' => ($ratio >= 0.9 && $ratio <= 1.1),
                'url' => $url,
            ];
        }

        if (empty($candidates)) {
            return null;
        }

        usort($candidates, function ($a, $b) {
            if ($a['is_square'] !== $b['is_square']) {
                return $a['is_square'] ? -1 : 1;
            }
            return $b['area'] <=> $a['area'];
        });

        $best = $candidates[0];

        $rehosted = $this->rehostExternalImage($best['url'], 'html_body');
        if ($rehosted) {
            return $rehosted;
        }

        return null;
    }

    public ?string $lastDownloadError = null;

    public function rehostExternalImage(string $url, string $context = 'news'): ?string
    {
        $this->lastDownloadError = null;

        if (str_starts_with($url, 'https://media.sevenrockradio.com')) {
            return $url;
        }

        try {
            $headers = \App\Support\HttpBrowser::defaultHeaders();

        $response = null;
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $response = Http::withHeaders($headers)
                    ->timeout(25)
                    ->withOptions(\App\Support\HttpBrowser::defaultOptions())
                    ->get($url);

                if ($response->successful()) {
                    break;
                }
            } catch (\Throwable $e) {
                if ($attempt === 2) {
                    $this->lastDownloadError = 'Error de conexión al descargar imagen: ' . Str::limit($e->getMessage(), 50);
                    Log::debug("PostImageResolver: Excepción descargando imagen ({$context}): " . $e->getMessage() . " URL: {$url}");
                    return null;
                }
            }
            usleep(300000);
        }

        if (!$response || !$response->successful()) {
            $status = $response ? $response->status() : 'sin respuesta';
            $this->lastDownloadError = "Descarga de imagen rechazada (HTTP {$status})";
            Log::debug("PostImageResolver: Error al descargar imagen externa ({$context}) [HTTP {$status}]: {$url}");
            return null;
        }

            $content = $response->body();
            if (strlen($content) < 8192) {
                Log::debug("PostImageResolver: Imagen externa ignorada por tamaño menor a 8KB ({$context}): {$url}");
                return null;
            }

            $info = @getimagesizefromstring($content);
            if ($info === false) {
                Log::debug("PostImageResolver: Contenido descargado no es una imagen válida ({$context}): {$url}");
                return null;
            }

            $width = $info[0];
            $mime = $info['mime'];

            if ($width < 300) {
                Log::debug("PostImageResolver: Imagen externa ignorada por anchura < 300px ({$context}): {$url}");
                return null;
            }

            $ext = match ($mime) {
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp',
                'image/gif' => 'gif',
                default => null,
            };

            if (!$ext) {
                Log::debug("PostImageResolver: Tipo MIME no soportado ({$mime}) en {$context}: {$url}");
                return null;
            }

            $uploaded = app(\App\Services\FileUploadService::class)->uploadRaw(
                $content,
                'posts/covers/' . Str::uuid()->toString() . '.' . $ext,
                'r2'
            );

            $uploadedUrl = (string) ($uploaded['url'] ?? '');
            if ($uploadedUrl === '') {
                Log::error("PostImageResolver: uploadRaw no devolvió URL para {$context}: {$url}");
                return null;
            }

            $normalizedUrl = \App\Support\PublicMediaUrl::normalizePublicUrl($uploadedUrl);

            if (!str_starts_with($normalizedUrl, 'https://media.sevenrockradio.com') || str_contains($normalizedUrl, '/file/7RR-DATOS')) {
                Log::error("PostImageResolver: URL rehospedada inválida o contiene /file/7RR-DATOS: {$normalizedUrl}");
                return null;
            }

            return $normalizedUrl;

        } catch (\Throwable $e) {
            Log::error("PostImageResolver: Excepción rehospedando imagen externa ({$context}): " . $e->getMessage() . " URL: {$url}");
            return null;
        }
    }

    private function resolveFromAttachment(Message $message, bool $isDarkVader): ?string
    {
        $minBytes = $isDarkVader ? 3072 : 5120;
        $candidates = [];
        
        foreach ($message->getAttachments() as $attachment) {
            $filename = (string) $attachment->getName();
            $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            
            // Ignorar explicitamente archivos que no puedan ser imagenes
            if (in_array($ext, ['mp3', 'wav', 'flac', 'pdf', 'zip', 'rar', 'doc', 'docx'])) {
                continue;
            }

            $content = $attachment->getContent();
            $sizeInBytes = strlen((string) $content);

            $info = @getimagesizefromstring($content);
            if ($info === false) {
                continue;
            }

            $width = $info[0];
            $height = $info[1];
            $mime = $info['mime'];

            if ($width < 300 || $height < 300) {
                continue;
            }

            if ($sizeInBytes < $minBytes) {
                continue;
            }

            $realExt = match ($mime) {
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp',
                'image/gif' => 'gif',
                default => null,
            };

            if (!$realExt) {
                continue;
            }

            $ratio = $width / $height;
            $area = $width * $height;
            $isSquare = ($ratio >= 0.9 && $ratio <= 1.1);

            $candidates[] = [
                'content' => $content,
                'ext' => $realExt,
                'width' => $width,
                'height' => $height,
                'bytes' => $sizeInBytes,
                'area' => $area,
                'is_square' => $isSquare,
            ];
        }

        if (empty($candidates)) {
            return null;
        }

        usort($candidates, function ($a, $b) {
            if ($a['is_square'] && !$b['is_square']) {
                return -1;
            }
            if (!$a['is_square'] && $b['is_square']) {
                return 1;
            }

            if (!$a['is_square'] && !$b['is_square']) {
                $aValidWidth = $a['width'] >= 400;
                $bValidWidth = $b['width'] >= 400;
                if ($aValidWidth && !$bValidWidth) {
                    return -1;
                }
                if (!$aValidWidth && $bValidWidth) {
                    return 1;
                }
            }

            return $b['area'] <=> $a['area'];
        });

        $bestCandidate = $candidates[0];

        Log::debug('PostImageResolver adjunto elegido', ['width' => $bestCandidate['width'], 'height' => $bestCandidate['height'], 'bytes' => $bestCandidate['bytes']]);

        try {
            $uploaded = app(\App\Services\FileUploadService::class)->uploadRaw(
                $bestCandidate['content'],
                'catalog/releases/covers/' . Str::uuid()->toString() . '.' . $bestCandidate['ext']
            );
            // La URL que devuelve el almacenamiento ya es absoluta: NO anteponer el dominio.
            $uploadedUrl = (string) ($uploaded['url'] ?? '');
            return $uploadedUrl === '' ? null : \App\Support\PublicMediaUrl::normalizePublicUrl($uploadedUrl);
        } catch (\Throwable $e) {
            Log::error("PostImageResolver: Fallo al subir portada adjunta: " . $e->getMessage());
        }

        return null;
    }

    /**
     * Extrae de forma limpia la URL de la línea FUENTE o Source del cuerpo.
     */
    public function extractSourceUrl(string $body): ?string
    {
        if (preg_match('/(?:FUENTE|Source):\s*(https?:\/\/[^\s<"\'\)]+)/i', strip_tags($body), $matches)) {
            $url = trim($matches[1]);
            $url = rtrim($url, ".,;:)\"'>");
            $url = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            return filter_var($url, FILTER_VALIDATE_URL) ? $url : null;
        }
        return null;
    }

    /**
     * Resuelve og:image de una URL con reintentos y reporte detallado del motivo de fallo.
     *
     * @param string $url
     * @return array{url: ?string, error_reason: ?string}
     */
    public function resolveFromOgImageWithDetails(string $url): array
    {
        // Spotify's track pages may omit OG metadata for server clients. Its
        // official oEmbed endpoint exposes the same release artwork publicly.
        if (strtolower((string) parse_url($url, PHP_URL_HOST)) === 'open.spotify.com'
            && preg_match('#^/(?:intl-[a-z]{2}/)?(?:track|album)/[A-Za-z0-9]+/?$#', (string) parse_url($url, PHP_URL_PATH))) {
            try {
                $response = Http::connectTimeout(5)->timeout(10)->withoutRedirecting()
                    ->get('https://open.spotify.com/oembed', ['url' => $url]);
                $thumbnail = $response->successful() ? $response->json('thumbnail_url') : null;
                if (is_string($thumbnail) && parse_url($thumbnail, PHP_URL_SCHEME) === 'https'
                    && in_array(strtolower((string) parse_url($thumbnail, PHP_URL_HOST)), ['i.scdn.co', 'o.scdn.co'], true)) {
                    $hosted = $this->rehostExternalImage($thumbnail, 'spotify_oembed');
                    if ($hosted) {
                        return ['url' => $hosted, 'error_reason' => null];
                    }
                }
            } catch (\Throwable) {
                // Continue through normal source-image resolution.
            }
        }
        $headers = \App\Support\HttpBrowser::defaultHeaders();

        // 1. Intentar descargar el HTML de la fuente (con 1 reintento si falla la conexión)
        $html = null;
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $response = Http::timeout(12)
                    ->withOptions(\App\Support\HttpBrowser::defaultOptions())
                    ->withHeaders($headers)
                    ->get($url);

                if ($response->successful()) {
                    $html = $response->body();
                    break;
                }

                if ($attempt === 2) {
                    return [
                        'url' => null,
                        'error_reason' => "URL fuente no responde (HTTP {$response->status()})",
                    ];
                }
            } catch (\Throwable $e) {
                if ($attempt === 2) {
                    return [
                        'url' => null,
                        'error_reason' => "URL caída: " . Str::limit($e->getMessage(), 60),
                    ];
                }
            }
            usleep(400000); // 400ms antes del reintento
        }

        if (! $html) {
            return [
                'url' => null,
                'error_reason' => 'No se pudo obtener respuesta de la URL fuente',
            ];
        }

        // 2. Extraer og:image o twitter:image del HTML
        $ogUrl = null;
        if (preg_match('/<meta[^>]+property=["\']og:image["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $matches) || 
            preg_match('/<meta[^>]+content=["\']([^"\']+)["\'][^>]+property=["\']og:image["\']/i', $html, $matches) ||
            preg_match('/<meta[^>]+name=["\']twitter:image["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $matches) ||
            preg_match('/<meta[^>]+content=["\']([^"\']+)["\'][^>]+name=["\']twitter:image["\']/i', $html, $matches)) {
            $ogUrl = html_entity_decode(trim($matches[1]), ENT_QUOTES | ENT_HTML5);
        }

        if (! $ogUrl) {
            return [
                'url' => null,
                'error_reason' => 'Sin etiqueta og:image en el artículo original',
            ];
        }

        if (! $this->isValidImageDomain($ogUrl)) {
            return [
                'url' => null,
                'error_reason' => 'Dominio de imagen no válido o de tracking',
            ];
        }

        // 3. Descargar y rehospedar en Cloudflare R2
        $rehosted = $this->rehostExternalImage($ogUrl, 'og_image');
        if ($rehosted) {
            return [
                'url' => $rehosted,
                'error_reason' => null,
            ];
        }

        return [
            'url' => null,
            'error_reason' => 'Descarga rechazada o formato no soportado al rehospedar en R2',
        ];
    }

    private function resolveFromOgImage(string $url): ?string
    {
        $details = $this->resolveFromOgImageWithDetails($url);
        return $details['url'];
    }

    /**
     * Reintenta resolver la imagen de un post existente a partir de su source_url.
     *
     * @param \App\Models\Post $post
     * @return array{success: bool, message: string}
     */
    public function retryPostImage(\App\Models\Post $post): array
    {
        $sourceUrl = $post->source_url;
        if (! $sourceUrl) {
            return [
                'success' => false,
                'message' => 'El post no tiene una URL de fuente (source_url) registrada.',
            ];
        }

        $details = $this->resolveFromOgImageWithDetails($sourceUrl);

        if ($details['url']) {
            $post->featured_image = $details['url'];
            $post->image_source = 'source_url';
            $post->image_fetch_error = null;
            $post->save();

            return [
                'success' => true,
                'message' => 'Imagen descargada, rehospedada en R2 y asignada con éxito al post.',
            ];
        }

        $post->image_fetch_error = $details['error_reason'] ?? 'Fallo al reintentar la imagen';
        $post->save();

        return [
            'success' => false,
            'message' => 'No se pudo resolver la imagen: ' . $post->image_fetch_error,
        ];
    }

    private function extractCredit(string $body): ?string
    {
        if (preg_match('/(?:Creditos|Créditos|Fuente|Source)?\s*:\s*([a-zA-Z0-9\.\-]+\.[a-zA-Z]{2,})/i', strip_tags($body), $matches)) {
            return trim($matches[1]);
        }
        
        if (preg_match('/Creditos?:\s*([A-Za-z0-9\.\-]+)/i', strip_tags($body), $matches)) {
            return trim($matches[1]);
        }
        
        return null;
    }

    private function resolveFromRss(string $creditDomain, string $cleanTitle, ThemeSetting $settings, ?string $artistName = null): ?array
    {
        $creditDomain = strtolower($creditDomain);

        $feeds = config('services.press_feeds', []);

        if ($settings->press_feeds_extra) {
            $lines = explode("\n", $settings->press_feeds_extra);
            foreach ($lines as $line) {
                $line = trim($line);
                if (str_contains($line, '=')) {
                    [$domain, $url] = explode('=', $line, 2);
                    $feeds[strtolower(trim($domain))] = trim($url);
                }
            }
        }

        $feedUrl = null;
        foreach ($feeds as $domain => $url) {
            if (str_contains($creditDomain, $domain)) {
                $feedUrl = $url;
                break;
            }
        }

        if (!$feedUrl) {
            return null;
        }

        $cacheKey = 'rss_feed_' . md5($feedUrl);
        $xmlContent = Cache::remember($cacheKey, 15 * 60, function () use ($feedUrl) {
            try {
                $response = Http::timeout(15)
                    ->withOptions(\App\Support\HttpBrowser::defaultOptions())
                    ->withHeaders(\App\Support\HttpBrowser::defaultHeaders())
                    ->get($feedUrl);

                if ($response->successful()) {
                    return $response->body();
                }
            } catch (\Throwable $e) {
                Log::warning("PostImageResolver: Error al descargar feed {$feedUrl}: " . $e->getMessage());
            }
            return null;
        });

        if (!$xmlContent) {
            return null;
        }

        $dom = new DOMDocument();
        @$dom->loadXML($xmlContent);

        $items = $dom->getElementsByTagName('item');

        // --- Entidades del titular del post (en español) ---
        $entities = $this->extractEntities($cleanTitle);

        // Si el contexto trae artist_name y no hay entidades suficientes, usarlo como entidad principal
        if ($artistName && array_sum(array_column($entities, 'score')) < 2) {
            $artistWords = explode(' ', TextNormalizer::normalizeSlug($artistName));
            if (count($artistWords) >= 2) {
                $entities[] = ['term' => implode(' ', $artistWords), 'score' => 2];
            } elseif (count($artistWords) === 1 && $artistWords[0] !== '') {
                $entities[] = ['term' => $artistWords[0], 'score' => 1];
            }
        }

        Log::debug("PostImageResolver RSS: título='{$cleanTitle}' entidades=" . json_encode(array_column($entities, 'term')));

        // --- Puntuar cada ítem del feed ---
        $candidates = [];
        foreach ($items as $item) {
            $itemTitleNode = $item->getElementsByTagName('title')->item(0);
            if (!$itemTitleNode) {
                continue;
            }

            $itemTitle    = $itemTitleNode->nodeValue;
            $normItemTitle = TextNormalizer::normalizeSlug($itemTitle);

            // Calcular puntuación por entidades
            $score = 0;
            foreach ($entities as $entity) {
                if (str_contains($normItemTitle, $entity['term'])) {
                    $score += $entity['score'];
                }
            }

            if ($score < 2) {
                continue;
            }

            // Desempate: similitud de títulos (sin umbral mínimo, solo ordena)
            $similarity = 0;
            similar_text(TextNormalizer::normalizeSlug($cleanTitle), $normItemTitle, $similarity);

            $candidates[] = [
                'item'       => $item,
                'itemTitle'  => $itemTitle,
                'score'      => $score,
                'similarity' => $similarity,
            ];
        }

        if (empty($candidates)) {
            Log::info("PostImageResolver RSS: sin coincidencia para '{$cleanTitle}' (entidades: " . implode(', ', array_column($entities, 'term')) . ")");
            return null;
        }

        // Ordenar: mayor puntuación primero; en empate, mayor similitud
        usort($candidates, fn ($a, $b) =>
            $b['score'] <=> $a['score'] ?: $b['similarity'] <=> $a['similarity']
        );

        $best = $candidates[0];
        $item = $best['item'];

        // --- Extraer imagen y URL del ítem ganador ---
        $imageUrl   = null;
        $articleUrl = null;

        $linkNode = $item->getElementsByTagName('link')->item(0);
        if ($linkNode) {
            $articleUrl = $linkNode->nodeValue;
        }

        $mediaNodes = $item->getElementsByTagNameNS('http://search.yahoo.com/mrss/', 'content');
        if ($mediaNodes->length > 0) {
            $imageUrl = $mediaNodes->item(0)->getAttribute('url');
        }

        if (!$imageUrl) {
            $enclosures = $item->getElementsByTagName('enclosure');
            if ($enclosures->length > 0) {
                foreach ($enclosures as $enclosure) {
                    $type = strtolower($enclosure->getAttribute('type'));
                    if (str_contains($type, 'image')) {
                        $imageUrl = $enclosure->getAttribute('url');
                        break;
                    }
                }
            }
        }

        if (!$imageUrl) {
            $descNode = $item->getElementsByTagName('description')->item(0);
            if ($descNode) {
                $desc = $descNode->nodeValue;
                if (preg_match('/<img[^>]+src=["\']([^"\']+)["\']/i', $desc, $matches)) {
                    $imageUrl = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5);
                }
            }
        }

        // Si el ítem no trae imagen pero sí URL, extraer og:image de la página
        if (!$imageUrl && $articleUrl) {
            $imageUrl = $this->resolveFromOgImage($articleUrl);
        }

        if ($imageUrl && $this->isValidImageDomain($imageUrl)) {
            $rehostedUrl = $this->rehostExternalImage($imageUrl, 'rss');
            if ($rehostedUrl) {
                Log::info(sprintf(
                    "PostImageResolver RSS: ✅ Match '%s' → '%s' (score=%d, sim=%.1f%%) url=%s entidades=%s",
                    $cleanTitle, $best['itemTitle'], $best['score'], $best['similarity'],
                    $articleUrl, implode(', ', array_column($entities, 'term'))
                ));
                return [
                    'url'         => $rehostedUrl,
                    'article_url' => $articleUrl, // The calling function expects this for source_url
                ];
            }
        }

        return null;
    }

    /**
     * Extrae entidades significativas del titular del post para el emparejamiento con feeds.
     *
     * Reglas:
     * - Palabras capitalizadas y frases entre comillas, normalizadas (minúsculas, sin acentos).
     * - Descarta palabras vacías en español y números de 4 dígitos.
     * - Frases multi-palabra valen 2 puntos; palabras sueltas valen 1 punto.
     *
     * @return array<int, array{term: string, score: int}>
     */
    private function extractEntities(string $title): array
    {
        static $stopwords = [
            'de','la','el','y','en','con','sin','para','un','una','los','las',
            'del','al','mas','hoy','septiembre','octubre','noviembre','diciembre',
            'enero','febrero','marzo','abril','mayo','junio','julio','agosto',
            'que','por','se','su','sus','le','les','nos','es','fue','son','era',
            'este','esta','estos','estas','ese','esa','esos','esas',
            'pero','como','sobre','hasta','desde','entre','durante',
            'nuevo','nueva','nuevos','nuevas','gran','grandes','todo','todos',
            'a','o','e','u','ni','si','no','ya',
        ];

        $entities = [];

        // 1. Frases entre comillas (alta confianza, 2 pts)
        if (preg_match_all('/[«»"""\'\'](.*?)[«»"""\'\']/u', $title, $m)) {
            foreach ($m[1] as $phrase) {
                $norm = TextNormalizer::normalizeSlug($phrase);
                if ($norm !== '' && !in_array($norm, $stopwords, true)) {
                    $entities[] = ['term' => $norm, 'score' => str_contains($norm, ' ') ? 2 : 1];
                }
            }
        }

        // 2. Palabras capitalizadas (secuencias de 1 o más palabras con inicial mayúscula)
        // Extraer secuencias de palabras capitalizadas (ej: "East Bay Ray", "Pink Floyd")
        preg_match_all('/(?:[A-ZÁÉÍÓÚÑÜ][a-záéíóúñü0-9]+(?:\s+[A-ZÁÉÍÓÚÑÜ][a-záéíóúñü0-9]+)*)/u', $title, $capMatches);

        foreach ($capMatches[0] as $phrase) {
            $norm = TextNormalizer::normalizeSlug($phrase);
            $words = explode(' ', $norm);

            // Filtrar palabras vacías de la secuencia
            $filtered = array_filter($words, fn ($w) =>
                $w !== '' && !in_array($w, $stopwords, true) && !preg_match('/^\d{4}$/', $w)
            );

            if (count($filtered) === 0) {
                continue;
            }

            $term = implode(' ', $filtered);

            // Evitar duplicados
            $already = array_column($entities, 'term');
            if (in_array($term, $already, true)) {
                continue;
            }

            $score = count($filtered) >= 2 ? 2 : 1;
            $entities[] = ['term' => $term, 'score' => $score];
        }

        return $entities;
    }

    private function resolveFromArtistCatalog(string $artistName): ?string
    {
        $normName = $this->normalizeArtistName($artistName);
        
        $artists = RadioArtist::whereNotNull('image_path')->get();
        
        foreach ($artists as $artist) {
            $dbName = $this->normalizeArtistName($artist->name);
            
            if ($dbName === $normName || str_contains($normName, $dbName) || str_contains($dbName, $normName)) {
                return str_starts_with((string) $artist->image_path, 'http')
                    ? (string) $artist->image_path
                    : rtrim(config('app.url'), '/') . '/' . ltrim($artist->image_path, '/');
            }
        }
        
        return null;
    }

    private function normalizeArtistName(string $name): string
    {
        $name = TextNormalizer::normalizeSlug($name);
        $name = preg_replace('/^the\s+/i', '', $name);
        return trim($name);
    }

    private function isValidImageDomain(string $url): bool
    {
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $lowerUrl = strtolower($url);
        if (str_contains($lowerUrl, 'brevo.net/mk/op') ||
            str_contains($lowerUrl, 'sendgrid.net/wf/open') ||
            str_contains($lowerUrl, 'tracker') ||
            str_contains($lowerUrl, 'analytics')) {
            return false;
        }
        return true;
    }
}
