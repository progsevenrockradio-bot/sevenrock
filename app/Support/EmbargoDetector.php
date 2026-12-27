<?php

declare(strict_types=1);

namespace App\Support;

class EmbargoDetector
{
    /**
     * Explicit negations that indicate the release has NO embargo.
     * Note: Spanish "sin embargo" alone is a conjunction ("however"), so we match
     * specific phrases like "sin embargo editorial", "no hay embargo", "libre de embargo".
     */
    protected static array $negationPatterns = [
        '/\bthere\s+is\s+no\s+embargo(?:\s+on\s+(?:this|the)\s+(?:single|track|album|ep|release))?\b/iu',
        '/\bno\s+embargo(?:\s+on\s+(?:this|the)\s+(?:single|track|album|ep|release))?\b/iu',
        '/\bnot\s+under\s+embargo\b/iu',
        '/\bnot\s+embargoed\b/iu',
        '/\bfree\s+of\s+embargo\b/iu',
        '/\bno\s+hay\s+embargo\b/iu',
        '/\bsin\s+embargo\s+(?:editorial|alguno|activo|vigente|de\s+prensa)\b/iu',
        '/\blibre\s+de\s+embargo\b/iu',
        '/\bno\s+est[aá]\s+embargad[oa]\b/iu',
    ];

    /**
     * Patrones de expresión regular para detectar condiciones de embargo y confidencialidad.
     */
    protected static array $patterns = [
        '/\bunder\s+embargo\b/i',
        '/\bbajo\s+embargo\b/i',
        '/\b(?:estricto\s+)?embargo(?:\s+hasta)?\b/i',
        '/\bnot\s+for\s+immediate\s+release\b/i',
        '/\bembargoed\s+until\b/i',
        '/\bdo\s+not\s+publish\s+before\b/i',
        '/\bno\s+publicar\s+antes\s+de\b/i',
        '/\bstrictly\s+confidential\b/i',
        '/\bestrictamente\s+confidencial\b/i',
        '/\bconfidential\s+and\s+privileged\b/i',
        '/\bmaterial\s+privado\b/i',
        '/\bprivate\s+release\b/i',
        '/\b(?:^|\s)\[?\s*embargo\s*\]?/i',
        '/\b(?:^|\s)\[?\s*confidencial\s*\]?/i',
    ];

    /**
     * Evalúa si el asunto o el cuerpo del correo contienen restricciones de publicación o embargo.
     *
     * @return array ['is_embargoed' => bool, 'reason' => ?string, 'matched_pattern' => ?string, 'explicit_no_embargo' => bool]
     */
    public static function detect(string $subject, string $body): array
    {
        $subjectLower = mb_strtolower($subject);
        $cleanBodyLower = mb_strtolower(strip_tags($body));
        $combined = $subjectLower . "\n" . $cleanBodyLower;

        $explicitNoEmbargo = self::hasExplicitNoEmbargo($combined);

        foreach (self::$patterns as $pattern) {
            if (preg_match($pattern, $subjectLower, $matches)) {
                if ($explicitNoEmbargo && self::isNegatedMatch($subjectLower, $matches[0])) {
                    continue;
                }
                return [
                    'is_embargoed'        => true,
                    'reason'              => 'subject_embargo_detected',
                    'matched_pattern'     => $matches[0],
                    'explicit_no_embargo' => false,
                ];
            }

            if (preg_match($pattern, $cleanBodyLower, $matches)) {
                if ($explicitNoEmbargo && self::isNegatedMatch($cleanBodyLower, $matches[0])) {
                    continue;
                }
                return [
                    'is_embargoed'        => true,
                    'reason'              => 'body_embargo_detected',
                    'matched_pattern'     => $matches[0],
                    'explicit_no_embargo' => false,
                ];
            }
        }

        return [
            'is_embargoed'        => false,
            'reason'              => $explicitNoEmbargo ? 'explicit_no_embargo' : null,
            'matched_pattern'     => null,
            'explicit_no_embargo' => $explicitNoEmbargo,
        ];
    }

    protected static function hasExplicitNoEmbargo(string $text): bool
    {
        foreach (self::$negationPatterns as $neg) {
            if (preg_match($neg, $text)) {
                return true;
            }
        }
        return false;
    }

    protected static function isNegatedMatch(string $text, string $matched): bool
    {
        // Only treat generic "embargo" match as negated if a negation pattern is present
        // and there is no explicit future embargo-until / do-not-publish-before directive.
        if (preg_match('/\b(?:embargoed\s+until|embargado\s+hasta|do\s+not\s+publish\s+before|no\s+publicar\s+antes\s+de|not\s+for\s+immediate\s+release|strictly\s+confidential)\b/i', $text)) {
            return false;
        }
        return stripos($matched, 'embargo') !== false;
    }

    /**
     * Comprobación booleana rápida de si un texto contiene indicadores de embargo.
     */
    public static function isEmbargoed(string $text): bool
    {
        return self::detect('', $text)['is_embargoed'];
    }
}
