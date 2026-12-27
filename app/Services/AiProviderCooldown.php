<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Cache;

final class AiProviderCooldown
{
    public function blocked(string $provider, string $model): bool
    {
        return Cache::has($this->key($provider, $model));
    }

    public function recordFailure(string $provider, string $model, string $error): void
    {
        if (! preg_match('/http[_ :]*429\b|resource_exhausted|rate[ _-]?limit/i', $error)) {
            return;
        }

        $seconds = max(60, min(3600, (int) config('services.ai.rate_limit_cooldown_seconds', 900)));
        if (preg_match('/retry(?:Delay|_after|After)["\x27\s:]+(\d+)/i', $error, $match)) {
            $seconds = max($seconds, min(86400, (int) $match[1]));
        }
        Cache::put($this->key($provider, $model), true, now()->addSeconds($seconds));
    }

    private function key(string $provider, string $model): string
    {
        return 'ai.provider.cooldown.v1.'.hash('sha256', $provider.'|'.$model);
    }
}
