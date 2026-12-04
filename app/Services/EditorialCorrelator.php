<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\BandNewsBrief;
use App\Models\Post;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class EditorialCorrelator
{
    public function __construct(
        protected EmailSecurityVerifier $securityVerifier
    ) {}

    /**
     * Busca y correlaciona un correo de corrección contra publicaciones previas en una ventana de 30 días.
     *
     * @param array $incomingData Datos del correo entrante (sender, subject, body, message_id, raw_headers, artist_name)
     * @return array [
     *     'has_match'         => bool,
     *     'is_confident'      => bool,      // Puntuación >= 70 y evidencia de identidad
     *     'is_ambiguous'      => bool,      // Puntuación entre 40 y 69
     *     'is_spoofed'        => bool,      // Intento de suplantación detectado
     *     'target_post'       => ?Post,
     *     'correlation_score' => int,
     *     'evidences'         => array<string>,
     *     'detected_diff'     => array,
     * ]
     */
    public function correlate(array $incomingData): array
    {
        $sender = strtolower(trim((string) ($incomingData['sender'] ?? '')));
        $subject = (string) ($incomingData['subject'] ?? '');
        $body = (string) ($incomingData['body'] ?? '');
        $rawHeaders = (string) ($incomingData['raw_headers'] ?? '');
        $incomingArtist = trim((string) ($incomingData['artist_name'] ?? ''));

        // Candidatos en ventana de 30 días
        $candidates = Post::query()
            ->where('created_at', '>=', now()->subDays(30))
            ->orderByDesc('created_at')
            ->get();

        $bestMatch = null;
        $bestBrief = null;
        $highestScore = 0;
        $bestEvidences = [];
        $isSpoofed = false;

        $normalizedSubject = mb_strtolower(trim(preg_replace('/\s+/', ' ', $subject)));
        $cleanSubject = preg_replace('/^(?:re|fwd|fe\s+de\s+erratas?|correcci[oó]n|rectificaci[oó]n|actualizaci[oó]n|versi[oó]n\s+actualizada)\s*[:—–-]\s*/iu', '', $normalizedSubject);

        foreach ($candidates as $post) {
            $score = 0;
            $evidences = [];

            $postSubject = mb_strtolower(trim((string) ($post->source_subject ?: $post->title)));
            $cleanPostSubject = preg_replace('/^(?:re|fwd|fe\s+de\s+erratas?|correcci[oó]n|rectificaci[oó]n|actualizaci[oó]n|versi[oó]n\s+actualizada)\s*[:—–-]\s*/iu', '', $postSubject);
            $postAuthor = strtolower(trim((string) ($post->author_email ?? '')));

            // 1. REGLA DE BLOQUEO DE ARTISTA: Si ambos definen artista y difieren claramente, descartar candidato
            if ($incomingArtist !== '') {
                $postTitleLower = mb_strtolower($post->title);
                $incomingArtistLower = mb_strtolower($incomingArtist);

                // Si el post anterior no menciona al artista entrante de ninguna forma
                if (!str_contains($postTitleLower, $incomingArtistLower) && !str_contains($postSubject, $incomingArtistLower)) {
                    continue; // Puntuación 0 inmediata para este candidato
                } else {
                    $score += 30;
                    $evidences[] = "Coincidencia exacta de entidad artística: '{$incomingArtist}'";
                }
            }

            // 2. Identidad del Remitente
            if ($sender !== '' && $sender === $postAuthor) {
                if ($rawHeaders !== '') {
                    $authResult = $this->securityVerifier->verify($sender, $rawHeaders);
                    if (($authResult['is_spoofing'] ?? false) || ($authResult['status'] ?? '') === 'spoofing_detected') {
                        $isSpoofed = true;
                        Log::warning("EditorialCorrelator: Intento de correlación con remitente falsificado.", [
                            'sender'    => $sender,
                            'target_id' => $post->id,
                        ]);
                        continue;
                    }
                }
                $score += 30;
                $evidences[] = "Mismo remitente verificado: '{$sender}'";
            }

            // 3. Referencia en Asunto / Titular
            if ($cleanSubject !== '' && $cleanPostSubject !== '') {
                if ($cleanSubject === $cleanPostSubject || str_contains($cleanSubject, $cleanPostSubject) || str_contains($cleanPostSubject, $cleanSubject)) {
                    $score += 25;
                    $evidences[] = "Coincidencia temática directa en asunto: '{$cleanPostSubject}'";
                } else {
                    similar_text($cleanSubject, $cleanPostSubject, $perc);
                    if ($perc >= 80.0) {
                        $score += 20;
                        $evidences[] = "Alta similitud en asunto (" . round($perc, 1) . "%)";
                    }
                }
            }

            // 4. Proximidad Temporal
            $hoursDiff = $post->created_at ? abs(now()->diffInHours($post->created_at)) : 999;
            if ($hoursDiff <= 72) {
                $score += 15;
                $evidences[] = "Comunicado original recibido hace {$hoursDiff} horas (<= 72h)";
            } elseif ($hoursDiff <= 168) {
                $score += 5;
                $evidences[] = "Comunicado original recibido hace {$hoursDiff} horas (<= 7 días)";
            }

            if ($score > $highestScore) {
                $highestScore = $score;
                $bestMatch = $post;
                $bestBrief = null;
                $bestEvidences = $evidences;
            }
        }

        // Buscar también entre avisos breves recientes en ambos buzones
        if (Schema::hasTable('band_news_briefs')) {
            $briefCandidates = BandNewsBrief::query()
                ->where('created_at', '>=', now()->subDays(30))
                ->orderByDesc('created_at')
                ->get();

            foreach ($briefCandidates as $brief) {
                $score = 0;
                $evidences = [];
                $briefText = mb_strtolower($brief->artist_name . ' ' . $brief->headline);

                if ($incomingArtist !== '') {
                    $incomingArtistLower = mb_strtolower($incomingArtist);
                    if (! str_contains($briefText, $incomingArtistLower)) {
                        continue;
                    }
                    $score += 35;
                    $evidences[] = "Coincidencia de artista en aviso breve: '{$brief->artist_name}'";
                }

                if ($sender !== '' && strtolower(trim((string) $brief->sender_email)) === $sender) {
                    $score += 25;
                    $evidences[] = "Mismo remitente en aviso breve: '{$sender}'";
                }

                similar_text($cleanSubject, mb_strtolower($brief->headline), $perc);
                if ($perc >= 60.0 || ($cleanSubject !== '' && str_contains(mb_strtolower($brief->headline), $cleanSubject))) {
                    $score += 25;
                    $evidences[] = "Coincidencia con aviso breve #{$brief->id} (buzón {$brief->source_mailbox})";
                }

                if ($score > $highestScore) {
                    $highestScore = $score;
                    $bestMatch = null;
                    $bestBrief = $brief;
                    $bestEvidences = $evidences;
                }
            }
        }

        // Evaluar nivel de confianza
        $isConfident = $highestScore >= 70 && ($bestMatch !== null || $bestBrief !== null);
        $isAmbiguous = $highestScore >= 40 && $highestScore < 70 && ($bestMatch !== null || $bestBrief !== null);

        $detectedDiff = [];
        if ($bestMatch) {
            $detectedDiff = $this->calculateDiff($bestMatch, $incomingData);
        } elseif ($bestBrief) {
            $detectedDiff = $this->calculateBriefDiff($bestBrief, $incomingData);
        }

        return [
            'has_match'         => $bestMatch !== null || $bestBrief !== null,
            'is_confident'      => $isConfident,
            'is_ambiguous'      => $isAmbiguous,
            'is_spoofed'        => $isSpoofed,
            'target_post'       => $bestMatch,
            'target_brief'      => $bestBrief,
            'correlation_score' => $highestScore,
            'evidences'         => $bestEvidences,
            'detected_diff'     => $detectedDiff,
        ];
    }

    /**
     * Detecta cambios contradictorios relevantes NO anunciados expresamente
     * (fechas, recintos/salas o títulos de evento discrepantes) respecto a un Post o BandNewsBrief previo
     * de cualquiera de los dos buzones, sin confundir un lanzamiento distinto del mismo artista.
     *
     * @param array{
     *   sender?: string,
     *   subject?: string,
     *   body?: string,
     *   artist_name?: ?string,
     *   release_title?: ?string,
     *   mailbox?: ?string,
     *   canonical_url?: ?string,
     * } $incomingData
     * @return array{
     *   has_contradiction: bool,
     *   target_post: ?Post,
     *   target_brief: ?BandNewsBrief,
     *   correlation_score: int,
     *   evidences: array<int, string>,
     *   detected_diff: array<string, mixed>,
     * }
     */
    public function detectUnannouncedContradiction(array $incomingData): array
    {
        $artist = trim((string) ($incomingData['artist_name'] ?? ''));
        $releaseTitle = trim((string) ($incomingData['release_title'] ?? ''));
        $subject = (string) ($incomingData['subject'] ?? '');
        $body = (string) ($incomingData['body'] ?? '');
        $incomingText = $subject . "\n" . $body;
        $incomingFacts = $this->extractComparableFacts($incomingText);
        $incomingMailbox = (string) ($incomingData['mailbox'] ?? 'desconocido');

        if ($artist === '') {
            return [
                'has_contradiction' => false,
                'target_post'       => null,
                'target_brief'      => null,
                'correlation_score' => 0,
                'evidences'         => [],
                'detected_diff'     => [],
            ];
        }

        $artistLower = mb_strtolower($artist);
        $releaseLower = mb_strtolower($releaseTitle);

        $posts = Post::query()
            ->with('sanitizedMeta')
            ->where('created_at', '>=', now()->subDays(30))
            ->orderByDesc('created_at')
            ->take(40)
            ->get();

        foreach ($posts as $post) {
            $postTitleLower = mb_strtolower((string) $post->title);
            $postSourceSubjLower = mb_strtolower((string) ($post->source_subject ?? ''));
            if (! str_contains($postTitleLower, $artistLower) && ! str_contains($postSourceSubjLower, $artistLower)) {
                continue;
            }

            // Si el mensaje entrante declara un release_title claro y el post previo menciona otro release distinto (sin coincidencia),
            // se trata de otra novedad del mismo artista y NO de una contradicción.
            $postPlain = $this->flattenPostContent($post);
            if ($releaseLower !== '' && ! str_contains(mb_strtolower($post->title . ' ' . $postPlain), $releaseLower)) {
                $sameTopicScore = 0;
                similar_text($this->stripNewsPrefixes($subject), $this->stripNewsPrefixes((string) ($post->source_subject ?: $post->title)), $pct);
                if ($pct < 68.0) {
                    continue;
                }
            }

            $existingFacts = $this->extractComparableFacts($post->title . "\n" . $postPlain);
            $diffs = $this->compareFacts($existingFacts, $incomingFacts);

            if ($diffs !== []) {
                return [
                    'has_contradiction' => true,
                    'target_post'       => $post,
                    'target_brief'      => null,
                    'correlation_score' => 85,
                    'evidences'         => [
                        "Contradicción factual no anunciada para '{$artist}' respecto al Post #{$post->id}.",
                        ...$diffs['descriptions'],
                    ],
                    'detected_diff' => [
                        'before' => [
                            'target_type' => 'post',
                            'target_id'   => $post->id,
                            'title'       => $post->title,
                            'source'      => $post->author_email,
                            'dates'       => $existingFacts['dates'],
                            'venues'      => $existingFacts['venues'],
                        ],
                        'after' => [
                            'subject' => $subject,
                            'mailbox' => $incomingMailbox,
                            'sender'  => $incomingData['sender'] ?? null,
                            'dates'   => $incomingFacts['dates'],
                            'venues'  => $incomingFacts['venues'],
                        ],
                        'changes' => $diffs['changes'],
                    ],
                ];
            }
        }

        if (Schema::hasTable('band_news_briefs')) {
            $briefs = BandNewsBrief::query()
                ->where('created_at', '>=', now()->subDays(30))
                ->orderByDesc('created_at')
                ->take(40)
                ->get();

            foreach ($briefs as $brief) {
                if (mb_strtolower($brief->artist_name) !== $artistLower) {
                    continue;
                }
                if ($releaseLower !== '' && ! str_contains(mb_strtolower($brief->headline), $releaseLower)) {
                    similar_text($this->stripNewsPrefixes($subject), mb_strtolower($brief->headline), $pct);
                    if ($pct < 65.0) {
                        continue;
                    }
                }
                $existingFacts = $this->extractComparableFacts($brief->headline);
                $diffs = $this->compareFacts($existingFacts, $incomingFacts);
                if ($diffs !== []) {
                    return [
                        'has_contradiction' => true,
                        'target_post'       => null,
                        'target_brief'      => $brief,
                        'correlation_score' => 80,
                        'evidences'         => [
                            "Contradicción factual no anunciada para '{$artist}' respecto al aviso breve #{$brief->id}.",
                            ...$diffs['descriptions'],
                        ],
                        'detected_diff' => [
                            'before' => [
                                'target_type' => 'band_news_brief',
                                'target_id'   => $brief->id,
                                'title'       => $brief->headline,
                                'source'      => $brief->source_mailbox ?: $brief->sender_email,
                                'dates'       => $existingFacts['dates'],
                                'venues'      => $existingFacts['venues'],
                            ],
                            'after' => [
                                'subject' => $subject,
                                'mailbox' => $incomingMailbox,
                                'sender'  => $incomingData['sender'] ?? null,
                                'dates'   => $incomingFacts['dates'],
                                'venues'  => $incomingFacts['venues'],
                            ],
                            'changes' => $diffs['changes'],
                        ],
                    ];
                }
            }
        }

        return [
            'has_contradiction' => false,
            'target_post'       => null,
            'target_brief'      => null,
            'correlation_score' => 0,
            'evidences'         => [],
            'detected_diff'     => [],
        ];
    }

    /**
     * Calcula las diferencias esenciales entre el post existente y los datos entrantes.
     */
    protected function calculateDiff(Post $post, array $incomingData): array
    {
        $existingFacts = $this->extractComparableFacts($post->title . "\n" . $this->flattenPostContent($post));
        $incomingFacts = $this->extractComparableFacts(((string) ($incomingData['subject'] ?? '')) . "\n" . ((string) ($incomingData['body'] ?? '')));

        $diff = [
            'original_title'   => $post->title,
            'incoming_subject' => $incomingData['subject'] ?? '',
            'original_status'  => $post->status,
            'is_published'     => $post->is_published,
            'before'           => [
                'title'  => $post->title,
                'source' => $post->author_email,
                'dates'  => $existingFacts['dates'],
                'venues' => $existingFacts['venues'],
            ],
            'after'            => [
                'subject' => $incomingData['subject'] ?? '',
                'mailbox' => $incomingData['mailbox'] ?? null,
                'sender'  => $incomingData['sender'] ?? null,
                'dates'   => $incomingFacts['dates'],
                'venues'  => $incomingFacts['venues'],
            ],
        ];

        if ($incomingFacts['dates'] !== []) {
            $diff['new_date_mentioned'] = $incomingFacts['dates'][0];
        }
        if ($incomingFacts['venues'] !== []) {
            $diff['new_venue_mentioned'] = $incomingFacts['venues'][0];
        }

        return $diff;
    }

    protected function calculateBriefDiff(BandNewsBrief $brief, array $incomingData): array
    {
        $existingFacts = $this->extractComparableFacts($brief->headline);
        $incomingFacts = $this->extractComparableFacts(((string) ($incomingData['subject'] ?? '')) . "\n" . ((string) ($incomingData['body'] ?? '')));

        return [
            'original_title'   => $brief->headline,
            'incoming_subject' => $incomingData['subject'] ?? '',
            'original_status'  => $brief->status,
            'is_published'     => $brief->status === BandNewsBrief::STATUS_PUBLISHED,
            'before'           => [
                'title'  => $brief->headline,
                'source' => $brief->source_mailbox ?: $brief->sender_email,
                'dates'  => $existingFacts['dates'],
                'venues' => $existingFacts['venues'],
            ],
            'after'            => [
                'subject' => $incomingData['subject'] ?? '',
                'mailbox' => $incomingData['mailbox'] ?? null,
                'sender'  => $incomingData['sender'] ?? null,
                'dates'   => $incomingFacts['dates'],
                'venues'  => $incomingFacts['venues'],
            ],
        ];
    }

    /**
     * @return array{dates: array<int, string>, venues: array<int, string>}
     */
    protected function extractComparableFacts(string $text): array
    {
        $dates = [];
        if (preg_match_all('/\b\d{1,2}\s+de\s+(?:enero|febrero|marzo|abril|mayo|junio|julio|agosto|septiembre|octubre|noviembre|diciembre)(?:\s+de\s+\d{4})?\b|\b\d{4}-\d{2}-\d{2}\b|\b\d{1,2}\/\d{1,2}\/\d{2,4}\b/iu', $text, $dm)) {
            $dates = array_values(array_unique(array_map(static fn (string $d): string => mb_strtolower(trim($d)), $dm[0])));
        }

        $venues = [];
        if (preg_match_all('/\b(?:sala|club|arena|estadio|teatro|recinto|venue)\s+([A-ZÁÉÍÓÚÑ0-9][\p{L}\p{N}\s\-]{2,35})/iu', $text, $vm)) {
            $venues = array_values(array_unique(array_map(static fn (string $v): string => mb_strtolower(trim($v)), $vm[0])));
        }

        return [
            'dates'  => $dates,
            'venues' => $venues,
        ];
    }

    /**
     * @param array{dates: array<int, string>, venues: array<int, string>} $existing
     * @param array{dates: array<int, string>, venues: array<int, string>} $incoming
     * @return array{changes?: array<string, mixed>, descriptions?: array<int, string>}
     */
    protected function compareFacts(array $existing, array $incoming): array
    {
        $changes = [];
        $descriptions = [];

        if ($existing['dates'] !== [] && $incoming['dates'] !== []) {
            $oldDate = $existing['dates'][0];
            $newDate = $incoming['dates'][0];
            if ($oldDate !== $newDate && ! in_array($newDate, $existing['dates'], true)) {
                $changes['date'] = ['before' => $oldDate, 'after' => $newDate];
                $descriptions[] = "Fecha distinta: antes '{$oldDate}' -> ahora '{$newDate}'";
            }
        }

        if ($existing['venues'] !== [] && $incoming['venues'] !== []) {
            $oldVenue = $existing['venues'][0];
            $newVenue = $incoming['venues'][0];
            if ($oldVenue !== $newVenue && ! in_array($newVenue, $existing['venues'], true)) {
                $changes['venue'] = ['before' => $oldVenue, 'after' => $newVenue];
                $descriptions[] = "Recinto distinto: antes '{$oldVenue}' -> ahora '{$newVenue}'";
            }
        }

        if ($changes === []) {
            return [];
        }

        return [
            'changes'      => $changes,
            'descriptions' => $descriptions,
        ];
    }

    protected function flattenPostContent(Post $post): string
    {
        $content = $post->content;
        if (is_array($content)) {
            return implode(' ', array_map(static fn ($b): string => is_array($b) ? (string) ($b['value'] ?? '') : (string) $b, $content));
        }

        return strip_tags((string) $content);
    }

    protected function stripNewsPrefixes(string $text): string
    {
        return mb_strtolower(trim(preg_replace('/^(?:re|fwd|press\s+release|nota\s+de\s+prensa|fe\s+de\s+erratas?|correcci[oó]n|rectificaci[oó]n|versi[oó]n\s+actualizada)\s*[:—–-]\s*/iu', '', $text) ?? $text));
    }
}
