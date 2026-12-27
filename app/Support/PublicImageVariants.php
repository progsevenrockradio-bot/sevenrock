<?php

namespace App\Support;

final class PublicImageVariants
{
    /** Pre-generated display copies; originals remain available for downloads. */
    private const DISPLAY_VARIANTS = [
        'https://media.sevenrockradio.com/theme/V8aldDtbfmAMGA0yl4lFfgiJlydFwwYcKSGlOHDl.png' => 'assets/optimized/sevenrock-logo-4fef4039-512.webp',
    ];

    public static function forDisplay(?string $url): ?string
    {
        $path = self::DISPLAY_VARIANTS[$url ?? ''] ?? null;

        return $path !== null && is_file(public_path($path)) ? asset($path) : $url;
    }
}
