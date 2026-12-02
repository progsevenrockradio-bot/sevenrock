<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ThemeSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Envía resúmenes editoriales deduplicados mediante @SevenRock_Bot
 * cuando un lote queda retenido sin renovar portada por bloqueos técnicos o editoriales.
 * Respeta un ajuste administrable independiente y nunca altera los avisos de programas recibidos.
 */
class EditorialTelegramDigestService
{
    public const SETTING_KEY = 'editorial_telegram_alerts_enabled';

    public function isEnabled(): bool
    {
        try {
            $configOverride = config('services.external_programs.' . self::SETTING_KEY);
            if ($configOverride !== null) {
                return (bool) $configOverride;
            }

            $theme = ThemeSetting::current();
            if (\Illuminate\Support\Facades\Schema::hasColumn($theme->getTable(), 'settings')) {
                $settings = is_array($theme->settings) ? $theme->settings : [];
                if (array_key_exists(self::SETTING_KEY, $settings)) {
                    return (bool) $settings[self::SETTING_KEY];
                }
            }

            $adminTexts = is_array($theme->admin_texts) ? $theme->admin_texts : [];
            if (array_key_exists(self::SETTING_KEY, $adminTexts)) {
                return (bool) $adminTexts[self::SETTING_KEY];
            }

            return false;
        } catch (\Throwable) {
            return false;
        }
    }

    public function setEnabled(bool $enabled): void
    {
        $theme = ThemeSetting::current();
        if (\Illuminate\Support\Facades\Schema::hasColumn($theme->getTable(), 'settings')) {
            $settings = is_array($theme->settings) ? $theme->settings : [];
            $settings[self::SETTING_KEY] = $enabled;
            $theme->settings = $settings;
        } else {
            $adminTexts = is_array($theme->admin_texts) ? $theme->admin_texts : [];
            $adminTexts[self::SETTING_KEY] = $enabled;
            $theme->admin_texts = $adminTexts;
        }
        $theme->save();
    }

    public function resolveBotToken(): string
    {
        return trim((string) config('services.external_programs.telegram_bot_token', ''));
    }

    public function resolveChatId(): string
    {
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('external_program_settings')) {
                $fromSetting = trim((string) \App\Models\ExternalProgramSetting::getValue('telegram_chat_id', ''));
                if ($fromSetting !== '') {
                    return $fromSetting;
                }
            }
        } catch (\Throwable) {
        }

        return trim((string) config('services.external_programs.telegram_chat_id', ''));
    }

    /**
     * Envía un único resumen deduplicado por lote/estado sin repetir el mismo incidente
     * ni enviar un mensaje por cada imagen.
     *
     * @param array{
     *   batch_id: string,
     *   published_count: int,
     *   technical_retry_count: int,
     *   technical_permanent_count: int,
     *   editorial_pending_count: int,
     *   next_retry_at?: ?string
     * } $summary
     * @return array{sent: bool, reason: string}
     */
    public function notifyBatchBlockedSummary(array $summary): array
    {
        if (! $this->isEnabled()) {
            return ['sent' => false, 'reason' => 'disabled'];
        }

        $published = (int) ($summary['published_count'] ?? 0);
        $techRetry = (int) ($summary['technical_retry_count'] ?? 0);
        $techPerm = (int) ($summary['technical_permanent_count'] ?? 0);
        $editorial = (int) ($summary['editorial_pending_count'] ?? 0);
        $batchId = trim((string) ($summary['batch_id'] ?? 'lote'));

        // Solo avisar cuando el lote no renueve portada por bloqueos (0 publicadas y algún bloqueo)
        if ($published > 0 || ($techRetry + $techPerm + $editorial) === 0) {
            return ['sent' => false, 'reason' => 'not_blocked'];
        }

        $fingerprint = hash('sha256', implode('|', [$batchId, $published, $techRetry, $techPerm, $editorial]));
        if (! Cache::add("editorial_tg_digest:{$fingerprint}", true, now()->addHours(6))) {
            return ['sent' => false, 'reason' => 'deduplicated'];
        }

        $token = $this->resolveBotToken();
        $chatId = $this->resolveChatId();

        if ($token === '' || $chatId === '') {
            return ['sent' => false, 'reason' => 'missing_telegram_config'];
        }

        $lines = [
            "📰 <b>Resumen Bandeja Editorial</b> ({$batchId})",
            "El lote no ha renovado portada por bloqueos activos:",
            "• Publicadas: <b>{$published}</b>",
            "• Fallos técnicos recuperables (reintento prog.): <b>{$techRetry}</b>",
            "• Fallos técnicos permanentes: <b>{$techPerm}</b>",
            "• Decisiones editoriales pendientes: <b>{$editorial}</b>",
        ];

        if (! empty($summary['next_retry_at'])) {
            $lines[] = "⏱ Próximo reintento técnico: {$summary['next_retry_at']}";
        }

        $lines[] = "🔗 Bandeja: https://sevenrockradio.com/admin/editorial?tab=review";

        try {
            $response = Http::timeout(10)->post("https://api.telegram.org/bot{$token}/sendMessage", [
                'chat_id'                  => $chatId,
                'text'                     => implode("\n", $lines),
                'parse_mode'               => 'HTML',
                'disable_web_page_preview' => true,
            ]);

            if (! $response->successful()) {
                Log::warning('EditorialTelegramDigestService: fallo al enviar resumen.', ['status' => $response->status()]);

                return ['sent' => false, 'reason' => 'http_' . $response->status()];
            }

            return ['sent' => true, 'reason' => 'sent'];
        } catch (\Throwable $e) {
            Log::warning('EditorialTelegramDigestService: excepción enviando resumen.', ['error' => $e->getMessage()]);

            return ['sent' => false, 'reason' => 'exception'];
        }
    }

    /**
     * Envía un aviso deduplicado por Telegram con el resultado del procesamiento de
     * noticias promocionales: cantidades publicadas y pendientes, títulos, enlaces
     * públicos de las publicadas y motivos concretos + acción necesaria de las retenidas.
     *
     * @param array{
     *   run_key?: string,
     *   published: array<int, array{id?: int, title: string, url: string, source?: ?string}>,
     *   pending: array<int, array{id?: int, title: string, reason: string, action?: ?string, source?: ?string}>
     * } $summary
     * @return array{sent: bool, reason: string}
     */
    public function notifyPromotionalSummary(array $summary): array
    {
        if (! $this->isEnabled()) {
            return ['sent' => false, 'reason' => 'disabled'];
        }

        $published = array_values($summary['published'] ?? []);
        $pending = array_values($summary['pending'] ?? []);

        if ($published === [] && $pending === []) {
            return ['sent' => false, 'reason' => 'empty'];
        }

        $fingerprintParts = [
            'promo_summary',
            (string) ($summary['run_key'] ?? ''),
            implode(',', array_map(static fn ($item): string => (string) ($item['id'] ?? $item['title'] ?? ''), $published)),
            implode(',', array_map(static fn ($item): string => (string) ($item['id'] ?? $item['title'] ?? '') . ':' . (string) ($item['reason'] ?? ''), $pending)),
        ];
        $fingerprint = hash('sha256', implode('|', $fingerprintParts));

        if (! Cache::add("editorial_tg_promo:{$fingerprint}", true, now()->addHours(12))) {
            return ['sent' => false, 'reason' => 'deduplicated'];
        }

        $token = $this->resolveBotToken();
        $chatId = $this->resolveChatId();

        if ($token === '' || $chatId === '') {
            return ['sent' => false, 'reason' => 'missing_telegram_config'];
        }

        $pubCount = count($published);
        $pendCount = count($pending);

        $lines = [
            '📬 <b>Noticias Promocionales · Resumen</b>',
            "• Publicadas automáticamente: <b>{$pubCount}</b>",
            "• Pendientes de revisión: <b>{$pendCount}</b>",
        ];

        if ($published !== []) {
            $lines[] = '';
            $lines[] = '<b>Publicadas:</b>';
            foreach (array_slice($published, 0, 8) as $item) {
                $title = e(trim((string) ($item['title'] ?? 'Sin título')));
                $url = trim((string) ($item['url'] ?? ''));
                $lines[] = $url !== '' ? "• {$title}\n  {$url}" : "• {$title}";
            }
        }

        if ($pending !== []) {
            $lines[] = '';
            $lines[] = '<b>Retenidas (requieren atención):</b>';
            foreach (array_slice($pending, 0, 8) as $item) {
                $title = e(trim((string) ($item['title'] ?? 'Sin título')));
                $reason = e(trim((string) ($item['reason'] ?? 'Revisión editorial requerida')));
                $action = trim((string) ($item['action'] ?? ''));
                $entry = "• {$title}\n  Motivo: {$reason}";
                if ($action !== '') {
                    $entry .= "\n  Acción: " . e($action);
                }
                $lines[] = $entry;
            }
            $lines[] = '';
            $lines[] = '🔗 Bandeja: https://sevenrockradio.com/admin/editorial?tab=review';
        }

        try {
            $response = Http::timeout(10)->post("https://api.telegram.org/bot{$token}/sendMessage", [
                'chat_id'                  => $chatId,
                'text'                     => implode("\n", $lines),
                'parse_mode'               => 'HTML',
                'disable_web_page_preview' => true,
            ]);

            if (! $response->successful()) {
                Log::warning('EditorialTelegramDigestService: fallo al enviar resumen promocional.', ['status' => $response->status()]);

                return ['sent' => false, 'reason' => 'http_' . $response->status()];
            }

            return ['sent' => true, 'reason' => 'sent'];
        } catch (\Throwable $e) {
            Log::warning('EditorialTelegramDigestService: excepción enviando resumen promocional.', ['error' => $e->getMessage()]);

            return ['sent' => false, 'reason' => 'exception'];
        }
    }
}

