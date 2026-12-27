<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class TurnstileService
{
    public function isEnabled(): bool
    {
        return (bool) config('turnstile.enabled', false);
    }

    public function siteKey(): string
    {
        return trim((string) config('turnstile.site_key', ''));
    }

    public function ensureValid(Request $request, string $expectedAction): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        $token = $request->input('cf-turnstile-response');
        if (! is_string($token) || trim($token) === '') {
            throw ValidationException::withMessages([
                'cf-turnstile-response' => 'Por favor, completa la verificación de seguridad antes de continuar.',
            ]);
        }

        $secretKey = trim((string) config('turnstile.secret_key', ''));
        if ($secretKey === '') {
            Log::error('Turnstile enabled without TURNSTILE_SECRET_KEY configured.', [
                'action' => $expectedAction,
                'host' => $request->getHost(),
            ]);

            throw ValidationException::withMessages([
                'cf-turnstile-response' => 'La verificación de seguridad no está disponible en este momento. Inténtalo de nuevo más tarde.',
            ]);
        }

        $verifyUrl = (string) config('turnstile.verify_url', 'https://challenges.cloudflare.com/turnstile/v0/siteverify');
        $timeout = max(1, (int) config('turnstile.timeout', 5));
        $connectTimeout = max(1, (int) config('turnstile.connect_timeout', 3));

        try {
            $response = Http::asForm()
                ->timeout($timeout)
                ->connectTimeout($connectTimeout)
                ->post($verifyUrl, [
                    'secret' => $secretKey,
                    'response' => trim($token),
                    'remoteip' => $request->ip(),
                ]);
        } catch (Throwable $e) {
            Log::warning('Turnstile siteverify request failed.', [
                'action' => $expectedAction,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            throw ValidationException::withMessages([
                'cf-turnstile-response' => 'No pudimos validar la verificación de seguridad en este momento. Por favor, inténtalo de nuevo.',
            ]);
        }

        if (! $response->successful()) {
            Log::warning('Turnstile siteverify returned non-success HTTP status.', [
                'action' => $expectedAction,
                'status' => $response->status(),
            ]);

            throw ValidationException::withMessages([
                'cf-turnstile-response' => 'No pudimos validar la verificación de seguridad. Por favor, inténtalo de nuevo.',
            ]);
        }

        $payload = $response->json();
        if (! is_array($payload)) {
            Log::warning('Turnstile siteverify returned unexpected JSON payload.', [
                'action' => $expectedAction,
            ]);

            throw ValidationException::withMessages([
                'cf-turnstile-response' => 'La respuesta de verificación de seguridad no es válida. Por favor, inténtalo de nuevo.',
            ]);
        }

        if (! ($payload['success'] ?? false)) {
            $errorCodes = is_array($payload['error-codes'] ?? null) ? $payload['error-codes'] : [];

            Log::info('Turnstile verification rejected token.', [
                'action' => $expectedAction,
                'error_codes' => $errorCodes,
            ]);

            throw ValidationException::withMessages([
                'cf-turnstile-response' => $this->mapErrorMessage($errorCodes),
            ]);
        }

        $hostname = strtolower(trim((string) ($payload['hostname'] ?? '')));
        $allowedHostnames = $this->allowedHostnames($request);
        if ($hostname === '' || ! in_array($hostname, $allowedHostnames, true)) {
            Log::warning('Turnstile hostname mismatch.', [
                'action' => $expectedAction,
                'received_hostname' => $hostname,
                'allowed_hostnames' => $allowedHostnames,
            ]);

            throw ValidationException::withMessages([
                'cf-turnstile-response' => 'La verificación de seguridad no corresponde a este dominio. Recarga la página e inténtalo de nuevo.',
            ]);
        }

        $isCloudflareTestingKey = ! app()->isProduction()
            && (($payload['metadata']['result_with_testing_key'] ?? false) === true);

        $actualAction = trim((string) ($payload['action'] ?? ''));
        if (! ($isCloudflareTestingKey && $actualAction === '') && $actualAction !== $expectedAction) {
            Log::warning('Turnstile action mismatch.', [
                'expected_action' => $expectedAction,
                'actual_action' => $actualAction,
            ]);

            throw ValidationException::withMessages([
                'cf-turnstile-response' => 'La verificación de seguridad no coincide con esta acción. Recarga la página e inténtalo de nuevo.',
            ]);
        }
    }

    /**
     * @return list<string>
     */
    protected function allowedHostnames(Request $request): array
    {
        $configured = config('turnstile.allowed_hostnames', []);
        if (is_array($configured) && $configured !== []) {
            return array_values(array_unique(array_filter(array_map(
                static fn (mixed $host): string => strtolower(trim((string) $host)),
                $configured
            ))));
        }

        $requestHost = strtolower(trim((string) $request->getHost()));

        return $requestHost !== '' ? [$requestHost] : [];
    }

    /**
     * @param  array<int, mixed>  $errorCodes
     */
    protected function mapErrorMessage(array $errorCodes): string
    {
        if (in_array('timeout-or-duplicate', $errorCodes, true)) {
            return 'La verificación de seguridad ha caducado o ya fue utilizada. Por favor, complétala nuevamente.';
        }

        if (
            in_array('invalid-input-response', $errorCodes, true)
            || in_array('missing-input-response', $errorCodes, true)
        ) {
            return 'La verificación de seguridad no es válida. Por favor, inténtala de nuevo.';
        }

        return 'No se pudo completar la verificación de seguridad. Por favor, inténtalo de nuevo.';
    }
}

