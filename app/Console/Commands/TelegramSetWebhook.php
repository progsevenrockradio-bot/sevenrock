<?php

namespace App\Console\Commands;

use App\Services\ProducerTelegramNotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

class TelegramSetWebhook extends Command
{
    protected $signature = 'telegram:webhook
        {--info : Consultar el estado actual (getWebhookInfo) sin modificar Telegram ni borrar pendientes}
        {--remove : Eliminar el webhook en lugar de registrarlo (sin drop_pending_updates)}';
    protected $description = 'Inspecciona o configura de forma segura el Webhook de Telegram';

    public function handle(ProducerTelegramNotificationService $producerTelegram): int
    {
        $token = $producerTelegram->resolveBotToken();
        if ($token === '') {
            $this->error('Token de bot de Telegram no configurado en services.external_programs.telegram_bot_token / TELEGRAM_BOT_TOKEN.');

            return self::FAILURE;
        }

        if ($this->option('info')) {
            try {
                $response = Http::timeout(10)->get("https://api.telegram.org/bot{$token}/getWebhookInfo");
            } catch (\Throwable $e) {
                $this->error('No se pudo consultar getWebhookInfo: ' . $e->getMessage());

                return self::FAILURE;
            }

            $body = $response->json();
            if (! $response->successful() || ! is_array($body) || ($body['ok'] ?? false) !== true) {
                $this->error('Telegram rechazó getWebhookInfo (HTTP ' . $response->status() . ').');

                return self::FAILURE;
            }

            $info = is_array($body['result'] ?? null) ? $body['result'] : [];
            $url = (string) ($info['url'] ?? '');
            $pending = (int) ($info['pending_update_count'] ?? 0);
            $lastError = (string) ($info['last_error_message'] ?? '');

            $this->line('Estado actual de recepción de Telegram:');
            $this->line(' - Modo activo: ' . ($url !== '' ? 'webhook' : 'sin webhook (compatible con getUpdates)'));
            $this->line(' - Webhook URL: ' . ($url !== '' ? $url : '(ninguno)'));
            $this->line(" - Actualizaciones pendientes: {$pending}");
            if ($lastError !== '') {
                $this->warn(" - Último error reportado por Telegram: {$lastError}");
            }

            return self::SUCCESS;
        }

        if ($this->option('remove')) {
            $response = Http::timeout(10)->post("https://api.telegram.org/bot{$token}/deleteWebhook");
            $body = $response->json();

            if ($response->successful() && is_array($body) && ($body['ok'] ?? false) === true) {
                $this->info('Webhook eliminado exitosamente sin borrar actualizaciones pendientes.');

                return self::SUCCESS;
            }

            $this->error('Error al eliminar Webhook: HTTP ' . $response->status());

            return self::FAILURE;
        }

        $appUrl = trim((string) config('app.url', env('APP_URL', '')));
        if ($appUrl === '' || ! str_starts_with($appUrl, 'https://')) {
            $this->error('APP_URL debe estar configurada y comenzar con https://');

            return self::FAILURE;
        }

        $secret = $producerTelegram->resolveWebhookSecret();
        if ($secret === '' || strlen($secret) < 16 || hash_equals($token, $secret)) {
            $this->error('TELEGRAM_WEBHOOK_SECRET debe estar definido (>= 16 caracteres) y ser independiente del token del bot.');

            return self::FAILURE;
        }

        $webhookUrl = rtrim($appUrl, '/') . '/api/telegram/webhook';
        $this->info("Registrando webhook con secreto independiente en: {$webhookUrl}");

        $response = Http::timeout(10)->post("https://api.telegram.org/bot{$token}/setWebhook", [
            'url'          => $webhookUrl,
            'secret_token' => $secret,
        ]);
        $body = $response->json();

        if ($response->successful() && is_array($body) && ($body['ok'] ?? false) === true) {
            $this->info('Webhook registrado exitosamente en Telegram con X-Telegram-Bot-Api-Secret-Token.');

            return self::SUCCESS;
        }

        $this->error('Error al registrar Webhook: HTTP ' . $response->status() . ' ' . (string) ($body['description'] ?? ''));

        return self::FAILURE;
    }
}
