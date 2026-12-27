<?php

declare(strict_types=1);

namespace App\Services;

class GroqContentParser extends OpenRouterContentParser
{
    public function resolveModel(): string
    {
        return (string) config('services.groq.model', 'openai/gpt-oss-20b');
    }

    protected function providerName(): string
    {
        return 'groq';
    }

    protected function endpoint(): string
    {
        return 'https://api.groq.com/openai/v1/chat/completions';
    }
}
