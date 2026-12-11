<?php

namespace App\Http\Controllers;

use App\Services\TelegramCommandService;
use App\Services\TelegramNotifier;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Receives updates from Telegram. There is no user session here: Telegram
 * proves itself with the secret header registered by `telegram:webhook set`,
 * and only chats listed in TELEGRAM_CHAT_IDS are answered.
 */
class TelegramWebhookController extends Controller
{
    public function __invoke(Request $request, TelegramNotifier $telegram, TelegramCommandService $commands): Response
    {
        $secret = (string) config('services.telegram.webhook_secret', '');
        abort_if($secret === '' || ! $telegram->enabled(), 404);
        abort_unless(hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token')), 403);

        $chatId = $request->input('message.chat.id');
        $text = $request->input('message.text');

        // Always 200 for anything ignored, otherwise Telegram keeps resending it.
        if (! is_int($chatId) || ! is_string($text) || ! in_array((string) $chatId, $telegram->chatIds(), true)) {
            return response()->noContent(200);
        }

        try {
            $reply = $commands->reply($text);
        } catch (\Throwable $exception) {
            report($exception);
            $reply = 'Data belum bisa diambil. Coba lagi nanti.';
        }

        if ($reply !== null) {
            $telegram->sendTo((string) $chatId, $reply);
        }

        return response()->noContent(200);
    }
}
