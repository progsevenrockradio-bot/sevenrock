<?php

declare(strict_types=1);

namespace App\Services\PressMaterials;

use App\Models\PressMaterialLink;
use App\Services\EditorialTelegramDigestService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PressMaterialTelegramNotifier
{
    public function __construct(
        protected EditorialTelegramDigestService $editorialTelegramDigest,
    ) {}

    public function isEnabled(): bool
    {
        return (bool) config('services.press_materials.telegram_alerts_enabled', false);
    }

    /**
     * Envía un aviso deduplicado al chat editorial existente con enlaces de atención pendiente,
     * sin incluir URLs privadas ni tokens y sin repetir mensajes por cada reintento.
     *
     * @return array{sent: bool, count: int, reason: string}
     */
    public function sendPendingAttentionSummary(bool $force = false): array
    {
        if (! $force && ! $this->isEnabled()) {
            return ['sent' => false, 'count' => 0, 'reason' => 'disabled'];
        }

        $candidates = PressMaterialLink::query()
            ->with('linkable')
            ->orderBy('id')
            ->limit(100)
            ->get()
            ->filter(static function (PressMaterialLink $link): bool {
                if (! $link->isAttentionRequired()) {
                    return false;
                }

                return $link->telegram_notified_status !== $link->attentionNotificationKey();
            })
            ->values();

        if ($candidates->isEmpty()) {
            return ['sent' => false, 'count' => 0, 'reason' => 'no_pending_items'];
        }

        $token = $this->editorialTelegramDigest->resolveBotToken();
        $chatId = $this->editorialTelegramDigest->resolveChatId();

        if ($token === '' || $chatId === '') {
            return ['sent' => false, 'count' => 0, 'reason' => 'missing_telegram_config'];
        }

        $lines = [
            '📦 <b>Material de Prensa pendiente de atención</b>',
            'Se detectaron enlaces que requieren revisión o descarga manual:',
            '',
        ];

        $batch = $candidates->take(10);
        foreach ($batch as $link) {
            $title = e(Str::limit($link->deliveryTitle(), 95));
            $provider = e((string) data_get($link->metadata, 'provider_label', $link->provider));
            $status = e($link->statusLabel());
            $reasonText = $this->redactInlineUrls((string) ($link->last_result_reason ?: 'Revisar enlace en el panel administrativo.'));
            $reason = e(Str::limit($reasonText, 160));
            $adminUrl = e($link->adminDeliveryUrl());

            $lines[] = "• <b>{$title}</b> [{$provider}]";
            $lines[] = "  Estado: {$status}";
            $lines[] = "  Motivo: {$reason}";
            $lines[] = "  Admin: {$adminUrl}";
        }

        if ($candidates->count() > $batch->count()) {
            $remaining = $candidates->count() - $batch->count();
            $lines[] = '';
            $lines[] = "… y {$remaining} enlace(s) adicional(es) en " . e(route('admin.press-materials.index'));
        }

        try {
            $response = Http::timeout(10)->post("https://api.telegram.org/bot{$token}/sendMessage", [
                'chat_id' => $chatId,
                'text' => implode("\n", $lines),
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => true,
            ]);

            if (! $response->successful()) {
                Log::warning('PressMaterialTelegramNotifier: fallo HTTP enviando aviso editorial.', [
                    'status' => $response->status(),
                    'count' => $batch->count(),
                ]);

                return ['sent' => false, 'count' => 0, 'reason' => 'http_' . $response->status()];
            }
        } catch (\Throwable $e) {
            Log::warning('PressMaterialTelegramNotifier: excepción de transporte enviando aviso editorial.', [
                'exception' => $e::class,
                'count' => $batch->count(),
            ]);

            return ['sent' => false, 'count' => 0, 'reason' => 'exception'];
        }

        $notifiedAt = now();
        foreach ($batch as $link) {
            $link->telegram_notified_status = $link->attentionNotificationKey();
            $link->telegram_notified_at = $notifiedAt;
            $link->save();
        }

        return [
            'sent' => true,
            'count' => $batch->count(),
            'reason' => 'sent',
        ];
    }

    private function redactInlineUrls(string $text): string
    {
        $clean = (string) preg_replace('~https?://[^\s<>"\']+~iu', '[URL privada protegida]', $text);
        $clean = (string) preg_replace('/\b(?:rlkey|st|token|key|secret|passcode|password|pwd|auth|authkey|access_token|signature|sig|download_code)=[^&\s]+/iu', '[PARÁMETRO PROTEGIDO]', $clean);

        return (string) preg_replace('/#[a-z0-9_\-!]{6,}/iu', '#***', $clean);
    }
}
