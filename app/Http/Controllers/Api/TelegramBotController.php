<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ProducerTelegramNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramBotController extends Controller
{
    public function handle(Request $request, ProducerTelegramNotificationService $producerTelegram)
    {
        $expectedSecret = $producerTelegram->resolveWebhookSecret();
        if ($expectedSecret === '') {
            Log::error('TelegramBotController: TELEGRAM_WEBHOOK_SECRET no configurado; rechazando webhook.');

            return response()->json(['error' => 'webhook_secret_not_configured'], 503);
        }

        $providedSecret = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');
        if ($providedSecret === '' || ! hash_equals($expectedSecret, $providedSecret)) {
            Log::warning('TelegramBotController: solicitud de webhook rechazada por secreto inválido o ausente.');

            return response()->json(['error' => 'unauthorized'], 401);
        }

        $data = $request->all();

        Log::info('Telegram Webhook recibido:', ['update_id' => $data['update_id'] ?? null]);

        if (isset($data['message']) && is_array($data['message'])) {
            $message = $data['message'];
            $chat = is_array($message['chat'] ?? null) ? $message['chat'] : [];
            $from = is_array($message['from'] ?? null) ? $message['from'] : [];

            $chatId = isset($chat['id']) ? (string) $chat['id'] : '';
            $chatType = (string) ($chat['type'] ?? '');
            $fromId = isset($from['id']) ? (string) $from['id'] : '';
            $isBot = (bool) ($from['is_bot'] ?? false);
            $text = trim((string) ($message['text'] ?? ''));
            $username = isset($from['username']) ? (string) $from['username'] : null;

            if ($chatId !== '' && $text !== '') {
                if (preg_match('/^\/start(?:@\S+)?\s+link_([A-Za-z0-9_-]{12,128})$/i', $text, $m)) {
                    if ($chatType !== 'private' || $fromId === '' || $fromId !== $chatId || $isBot) {
                        $this->sendMessage(
                            $chatId,
                            'Por seguridad, la vinculación solo se admite en una conversación privada directa con @' . $producerTelegram->resolveBotUsername() . '.',
                            $producerTelegram
                        );

                        return response()->json(['status' => 'ignored_non_private']);
                    }

                    $result = $producerTelegram->completeLinkFromWebhook(
                        plainToken: $m[1],
                        chatId: $chatId,
                        username: $username,
                        fromId: $fromId,
                        chatType: $chatType
                    );
                    $this->sendMessage($chatId, $result['message'], $producerTelegram);
                } elseif (preg_match('/^\/start(?:@\S+)?$/i', $text)) {
                    $this->sendMessage(
                        $chatId,
                        'Hola. Para recibir avisos privados de tus episodios, inicia la vinculación desde tu sesión en el Portal de Productores de Seven Rock Radio.',
                        $producerTelegram
                    );
                } elseif (str_starts_with($text, '/status')) {
                    $this->sendMessage($chatId, 'Seven Rock Radio Bot activo.', $producerTelegram);
                }
            }
        }

        return response()->json(['status' => 'ok']);
    }

    private function sendMessage(int|string $chatId, string $message, ProducerTelegramNotificationService $producerTelegram): void
    {
        $token = $producerTelegram->resolveBotToken();
        if ($token === '') {
            Log::error('TelegramBotController: token de bot no configurado.');

            return;
        }

        try {
            Http::timeout(8)->post("https://api.telegram.org/bot{$token}/sendMessage", [
                'chat_id'                  => $chatId,
                'text'                     => $message,
                'disable_web_page_preview' => true,
            ]);
        } catch (\Throwable $e) {
            Log::warning('TelegramBotController: error respondiendo en Telegram.', ['error' => $e->getMessage()]);
        }
    }
}
