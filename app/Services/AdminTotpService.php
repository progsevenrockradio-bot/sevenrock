<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AdminTotpService
{
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function generateSecret(int $length = 32): string
    {
        $secret = '';
        for ($i = 0; $i < $length; $i++) {
            $secret .= self::BASE32_ALPHABET[random_int(0, 31)];
        }

        return $secret;
    }

    public function needsEnrollment(User $user): bool
    {
        return empty($user->totp_confirmed_at) || empty($user->totp_secret);
    }

    public function decryptSecret(User $user): ?string
    {
        $raw = (string) ($user->totp_secret ?? '');
        if ($raw === '') {
            return null;
        }
        try {
            $dec = Crypt::decryptString($raw);
            if (preg_match('/^[A-Z2-7]+=*$/', $dec)) {
                return $dec;
            }
        } catch (\Throwable) {
        }

        return null;
    }

    public function hasValidEnrolledTotp(User $user): bool
    {
        return ! empty($user->totp_confirmed_at) && $this->decryptSecret($user) !== null;
    }

    public function getOtpAuthUri(User $user, string $base32Secret): string
    {
        $issuer = rawurlencode('Seven Rock Radio Admin');
        $label = rawurlencode('Seven Rock Radio:' . $user->email);

        return "otpauth://totp/{$label}?secret={$base32Secret}&issuer={$issuer}&algorithm=SHA1&digits=6&period=30";
    }

    public function verifyCode(string $base32Secret, string $code, int $window = 1, ?int $timestamp = null): bool
    {
        $clean = preg_replace('/\s+/', '', trim($code)) ?? '';
        if (! preg_match('/^\d{6}$/', $clean)) {
            return false;
        }

        $timeSlice = (int) floor(($timestamp ?? time()) / 30);
        for ($offset = -$window; $offset <= $window; $offset++) {
            $expected = $this->computeTotp($base32Secret, $timeSlice + $offset);
            if (hash_equals($expected, $clean)) {
                return true;
            }
        }

        return false;
    }

    public function computeTotp(string $base32Secret, int $timeSlice): string
    {
        $key = $this->base32Decode($base32Secret);
        $timeBytes = pack('N*', 0) . pack('N*', $timeSlice);
        $hash = hash_hmac('sha1', $timeBytes, $key, true);
        $offset = ord(substr($hash, -1)) & 0x0F;
        $binary = (
            ((ord($hash[$offset]) & 0x7F) << 24) |
            ((ord($hash[$offset + 1]) & 0xFF) << 16) |
            ((ord($hash[$offset + 2]) & 0xFF) << 8) |
            (ord($hash[$offset + 3]) & 0xFF)
        );

        return str_pad((string) ($binary % 1000000), 6, '0', STR_PAD_LEFT);
    }

    /**
     * @return array{plain: array<int, string>, hashed: array<int, string>}
     */
    public function generateRecoveryCodes(int $count = 8): array
    {
        $plain = [];
        $hashed = [];
        for ($i = 0; $i < $count; $i++) {
            $code = strtoupper(Str::random(5) . '-' . Str::random(5));
            $plain[] = $code;
            $hashed[] = Hash::make($code);
        }

        return ['plain' => $plain, 'hashed' => $hashed];
    }

    public function consumeRecoveryCode(User $user, string $inputCode): bool
    {
        $raw = (string) ($user->recovery_codes ?? '');
        $codes = json_decode($raw, true);
        if (! is_array($codes) || $codes === []) {
            return false;
        }

        $candidate = strtoupper(trim($inputCode));
        foreach ($codes as $idx => $hash) {
            if (is_string($hash) && Hash::check($candidate, $hash)) {
                unset($codes[$idx]);
                $user->forceFill(['recovery_codes' => json_encode(array_values($codes))])->save();

                return true;
            }
        }

        return false;
    }

    private function base32Decode(string $secret): string
    {
        $secret = strtoupper(rtrim($secret, '='));
        $buffer = 0;
        $bitsLeft = 0;
        $output = '';

        for ($i = 0, $len = strlen($secret); $i < $len; $i++) {
            $val = strpos(self::BASE32_ALPHABET, $secret[$i]);
            if ($val === false) {
                continue;
            }
            $buffer = ($buffer << 5) | $val;
            $bitsLeft += 5;
            if ($bitsLeft >= 8) {
                $bitsLeft -= 8;
                $output .= chr(($buffer >> $bitsLeft) & 0xFF);
            }
        }

        return $output;
    }
}

