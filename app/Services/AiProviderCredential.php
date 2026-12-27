<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AiProviderConnection;
use Illuminate\Support\Facades\Schema;

final class AiProviderCredential
{
    public static function keyForGroq(): ?string
    {
        if (Schema::hasTable('ai_provider_connections')) {
            $connection = AiProviderConnection::query()->where('provider', 'groq')->first();
            if ($connection !== null) {
                return $connection->free_plan_confirmed ? $connection->api_key : null;
            }
        }
        return config('services.groq.free_plan_confirmed', false)
            ? config('services.groq.api_key') : null;
    }
}
