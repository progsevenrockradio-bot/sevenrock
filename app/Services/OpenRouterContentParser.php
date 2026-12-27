<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\ContentParserInterface;
use App\Support\AiPrompts;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OpenRouterContentParser implements ContentParserInterface
{
    /**
     * Almacena el último error ocurrido durante la consulta a la API.
     *
     * @var string|null
     */
    public ?string $lastError = null;

    /**
     * Almacena la telemetría de la última llamada.
     *
     * @var array|null
     */
    public ?array $lastTelemetry = null;

    /**
     * Resuelve el modelo a usar consultando primero BD, luego config y luego el por defecto.
     */
    public function resolveModel(): string
    {
        $settings = \App\Models\ThemeSetting::current();
        return trim((string) ($settings->ai_openrouter_model ?? '')) 
            ?: config('services.openrouter.model', 'openrouter/free');
    }

    /**
     * Ejecuta una llamada estructurada con prompt y esquema arbitrario, registrando telemetría.
     */
    public function generateStructured(string $prompt, array $schema, string $apiKey, ?string $model = null): ?array
    {
        $this->lastError = null;
        $this->lastTelemetry = null;
        return $this->callApi($prompt, $apiKey, $schema, $model);
    }

    public function parse(string $subject, string $body, string $apiKey): ?array
    {
        $this->lastError = null;
        $prompt = AiPrompts::getParsePrompt($subject, $body);

        return $this->callApi($prompt, $apiKey, [
            'type' => 'OBJECT',
            'properties' => [
                'type' => ['type' => 'STRING', 'enum' => ['post', 'release', 'event', 'discard']],
                'importance' => ['type' => 'INTEGER'],
                'title' => ['type' => 'STRING'],
                'artist_name' => ['type' => 'STRING'],
                'excerpt' => ['type' => 'STRING'],
                'content' => ['type' => 'STRING'],
                'events' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'title' => ['type' => 'STRING'],
                            'starts_at' => ['type' => 'STRING'],
                            'location' => ['type' => 'STRING'],
                            'venue' => ['type' => 'STRING'],
                            'ticket_url' => ['type' => 'STRING']
                        ]
                    ]
                ],
                'youtube_url' => ['type' => 'STRING'],
                'spotify_url' => ['type' => 'STRING'],
                'facebook_url' => ['type' => 'STRING'],
                'instagram_url' => ['type' => 'STRING'],
                'twitter_url' => ['type' => 'STRING']
            ],
            'required' => ['type', 'importance', 'title', 'excerpt', 'content']
        ]);
    }

    public function parseContactInfo(string $subject, string $body, string $apiKey): ?array
    {
        $this->lastError = null;
        $prompt = AiPrompts::getContactPrompt($subject, $body);

        return $this->callApi($prompt, $apiKey, [
            'type' => 'OBJECT',
            'properties' => [
                'name' => ['type' => 'STRING'],
                'company_or_band' => ['type' => 'STRING'],
                'role' => ['type' => 'STRING']
            ],
            'required' => ['name', 'company_or_band', 'role']
        ]);
    }

    public function parseEfemeridesBatch(string $subject, string $body, string $apiKey): ?array
    {
        $this->lastError = null;
        $prompt = AiPrompts::getEfemeridesPrompt($subject, $body);

        return $this->callApi($prompt, $apiKey, [
            'type' => 'ARRAY',
            'items' => [
                'type' => 'OBJECT',
                'properties' => [
                    'title' => ['type' => 'STRING'],
                    'importance' => ['type' => 'INTEGER'],
                    'excerpt' => ['type' => 'STRING'],
                    'content' => ['type' => 'STRING']
                ],
                'required' => ['title', 'importance', 'excerpt', 'content']
            ]
        ]);
    }

    protected function callApi(string $prompt, string $apiKey, ?array $jsonSchema = null, ?string $customModel = null): ?array
    {
        $startTime = microtime(true);
        $model = $customModel ?: $this->resolveModel();
        $provider = $this->providerName();
        $this->lastError = null;
        $this->lastTelemetry = null;
        $freeOnly = (bool) config('services.ai.free_only', true);
        if ($freeOnly && $provider === 'openrouter' && $model !== 'openrouter/free' && !str_ends_with($model, ':free')) {
            $this->lastError = 'paid_model_blocked';
            return null;
        }
        if ($freeOnly && $provider === 'groq' && !AiProviderCredential::keyForGroq()) {
            $this->lastError = 'free_plan_not_confirmed';
            return null;
        }
        $arrayRoot = strtoupper((string) ($jsonSchema['type'] ?? '')) === 'ARRAY';
        if ($jsonSchema !== null) {
            $prompt .= "\nReturn valid JSON following this schema: " . json_encode($jsonSchema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $prompt .= $arrayRoot ? "\nWrap the result array in a JSON object with the single key items." : "\nReturn only a JSON object.";
        $payload = [
            'model' => $model,
            'messages' => [['role' => 'user', 'content' => $prompt]],
            'response_format' => ['type' => 'json_object'],
            'temperature' => 0.4,
        ];
        if ($provider === 'openrouter') {
            $payload['max_tokens'] = 4096;
            if ($freeOnly) {
                $payload['provider'] = ['max_price' => ['prompt' => 0, 'completion' => 0, 'request' => 0]];
            }
        } else {
            $payload['max_completion_tokens'] = 4096;
            if (str_starts_with($model, 'openai/gpt-oss-')) {
                $payload['reasoning_effort'] = 'low';
            }
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => "Bearer {$apiKey}",
                'Content-Type' => 'application/json',
                'HTTP-Referer' => 'https://sevenrockradio.com',
                'X-Title' => 'Seven Rock Radio'
            ])->connectTimeout(8)->timeout(min(60, max(10, (int) config('services.ai.timeout', 60))))
                ->post($this->endpoint(), $payload);

            if ($response->failed()) {
                $status = $response->status();
                // Provider responses can echo private source text or credentials.
                $this->lastError = "http_{$status}";
                Log::warning('AI provider request failed', ['provider' => $provider, 'status' => $status]);
                return null;
            }

            $result = $response->json();
            $text = $result['choices'][0]['message']['content'] ?? null;

            if (! $text) {
                $this->lastError = 'response_text_missing';
                return null;
            }

            $parsedData = json_decode($text, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($parsedData)) {
                $this->lastError = 'invalid_json_response';
                return null;
            }
            if (($result['choices'][0]['finish_reason'] ?? '') === 'length') {
                $this->lastError = 'truncated_response';
                return null;
            }
            if ($arrayRoot) {
                $parsedData = $parsedData['items'] ?? null;
                if (!is_array($parsedData) || !array_is_list($parsedData)) {
                    $this->lastError = 'invalid_array_response';
                    return null;
                }
            }

            $durationMs = (int) round((microtime(true) - $startTime) * 1000);
            $usage = $result['usage'] ?? [];
            $promptTokens = $usage['prompt_tokens'] ?? (int) ceil(strlen($prompt) / 4);
            $completionTokens = $usage['completion_tokens'] ?? (int) ceil(strlen($text) / 4);
            $totalTokens = $usage['total_tokens'] ?? ($promptTokens + $completionTokens);
            $usageSource = !empty($usage) ? 'api_reported' : 'estimated';

            $this->lastTelemetry = [
                'provider'          => $provider,
                'model'             => $model,
                'prompt_tokens'     => $promptTokens,
                'completion_tokens' => $completionTokens,
                'total_tokens'      => $totalTokens,
                'usage_source'      => $usageSource,
                'duration_ms'       => $durationMs,
                'status'            => 'success',
            ];

            return $parsedData;

        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            $this->lastError = 'connection_timeout_or_unavailable';
            return null;
        } catch (\Throwable $e) {
            $this->lastError = 'provider_response_error';
            return null;
        }
    }

    protected function providerName(): string
    {
        return 'openrouter';
    }

    protected function endpoint(): string
    {
        return rtrim(config('services.openrouter.base_url', 'https://openrouter.ai/api/v1'), '/') . '/chat/completions';
    }
}

