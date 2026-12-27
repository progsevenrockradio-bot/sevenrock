<?php

namespace App\Services\Editorial;

use App\Models\EditorialSupervisorFinding;
use App\Models\ExternalNewsIngestion;
use App\Models\Post;
use App\Support\ReleasePublicContentPolicy;
use App\Support\WordPressContent;
use Illuminate\Support\Str;

class EditorialSupervisorAnalyzer
{
    public function fingerprintFor(Post $post): string
    {
        $payload = [
            'title' => (string) $post->title,
            'title_en' => (string) ($post->title_en ?? ''),
            'content' => $this->normalizeRawForFingerprint($post->content),
            'content_en' => $this->normalizeRawForFingerprint($post->content_en),
            'excerpt' => (string) ($post->excerpt ?? ''),
            'excerpt_en' => (string) ($post->excerpt_en ?? ''),
            'source_url' => (string) ($post->source_url ?? ''),
            'status' => (string) ($post->status ?? ''),
        ];

        return hash('sha256', (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @return array{fingerprint: string, findings: list<array<string, mixed>>}
     */
    public function analyze(Post $post): array
    {
        $fingerprint = $this->fingerprintFor($post);
        $findings = [];

        $esPlain = $this->renderPlainText($post->content);
        $enPlain = $this->renderPlainText($post->content_en);

        $esTitle = trim((string) $post->title);
        $enTitle = trim((string) ($post->title_en ?? ''));

        $this->checkRenderedCorruption($post->content, $esPlain, 'es', $findings);
        $this->checkRenderedCorruption($post->content_en, $enPlain, 'en', $findings);

        $this->checkLanguageCompleteness($post, $esPlain, $enPlain, $findings);

        $this->checkOperationalOrReplyContent($post, $esTitle, $esPlain, 'es', $findings);
        $this->checkOperationalOrReplyContent($post, $enTitle, $enPlain, 'en', $findings);

        $this->checkPlaceholderOrFillerText($esPlain, 'es', $findings);
        $this->checkPlaceholderOrFillerText($enPlain, 'en', $findings);

        $this->checkLinks($post, $esPlain, $enPlain, $findings);

        $this->checkBilingualFactualConsistency($esTitle, $esPlain, $enTitle, $enPlain, $findings);

        return [
            'fingerprint' => $fingerprint,
            'findings' => $this->deduplicateFindings($findings),
        ];
    }

    private function normalizeRawForFingerprint(mixed $value): string
    {
        if (is_array($value)) {
            return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return (string) ($value ?? '');
    }

    private function renderPlainText(mixed $raw): string
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return '';
        }

        $blocks = WordPressContent::toArticleBlocks($raw);
        if ($blocks !== []) {
            $parts = [];
            foreach ($blocks as $block) {
                if (is_string($block)) {
                    $text = trim(html_entity_decode(strip_tags($block), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                    if ($text !== '') {
                        $parts[] = $text;
                    }
                } elseif (is_array($block)) {
                    if (isset($block['text']) && is_string($block['text'])) {
                        $parts[] = trim($block['text']);
                    } elseif (isset($block['items']) && is_array($block['items'])) {
                        foreach ($block['items'] as $item) {
                            if (is_string($item) && trim($item) !== '') {
                                $parts[] = trim($item);
                            }
                        }
                    }
                }
            }
            $joined = trim(implode("\n\n", array_filter($parts, static fn (string $s): bool => $s !== '')));
            if ($joined !== '') {
                return $joined;
            }
        }

        return trim(Post::plainTextFromContent($raw));
    }

    /**
     * @param  list<array<string, mixed>>  $findings
     */
    private function checkRenderedCorruption(mixed $raw, string $renderedPlain, string $lang, array &$findings): void
    {
        if ($renderedPlain === '' && ($raw === null || $raw === '' || $raw === [])) {
            return;
        }

        $rawString = is_string($raw) ? trim($raw) : '';
        $hasVisibleJsonArtifact = false;
        $hasVisibleEscapeArtifact = false;
        $evidence = '';

        // Detect JSON structures still visible in rendered plain text (e.g. double-encoded JSON or {"type":"paragraph"...})
        if (preg_match('/^\s*[\{\[]\s*"(?:type|blocks|content|paragraphs|text|title)"/iu', $renderedPlain)) {
            $hasVisibleJsonArtifact = true;
            $evidence = $this->sanitizeEvidence($renderedPlain);
        } elseif (preg_match('/"(?:type|paragraphs|blocks)"\s*:\s*"/iu', $renderedPlain)) {
            $hasVisibleJsonArtifact = true;
            $evidence = $this->sanitizeEvidence($renderedPlain);
        }

        // Detect escaped slashes, unicode escapes, or literal HTML tags in rendered text
        if (preg_match('/\\\\u00[0-9a-f]{2}|\\\\\/|<\/?(?:p|div|span|br|strong|em)\b[^>]*>|&lt;\/?(?:p|div|span|br|strong|em)\b/iu', $renderedPlain, $m)) {
            $hasVisibleEscapeArtifact = true;
            $evidence = $evidence !== '' ? $evidence : $this->sanitizeEvidence($renderedPlain);
        }

        // Also check when raw string looks like JSON but WordPressContent failed to parse any clean blocks
        if (! $hasVisibleJsonArtifact && $rawString !== '' && Str::startsWith($rawString, ['{', '['])) {
            $blocks = WordPressContent::toArticleBlocks($raw);
            if ($blocks === [] && preg_match('/"(?:type|text|content)"\s*:/i', $rawString)) {
                $hasVisibleJsonArtifact = true;
                $evidence = $this->sanitizeEvidence($renderedPlain !== '' ? $renderedPlain : $rawString);
            }
        }

        if ($hasVisibleJsonArtifact || $hasVisibleEscapeArtifact) {
            $findings[] = [
                'language' => $lang,
                'reason_code' => 'rendered_json_or_escapes',
                'severity' => EditorialSupervisorFinding::SEVERITY_CONFIRMED,
                'summary' => $lang === 'es'
                    ? 'Se detecta JSON visible, escapes o etiquetas HTML sin limpiar en la presentación pública (ES).'
                    : 'Visible raw JSON, escapes, or unrendered HTML tags detected in public presentation (EN).',
                'evidence' => $evidence,
                'suggested_action' => 'Normalizar el contenido a bloques limpios y verificar la vista pública sin HTML ni JSON crudo.',
            ];
        }
    }

    /**
     * @param  list<array<string, mixed>>  $findings
     */
    private function checkLanguageCompleteness(Post $post, string $esPlain, string $enPlain, array &$findings): void
    {
        $hasEs = $post->hasSpanishContent() && mb_strlen(trim($esPlain)) >= 40;
        $hasEn = $post->hasEnglishContent() && mb_strlen(trim($enPlain)) >= 40;

        if (! $hasEs && $hasEn) {
            $findings[] = [
                'language' => 'es',
                'reason_code' => 'missing_or_incomplete_language',
                'severity' => EditorialSupervisorFinding::SEVERITY_CONFIRMED,
                'summary' => 'La versión en español está vacía o es insuficiente frente a la versión en inglés.',
                'evidence' => $this->sanitizeEvidence($esPlain !== '' ? $esPlain : '(sin contenido ES)'),
                'suggested_action' => 'Completar o revisar la redacción en español antes de mantenerla publicada.',
            ];
        } elseif ($hasEs && ! $hasEn) {
            $findings[] = [
                'language' => 'en',
                'reason_code' => 'missing_or_incomplete_language',
                'severity' => EditorialSupervisorFinding::SEVERITY_CONFIRMED,
                'summary' => 'La versión en inglés está vacía o es insuficiente frente a la versión en español.',
                'evidence' => $this->sanitizeEvidence($enPlain !== '' ? $enPlain : '(sin contenido EN)'),
                'suggested_action' => 'Completar o revisar la traducción al inglés para mantener paridad bilingüe.',
            ];
        } elseif (! $hasEs && ! $hasEn) {
            $findings[] = [
                'language' => 'both',
                'reason_code' => 'missing_or_incomplete_language',
                'severity' => EditorialSupervisorFinding::SEVERITY_CONFIRMED,
                'summary' => 'El artículo carece de cuerpo editorial suficiente en ambos idiomas (ES/EN).',
                'evidence' => $this->sanitizeEvidence($esPlain !== '' ? $esPlain : $enPlain),
                'suggested_action' => 'Revisar si el borrador quedó incompleto o si procede retirarlo manualmente.',
            ];
        }
    }

    /**
     * @param  list<array<string, mixed>>  $findings
     */
    private function checkOperationalOrReplyContent(Post $post, string $title, string $plain, string $lang, array &$findings): void
    {
        $combined = trim($title."\n".$plain);
        if ($combined === '') {
            return;
        }

        // Contextual patterns: only flag operational/internal radio workflow, NOT legitimate music format mentions like "disponible en MP3 y FLAC"
        $operationalPatterns = [
            '/\b(?:adjuntamos|te\s+enviamos|enviamos\s+el|hemos\s+recibido\s+el)\s+(?:archivo\s+)?(?:mp3|wav|flac|zip|wetranfer|wetransfer)\b/iu',
            '/\b(?:attached|we\s+are\s+sending|please\s+find\s+attached|received\s+the)\s+(?:mp3|wav|flac|audio\s+file|press\s+kit)\b/iu',
            '/\b(?:permiso\s+de\s+emisi[oó]n|autorizaci[oó]n\s+pendiente|material\s+pendiente|solicitud\s+de\s+material(?:es)?|faltan\s+los\s+archivos|completar\s+mi\s+lanzamiento)\b/iu',
            '/\b(?:broadcast\s+permission|pending\s+clearance|missing\s+materials|material\s+request|complete\s+my\s+release)\b/iu',
            '/\b(?:descarga\s+privada|enlace\s+de\s+descarga\s+para\s+radio|carpeta\s+compartida\s+para\s+emisi[oó]n)\b/iu',
        ];

        $replyPatterns = [
            '/^\s*(?:re:|fwd:|rv:|aw:)\s*/iu',
            '/\b(?:en\s+respuesta\s+a\s+(?:tu|su)\s+correo|gracias\s+por\s+contactar\s+con\s+seven\s+rock|te\s+respondemos\s+con\s+los\s+datos)\b/iu',
            '/\b(?:in\s+reply\s+to\s+your\s+email|thank\s+you\s+for\s+reaching\s+out|here\s+are\s+the\s+requested\s+files)\b/iu',
        ];

        $matchedOperational = null;
        foreach ($operationalPatterns as $pattern) {
            if (preg_match($pattern, $combined, $m)) {
                $matchedOperational = $m[0];
                break;
            }
        }

        $matchedReply = null;
        foreach ($replyPatterns as $pattern) {
            if (preg_match($pattern, $combined, $m)) {
                $matchedReply = $m[0];
                break;
            }
        }

        // Also inspect ingestion / sanitized meta signals if present (read-only)
        $hasHeldIngestion = ExternalNewsIngestion::query()
            ->where('post_id', $post->id)
            ->whereIn('result_status', ['held_review', 'rejected', 'duplicate'])
            ->exists();

        if ($matchedReply !== null) {
            $findings[] = [
                'language' => $lang,
                'reason_code' => 'technical_reply_as_news',
                'severity' => EditorialSupervisorFinding::SEVERITY_CONFIRMED,
                'summary' => 'El texto presenta rasgos de respuesta técnica o correo de seguimiento publicado como noticia independiente.',
                'evidence' => $this->sanitizeEvidence($matchedReply.' — '.$plain),
                'suggested_action' => 'Confirmar si corresponde a una respuesta de materiales (#caso) y retirar la publicación duplicada manualmente.',
            ];
        }

        if ($matchedOperational !== null || $hasHeldIngestion) {
            $findings[] = [
                'language' => $lang,
                'reason_code' => 'operational_note_in_public_post',
                'severity' => $matchedOperational !== null
                    ? EditorialSupervisorFinding::SEVERITY_CONFIRMED
                    : EditorialSupervisorFinding::SEVERITY_NEEDS_REVIEW,
                'summary' => $matchedOperational !== null
                    ? 'Se detectan notas operativas internas (recepción de MP3, permisos o gestión de materiales) en texto público.'
                    : 'El artículo está vinculado a una ingesta retenida o marcada en revisión.',
                'evidence' => $this->sanitizeEvidence(($matchedOperational ?? 'ingesta retenida').' — '.$plain),
                'suggested_action' => 'Eliminar referencias internas de gestión/recepción y conservar únicamente información editorial verificable.',
            ];
        }
    }

    /**
     * @param  list<array<string, mixed>>  $findings
     */
    private function checkPlaceholderOrFillerText(string $plain, string $lang, array &$findings): void
    {
        if ($plain === '') {
            return;
        }

        $fillerPatterns = [
            '/\b(?:no\s+se\s+(?:ha|han)\s+proporcionado\s+(?:detalles|informaci[oó]n|datos)|informaci[oó]n\s+no\s+disponible\s+en\s+el\s+comunicado|pendiente\s+de\s+confirmar\s+detalles)\b/iu',
            '/\b(?:no\s+details\s+(?:were|have\s+been)\s+provided|information\s+not\s+available\s+in\s+the\s+press\s+release|lorem\s+ipsum|tbd|to\s+be\s+announced\s+later)\b/iu',
            '/\b(?:este\s+art[ií]culo\s+se\s+actualizar[aá]\s+cuando|sin\s+datos\s+suficientes\s+sobre\s+el\s+lanzamiento)\b/iu',
        ];

        foreach ($fillerPatterns as $pattern) {
            if (preg_match($pattern, $plain, $m)) {
                $findings[] = [
                    'language' => $lang,
                    'reason_code' => 'filler_or_placeholder_text',
                    'severity' => EditorialSupervisorFinding::SEVERITY_CONFIRMED,
                    'summary' => 'El texto incluye relleno que describe información ausente en lugar de comunicar una novedad musical.',
                    'evidence' => $this->sanitizeEvidence($m[0].' — '.$plain),
                    'suggested_action' => 'Sustituir las frases de relleno por hechos verificados del comunicado o retirar el bloque.',
                ];
                break;
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $findings
     */
    private function checkLinks(Post $post, string $esPlain, string $enPlain, array &$findings): void
    {
        $urls = [];
        $sourceUrl = trim((string) ($post->source_url ?? ''));
        if ($sourceUrl !== '') {
            $urls[] = $sourceUrl;
        }

        foreach ([$esPlain, $enPlain] as $text) {
            if (preg_match_all('/https?:\/\/[^\s<>"\'\)]+/i', $text, $matches)) {
                foreach ($matches[0] as $foundUrl) {
                    $urls[] = rtrim($foundUrl, '.,;:');
                }
            }
        }

        $urls = array_values(array_unique($urls));

        foreach ($urls as $url) {
            if (ReleasePublicContentPolicy::isDisallowedPublicUrl($url)) {
                $findings[] = [
                    'language' => 'both',
                    'reason_code' => 'disallowed_or_private_link',
                    'severity' => EditorialSupervisorFinding::SEVERITY_CONFIRMED,
                    'summary' => 'Se detecta un enlace privado, de descarga interna o impropio para publicación.',
                    'evidence' => $this->sanitizeEvidence($url),
                    'suggested_action' => 'Reemplazar el enlace privado por una URL pública oficial (Spotify, YouTube, Bandcamp o web oficial).',
                ];
                continue;
            }

            if ($this->hasMalformedYoutubeUrl($url)) {
                $findings[] = [
                    'language' => 'both',
                    'reason_code' => 'malformed_public_link',
                    'severity' => EditorialSupervisorFinding::SEVERITY_CONFIRMED,
                    'summary' => 'El enlace de YouTube contiene caracteres o texto pegado al identificador.',
                    'evidence' => $this->sanitizeEvidence($url),
                    'suggested_action' => 'Limpiar el identificador de YouTube para dejar una URL válida de 11 caracteres.',
                ];
            }
        }
    }

    private function hasMalformedYoutubeUrl(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '' || (! str_contains($host, 'youtube.com') && ! str_contains($host, 'youtu.be'))) {
            return false;
        }

        if (str_contains($host, 'youtu.be')) {
            $path = trim((string) parse_url($url, PHP_URL_PATH), '/');

            return $path !== '' && ! preg_match('/^[A-Za-z0-9_-]{11}$/', $path);
        }

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        if (isset($query['v']) && is_string($query['v'])) {
            return ! preg_match('/^[A-Za-z0-9_-]{11}$/', $query['v']);
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $findings
     */
    private function checkBilingualFactualConsistency(string $esTitle, string $esPlain, string $enTitle, string $enPlain, array &$findings): void
    {
        if ($esPlain === '' || $enPlain === '') {
            return;
        }

        preg_match_all('/\b(19\d{2}|20\d{2})\b/', $esTitle.' '.$esPlain, $esYears);
        preg_match_all('/\b(19\d{2}|20\d{2})\b/', $enTitle.' '.$enPlain, $enYears);

        $yearsEs = array_values(array_unique($esYears[1] ?? []));
        $yearsEn = array_values(array_unique($enYears[1] ?? []));
        sort($yearsEs);
        sort($yearsEn);

        if ($yearsEs !== $yearsEn && ($yearsEs !== [] || $yearsEn !== [])) {
            $findings[] = [
                'language' => 'both',
                'reason_code' => 'bilingual_factual_mismatch',
                'severity' => EditorialSupervisorFinding::SEVERITY_NEEDS_REVIEW,
                'summary' => 'Posible discrepancia de años o datos entre la versión ES y EN (requiere revisión humana).',
                'evidence' => $this->sanitizeEvidence(
                    'ES años: '.($yearsEs !== [] ? implode(', ', $yearsEs) : 'ninguno')
                    .' | EN años: '.($yearsEn !== [] ? implode(', ', $yearsEn) : 'ninguno')
                ),
                'suggested_action' => 'Contrastar ambas versiones con la fuente original antes de dar por válidos los datos.',
            ];
        }
    }

    /**
     * @param  list<array<string, mixed>>  $findings
     * @return list<array<string, mixed>>
     */
    private function deduplicateFindings(array $findings): array
    {
        $seen = [];
        $unique = [];
        foreach ($findings as $finding) {
            $key = $finding['language'].'|'.$finding['reason_code'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $unique[] = $finding;
        }

        return $unique;
    }

    private function sanitizeEvidence(string $raw): string
    {
        $clean = preg_replace('/\s+/u', ' ', strip_tags($raw)) ?? '';
        // Redact email addresses or tokens from stored evidence
        $clean = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[email-redactado]', $clean) ?? $clean;

        return Str::limit(trim($clean), 220, '...');
    }
}
