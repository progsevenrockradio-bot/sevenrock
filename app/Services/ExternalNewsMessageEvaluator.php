<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\BandNewsBrief;
use App\Models\EmailSenderSource;
use App\Models\Post;
use App\Support\TextNormalizer;
use Illuminate\Support\Str;

/**
 * Evaluador determinista por mensaje para distinguir noticias musicales publicables,
 * avisos breves legítimos y mensajes no publicables (solicitudes de reseña, propuestas
 * comerciales, conversaciones, spam o fallos técnicos), incluyendo bandas que escriben
 * por primera vez sin autorizarlas ni autorizar su dominio de forma permanente.
 */
class ExternalNewsMessageEvaluator
{
    private const TECHNICAL_SENDERS = [
        'mailer-daemon@',
        'postmaster@',
        'noreply@',
        'no-reply@',
        'no_reply@',
        'bounce@',
        'bounces@',
        'notifications@',
    ];

    private const TECHNICAL_OR_SPAM_PATTERNS = [
        '/\b(?:delivery\s+status\s+notification|undelivered\s+mail\s+returned|mail\s+delivery\s+failed|out\s+of\s+office|auto-?reply|respuesta\s+autom[aá]tica)\b/iu',
        '/\b(?:verification\s+code|c[oó]digo\s+de\s+verificaci[oó]n|password\s+reset|restablecer\s+contrase[ñn]a|security\s+alert|alerta\s+de\s+seguridad|invoice|factura|payment\s+receipt)\b/iu',
    ];

    private const COMMERCIAL_PITCH_PATTERNS = [
        '/\b(?:sponsored\s+post|guest\s+post|link\s+insertion|backlink\s+exchange|paid\s+placement|seo\s+proposal|propuesta\s+comercial|publicidad\s+pagada|patrocinio\s+comercial|tarifa\s+publicitaria|buy\s+followers|compra\s+seguidores)\b/iu',
        '/\b(?:podcast\s+episode|programa\s+de\s+radio|sindicaci[oó]n\s+semanal|entrega\s+semanal\s+del\s+programa)\b/iu',
    ];

    private const REVIEW_REQUEST_PATTERNS = [
        '/\b(?:review\s+request|solicitud\s+de\s+rese[ñn]a|for\s+your\s+review\s+consideration|for\s+airplay\s+and\s+review|te\s+env[ií]o\s+nuestro\s+disco\s+para\s+rese[ñn]a|para\s+que\s+lo\s+rese[ñn][eé]is|critica\s+de\s+disco)\b/iu',
    ];

    private const CONVERSATION_REPLY_PATTERNS = [
        '/^(?:re|rv|fwd|aw)\s*:/iu',
    ];

    private const CONVERSATION_CASUAL_PHRASES = [
        '/\b(?:muchas\s+gracias\s+por\s+(?:tu|la)\s+respuesta|te\s+respondo\s+en\s+cuanto|como\s+te\s+comentaba|un\s+saludo\s+y\s+gracias|received\s+thank\s+you|thanks\s+for\s+getting\s+back)\b/iu',
    ];

    private const MUSICAL_NEWS_KEYWORDS = [
        'single', 'sencillo', 'álbum', 'album', 'disco', 'ep', 'lp', 'videoclip', 'video oficial',
        'official video', 'lyric video', 'estrena', 'estreno', 'lanza', 'lanzamiento', 'publica',
        'presenta', 'gira', 'tour', 'concierto', 'conciertos', 'festival', 'fechas', 'nuevo tema',
        'nueva canción', 'out now', 'releases', 'announces', 'premiere', 'fallece', 'tributo',
        'formación', 'banda', 'rock', 'metal', 'hard rock', 'punk', 'blues rock', 'heavy metal',
    ];

    public function __construct(
        protected LinkSecurityClassifier $linkClassifier,
        protected EmailSafetyValidator $safetyValidator,
        protected ?ExternalNewsDeduplicator $deduplicator = null
    ) {
        $this->deduplicator ??= app(ExternalNewsDeduplicator::class);
    }

    /**
     * @param array{
     *     sender_email: string,
     *     sender_name?: ?string,
     *     subject: string,
     *     clean_text: string,
     *     clean_html: string,
     *     raw_body: string,
     *     raw_headers?: string,
     *     source?: ?EmailSenderSource,
     *     is_authorized_source?: bool,
     *     is_spoofing?: bool,
     *     is_authenticated?: bool,
     *     raw_message_urls?: array<int, string>,
     * } $context
     * @return array{
     *     classification: string,
     *     decision: string,
     *     sender_type: string,
     *     allow_first_time_band: bool,
     *     band_name: ?string,
     *     release_title: ?string,
     *     brief_headline: ?string,
     *     primary_link: ?array{url: string, label: string},
     *     approved_urls: array<int, string>,
     *     rejected_links: array<int, string>,
     *     block_reason: ?string,
     *     required_action: ?string,
     *     security_status: string,
     * }
     */
    public function evaluate(array $context): array
    {
        $senderEmail = strtolower(trim((string) ($context['sender_email'] ?? '')));
        $senderName = trim((string) ($context['sender_name'] ?? ''));
        $subject = trim((string) ($context['subject'] ?? ''));
        $cleanText = trim((string) ($context['clean_text'] ?? ''));
        $combined = trim($subject . "\n" . $cleanText);
        $source = $context['source'] ?? null;
        $isAuthorized = (bool) ($context['is_authorized_source'] ?? false);
        $isSpoofing = (bool) ($context['is_spoofing'] ?? false);
        $isAuthenticated = (bool) ($context['is_authenticated'] ?? false);

        $senderType = $source?->isBlocked()
            ? 'blocked'
            : ($isAuthorized ? 'authorized_source' : 'first_time_band');

        // 1. Seguridad crítica de remitente
        if ($isSpoofing) {
            return $this->reject(
                'incident',
                'hold',
                $senderType,
                'held_security',
                "Posible suplantación detectada en el remitente ({$senderEmail}).",
                'Verificar cabeceras SPF/DKIM/DMARC antes de admitir este correo.'
            );
        }

        if ($senderEmail === '' || ! filter_var($senderEmail, FILTER_VALIDATE_EMAIL)) {
            return $this->reject(
                'spam_technical',
                'discard',
                'unknown',
                'held_security',
                'Remitente ausente o sin dirección de correo válida.',
                'Ignorar mensaje técnico sin remitente editorial válido.'
            );
        }

        if ($source?->isBlocked()) {
            return $this->reject(
                'spam_technical',
                'discard',
                'blocked',
                'held_security',
                "Remitente bloqueado en Fuentes de Correo ({$senderEmail}).",
                'Mantener descartado salvo desbloqueo expreso en Fuentes de Correo.'
            );
        }

        // Nunca confundir Darth Vader ni correos internos propios como noticias externas promocionales
        if ($senderEmail === Post::DARTH_VADER_EMAIL
            || in_array($senderEmail, Post::INTERNAL_EDITORIAL_EMAILS, true)
            || str_ends_with($senderEmail, '@sevenrockradio.com')
        ) {
            return $this->reject(
                'spam_technical',
                'discard',
                'unknown',
                'needs_review',
                'Correo interno o reservado al circuito exclusivo de Darth Vader.',
                'Procesar únicamente en su circuito correspondiente.'
            );
        }

        foreach (self::TECHNICAL_SENDERS as $prefix) {
            if (str_starts_with($senderEmail, $prefix)) {
                return $this->reject(
                    'spam_technical',
                    'discard',
                    'unknown',
                    'discarded',
                    "Remitente automático/técnico no editorial ({$senderEmail}).",
                    'Descartar automáticamente sin publicación ni respuesta.'
                );
            }
        }

        foreach (self::TECHNICAL_OR_SPAM_PATTERNS as $pattern) {
            if (preg_match($pattern, $combined)) {
                return $this->reject(
                    'spam_technical',
                    'discard',
                    $senderType,
                    'discarded',
                    'Mensaje técnico, notificación de rebote o alerta de sistema sin noticia musical.',
                    'Descartado automáticamente del circuito editorial.'
                );
            }
        }

        // 2. Propuestas comerciales / entregas de programas ajenas al circuito de noticias
        foreach (self::COMMERCIAL_PITCH_PATTERNS as $pattern) {
            if (preg_match($pattern, $combined)) {
                return $this->reject(
                    'commercial',
                    'hold',
                    $senderType,
                    'needs_review',
                    'Propuesta comercial, contenido patrocinado o entrega ajena al circuito de noticias.',
                    'Revisar si corresponde a comercialización o programas externos; no publicar como noticia.'
                );
            }
        }

        // 3. Solicitudes de reseña sin anuncio noticioso independiente
        foreach (self::REVIEW_REQUEST_PATTERNS as $pattern) {
            if (preg_match($pattern, $combined) && mb_strlen($cleanText) < 420) {
                return $this->reject(
                    'review_request',
                    'hold',
                    $senderType,
                    'needs_review',
                    'Solicitud de reseña o escucha interna sin comunicado informativo publicable.',
                    'Revisar en la bandeja editorial si procede valorar el material manualmente.'
                );
            }
        }

        // 4. Conversaciones / respuestas sueltas sin cuerpo noticioso
        if ($this->looksLikeCasualReply($subject, $cleanText)) {
            return $this->reject(
                'conversation_reply',
                'hold',
                $senderType,
                'needs_review',
                'Mensaje clasificado como respuesta o conversación sin comunicado noticioso autónomo.',
                'Revisar el hilo en buzón antes de tomar acción editorial.'
            );
        }

        // 5. Inventario seguro de enlaces
        $linksInfo = $this->inspectLinks($combined . "\n" . (string) ($context['raw_body'] ?? ''));

        // 6. Extracción heurística de artista y novedad para bandas nuevas y avisos
        $entities = $this->extractBandAndRelease($subject, $cleanText, $senderName);
        $bandName = $entities['band_name'];
        $releaseTitle = $entities['release_title'];

        // 7. Evaluar pertinencia musical y legitimidad por mensaje
        $hasMusicalSignals = $this->hasMusicalNewsSignals($combined);
        $hasUsableText = mb_strlen($cleanText) >= 55;

        if (! $hasMusicalSignals || ! $hasUsableText) {
            return $this->reject(
                'incident',
                'hold',
                $senderType,
                'needs_review',
                'Faltan datos esenciales o señales verificables de novedad musical en el mensaje.',
                'Revisar el correo original y completar artista, hecho noticioso y enlace público antes de publicar.',
                $bandName,
                $releaseTitle
            );
        }

        // Si el mensaje trae solo enlaces privados/restringidos y ningún enlace público válido ni cuerpo de artículo suficiente
        $primaryLink = $linksInfo['primary_link'];
        if ($linksInfo['rejected_links'] !== [] && $primaryLink === null && mb_strlen($cleanText) < 280) {
            return $this->reject(
                'incident',
                'hold',
                $senderType,
                'needs_review',
                'El mensaje solo aporta enlaces privados o restringidos (EPK/almacenamiento cerrado) sin enlace público utilizable.',
                'Solicitar enlace público oficial (Spotify, YouTube, Bandcamp o web oficial) antes de publicar.',
                $bandName,
                $releaseTitle,
                $linksInfo['rejected_links']
            );
        }

        // Política para remitente nuevo (banda que escribe por primera vez):
        // La longitud del texto ni la ausencia de spoofing prueban identidad por sí solas.
        // Exige identidad de banda + novedad concreta + evidencia pública verificable del anuncio
        // (enlace público específico verificado o cabeceras criptográficas auténticas + enlace público oficial).
        $allowFirstTimeBand = false;
        if (! $isAuthorized) {
            $hasSpecificPublicEvidence = $primaryLink !== null
                && ! $this->deduplicator->isGenericProfileUrl($primaryLink['url']);
            $hasVerifiedPublicEvidence = $hasSpecificPublicEvidence
                || ($isAuthenticated && $primaryLink !== null);

            if ($bandName === null || ! $hasVerifiedPublicEvidence) {
                return $this->reject(
                    'incident',
                    'hold',
                    'first_time_band',
                    'needs_review',
                    "Remitente nuevo ({$senderEmail}) sin evidencia pública verificable suficiente (la longitud o ausencia de spoofing no acreditan legitimidad).",
                    'Confirmar identidad de la banda y verificar enlace público específico del lanzamiento o comunicado antes de aprobar; la dirección no se autorizará automáticamente.',
                    $bandName,
                    $releaseTitle,
                    $linksInfo['rejected_links']
                );
            }
            $allowFirstTimeBand = true;
        }

        // 8. Decisión: Noticia completa (`article`) vs. Aviso breve (`brief`)
        $isSufficientForArticle = $this->isSufficientForFullArticle($cleanText);

        if (! $isSufficientForArticle) {
            if ($primaryLink === null || $bandName === null) {
                return $this->reject(
                    'incident',
                    'hold',
                    $senderType,
                    'needs_review',
                    'Comunicado breve sin enlace público válido o sin identificación clara de la banda/artista.',
                    'Verificar el nombre de la banda y añadir un enlace público válido para publicar como aviso breve o ampliar la noticia.',
                    $bandName,
                    $releaseTitle,
                    $linksInfo['rejected_links']
                );
            }

            $headline = $this->buildBriefHeadline($bandName, $releaseTitle, $subject, $cleanText, $primaryLink['label']);

            return [
                'classification'        => 'brief',
                'decision'              => 'publish_brief',
                'sender_type'           => $senderType,
                'allow_first_time_band' => $allowFirstTimeBand,
                'band_name'             => $bandName,
                'release_title'         => $releaseTitle,
                'brief_headline'        => $headline,
                'primary_link'          => $primaryLink,
                'approved_urls'         => $linksInfo['approved_urls'],
                'rejected_links'        => $linksInfo['rejected_links'],
                'block_reason'          => null,
                'required_action'       => null,
                'security_status'       => 'passed',
            ];
        }

        return [
            'classification'        => 'article',
            'decision'              => 'process_article',
            'sender_type'           => $senderType,
            'allow_first_time_band' => $allowFirstTimeBand,
            'band_name'             => $bandName,
            'release_title'         => $releaseTitle,
            'brief_headline'        => null,
            'primary_link'          => $primaryLink,
            'approved_urls'         => $linksInfo['approved_urls'],
            'rejected_links'        => $linksInfo['rejected_links'],
            'block_reason'          => null,
            'required_action'       => null,
            'security_status'       => 'passed',
        ];
    }

    protected function looksLikeCasualReply(string $subject, string $cleanText): bool
    {
        foreach (self::CONVERSATION_CASUAL_PHRASES as $pattern) {
            if (preg_match($pattern, $cleanText) && mb_strlen($cleanText) < 320 && ! $this->hasMusicalNewsSignals($cleanText)) {
                return true;
            }
        }

        $isRe = false;
        foreach (self::CONVERSATION_REPLY_PATTERNS as $p) {
            if (preg_match($p, $subject)) {
                $isRe = true;
                break;
            }
        }

        if ($isRe && mb_strlen($cleanText) < 220) {
            return true;
        }

        return false;
    }

    protected function hasMusicalNewsSignals(string $text): bool
    {
        $lower = mb_strtolower($text);
        foreach (self::MUSICAL_NEWS_KEYWORDS as $kw) {
            if (str_contains($lower, $kw)) {
                return true;
            }
        }

        return false;
    }

    protected function isSufficientForFullArticle(string $cleanText): bool
    {
        $normalized = trim(preg_replace('/https?:\/\/\S+/i', '', $cleanText) ?? $cleanText);
        $normalized = trim(preg_replace('/\s+/', ' ', $normalized) ?? $normalized);
        $wordCount = str_word_count(preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $normalized) ?? $normalized);

        return mb_strlen($normalized) >= 220 || $wordCount >= 36;
    }

    /**
     * Inspecciona URLs del mensaje usando LinkSecurityClassifier y selecciona el enlace público prioritario.
     *
     * @return array{primary_link: ?array{url: string, label: string}, approved_urls: array<int, string>, rejected_links: array<int, string>}
     */
    public function inspectLinks(string $text): array
    {
        preg_match_all('#https?://[^\s<>"\'\)]+#i', $text, $matches);
        $urls = array_values(array_unique(array_map(static fn (string $u): string => rtrim($u, '.,;:!?)]'), $matches[0] ?? [])));

        $approvedUrls = [];
        $rejectedLinks = [];
        $audioCandidate = null;
        $videoCandidate = null;
        $readCandidate = null;

        foreach ($urls as $url) {
            $lower = strtolower($url);
            if (str_contains($lower, 'unsubscribe') || preg_match('/\.(?:jpg|jpeg|png|webp|gif|svg|avif)(?:\?|$)/i', $lower)) {
                continue;
            }

            $classified = $this->linkClassifier->classify($url);
            $unwrapped = $classified['unwrapped_url'] ?? $url;
            $status = $classified['classification'] ?? 'unknown';

            if (in_array($status, ['suspicious', 'restricted_private', 'under_embargo'], true)) {
                $rejectedLinks[] = $classified['redacted_url'] ?? $url;
                continue;
            }

            if ($status === 'verified_public' || $status === 'unverified_public') {
                $host = strtolower((string) parse_url($unwrapped, PHP_URL_HOST));
                $approvedUrls[] = $unwrapped;

                if ($videoCandidate === null && (str_contains($host, 'youtube.com') || str_contains($host, 'youtu.be') || str_contains($host, 'vimeo.com'))) {
                    $videoCandidate = ['url' => $unwrapped, 'label' => BandNewsBrief::LABEL_VIDEO];
                } elseif ($audioCandidate === null && preg_match('/(?:spotify\.com|bandcamp\.com|soundcloud\.com|music\.apple\.com|deezer\.com|tidal\.com|music\.youtube\.com)/i', $host)) {
                    $audioCandidate = ['url' => $unwrapped, 'label' => BandNewsBrief::LABEL_LISTEN];
                } elseif ($readCandidate === null && ! str_contains($host, 'sevenrockradio.com')) {
                    $readCandidate = ['url' => $unwrapped, 'label' => BandNewsBrief::LABEL_READ];
                }
            }
        }

        $primaryLink = $audioCandidate ?? $videoCandidate ?? $readCandidate;

        return [
            'primary_link'   => $primaryLink,
            'approved_urls'  => array_values(array_unique($approvedUrls)),
            'rejected_links' => array_values(array_unique($rejectedLinks)),
        ];
    }

    /**
     * Extrae nombre de banda y título de lanzamiento de asunto y cuerpo sin inventar datos.
     *
     * @return array{band_name: ?string, release_title: ?string}
     */
    public function extractBandAndRelease(string $subject, string $cleanText, ?string $senderName = null): array
    {
        $cleanSubject = preg_replace('/^(?:(?:press\s+release|nota\s+de\s+prensa|comunicado|nuevo\s+single|new\s+single|re|fwd)\s*[:\-–—]\s*)+/iu', '', trim($subject)) ?? trim($subject);
        $bandName = null;
        $releaseTitle = null;

        // Patrón «Título» o "Título" o 'Título'
        if (preg_match('/[«“"]([^»”"]{2,80})[»”"]/u', $subject . ' ' . $cleanText, $m)) {
            $releaseTitle = trim($m[1]);
        }

        // Patrón "Banda presenta/estrena/lanza ... «Título»"
        if (preg_match('/^\s*([A-ZÁÉÍÓÚÑ0-9][\p{L}\p{N}\s&\.\'’\-]{1,48}?)\s+(?:presenta|estrena|lanza|publica|anuncia|releases?|presents?|unveils?|shares?)\b/iu', $cleanSubject, $m)) {
            $bandName = trim($m[1]);
        } elseif (preg_match('/^\s*([A-ZÁÉÍÓÚÑ0-9][\p{L}\p{N}\s&\.\'’\-]{1,48}?)\s*[-–—:|]\s*([^\-–—|]{2,80})/u', $cleanSubject, $m)) {
            $bandName = trim($m[1]);
            $releaseTitle ??= trim(trim($m[2]), "\"'«»“” ");
        } elseif (preg_match('/\b([A-ZÁÉÍÓÚÑ0-9][\p{L}\p{N}\s&\.\'’\-]{1,45}?)\s+(?:presenta|estrena|lanza|publica|anuncia)\b/iu', $cleanText, $m)) {
            $candidate = trim($m[1]);
            if (mb_strlen($candidate) >= 2 && ! preg_match('/^(?:hola|buenas|estimados|adjunto|aquí)$/iu', $candidate)) {
                $bandName = $candidate;
            }
        }

        if ($bandName === null && $senderName !== null) {
            $cleanSenderName = trim(preg_replace('/\b(?:pr|press|prensa|management|records|agency)\b/iu', '', $senderName) ?? $senderName);
            if ($cleanSenderName !== '' && mb_strlen($cleanSenderName) <= 45) {
                $bandName = $cleanSenderName;
            }
        }

        if ($bandName !== null) {
            $bandName = TextNormalizer::normalizeTitle(trim($bandName, " \t\n\r\0\x0B-:—"));
            if ($bandName === '') {
                $bandName = null;
            }
        }

        if ($releaseTitle !== null) {
            $releaseTitle = trim($releaseTitle, " \t\n\r\0\x0B\"'«»“”");
            if ($releaseTitle === '') {
                $releaseTitle = null;
            }
        }

        return [
            'band_name'     => $bandName ? Str::limit($bandName, 120, '') : null,
            'release_title' => $releaseTitle ? Str::limit($releaseTitle, 120, '') : null,
        ];
    }

    public function buildBriefHeadline(
        string $bandName,
        ?string $releaseTitle,
        string $subject,
        string $cleanText,
        string $linkLabel
    ): string {
        $lower = mb_strtolower($subject . ' ' . $cleanText);
        $kind = 'novedad';
        if (str_contains($lower, 'videoclip') || str_contains($lower, 'video oficial') || str_contains($lower, 'music video') || $linkLabel === BandNewsBrief::LABEL_VIDEO) {
            $kind = 'videoclip';
        } elseif (str_contains($lower, 'álbum') || str_contains($lower, 'album') || str_contains($lower, 'disco')) {
            $kind = 'álbum';
        } elseif (str_contains($lower, 'ep ') || preg_match('/\bep\b/i', $lower)) {
            $kind = 'EP';
        } elseif (str_contains($lower, 'gira') || str_contains($lower, 'concierto') || str_contains($lower, 'tour') || str_contains($lower, 'festival')) {
            $kind = 'concierto';
        } elseif (str_contains($lower, 'single') || str_contains($lower, 'sencillo') || str_contains($lower, 'tema') || str_contains($lower, 'canción')) {
            $kind = 'sencillo';
        }

        if ($releaseTitle !== null && $releaseTitle !== '') {
            return match ($kind) {
                'videoclip' => "{$bandName} estrena su videoclip «{$releaseTitle}»",
                'álbum'     => "{$bandName} presenta su nuevo álbum «{$releaseTitle}»",
                'EP'        => "{$bandName} presenta su nuevo EP «{$releaseTitle}»",
                'concierto' => "{$bandName} anuncia fechas de «{$releaseTitle}»",
                'sencillo'  => "{$bandName} presenta su nuevo sencillo «{$releaseTitle}»",
                default     => "{$bandName} presenta «{$releaseTitle}»",
            };
        }

        $shortFact = Str::limit(trim(preg_replace('/\s+/', ' ', strip_tags($cleanText)) ?? ''), 95, '…');
        if ($shortFact !== '' && str_starts_with(mb_strtolower($shortFact), mb_strtolower($bandName))) {
            return $shortFact;
        }

        return "{$bandName}: " . ($shortFact !== '' ? $shortFact : Str::limit($subject, 95, '…'));
    }

    /**
     * @param array<int, string> $rejectedLinks
     */
    protected function reject(
        string $classification,
        string $decision,
        string $senderType,
        string $securityStatus,
        string $reason,
        string $action,
        ?string $bandName = null,
        ?string $releaseTitle = null,
        array $rejectedLinks = []
    ): array {
        return [
            'classification'        => $classification,
            'decision'              => $decision,
            'sender_type'           => $senderType,
            'allow_first_time_band' => false,
            'band_name'             => $bandName,
            'release_title'         => $releaseTitle,
            'brief_headline'        => null,
            'primary_link'          => null,
            'approved_urls'         => [],
            'rejected_links'        => $rejectedLinks,
            'block_reason'          => $reason,
            'required_action'       => $action,
            'security_status'       => $securityStatus,
        ];
    }
}

