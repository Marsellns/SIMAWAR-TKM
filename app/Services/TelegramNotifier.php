<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Minimal Telegram Bot API client for SIMAWAR alerts. It is disabled until
 * TELEGRAM_BOT_TOKEN and TELEGRAM_CHAT_IDS are set. The bot token is part of
 * every API URL, so it is removed from anything written to the log.
 */
class TelegramNotifier
{
    private const API = 'https://api.telegram.org/bot';

    /** Telegram's limit for one message. */
    public const MAX_MESSAGE_LENGTH = 4096;

    public function enabled(): bool
    {
        return $this->token() !== '' && $this->chatIds() !== [];
    }

    /** Send an HTML-formatted message to every configured chat; true when all succeeded. */
    public function sendMessage(string $html): bool
    {
        return $this->toEveryChat('sendMessage', fn (string $chatId) => Http::timeout(15)->asForm()->post(
            $this->url('sendMessage'),
            [
                'chat_id' => $chatId,
                'text' => mb_substr($html, 0, self::MAX_MESSAGE_LENGTH),
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => 'true',
            ]
        ));
    }

    public function sendDocument(string $content, string $filename, string $caption = ''): bool
    {
        return $this->toEveryChat('sendDocument', fn (string $chatId) => Http::timeout(60)
            ->attach('document', $content, $filename)
            ->post($this->url('sendDocument'), [
                'chat_id' => $chatId,
                'caption' => mb_substr($caption, 0, 1024),
                'parse_mode' => 'HTML',
            ]));
    }

    /** @return list<string> */
    public function chatIds(): array
    {
        return array_values(array_filter(
            array_map('trim', preg_split('/[,;\s]+/', (string) config('services.telegram.chat_ids', '')) ?: []),
            fn (string $id): bool => preg_match('/^-?\d+$|^@[A-Za-z0-9_]{5,}$/', $id) === 1,
        ));
    }

    private function toEveryChat(string $method, callable $send): bool
    {
        if (! $this->enabled()) {
            return false;
        }
        $allSent = true;
        foreach ($this->chatIds() as $chatId) {
            try {
                $response = $send($chatId);
                if (! $response->successful() || $response->json('ok') !== true) {
                    $allSent = false;
                    Log::error('Telegram '.$method.' gagal.', [
                        'chat_id' => $chatId,
                        'status' => $response->status(),
                        'description' => $this->redact((string) $response->json('description')),
                    ]);
                }
            } catch (\Throwable $exception) {
                $allSent = false;
                Log::error('Telegram '.$method.' gagal.', [
                    'chat_id' => $chatId,
                    'error' => $this->redact(class_basename($exception).': '.$exception->getMessage()),
                ]);
            }
        }

        return $allSent;
    }

    private function url(string $method): string
    {
        return self::API.$this->token().'/'.$method;
    }

    private function token(): string
    {
        return trim((string) config('services.telegram.bot_token', ''));
    }

    private function redact(string $text): string
    {
        $token = $this->token();

        return $token === '' ? $text : str_replace($token, '[redacted]', $text);
    }
}
