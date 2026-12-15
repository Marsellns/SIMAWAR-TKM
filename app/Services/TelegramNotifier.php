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
        if (! $this->enabled()) {
            return false;
        }
        $allSent = true;
        foreach ($this->chatIds() as $chatId) {
            $allSent = $this->sendTo($chatId, $html) && $allSent;
        }

        return $allSent;
    }

    /** Send an HTML-formatted message to one chat. */
    public function sendTo(string $chatId, string $html): bool
    {
        return $this->call('sendMessage', [
            'chat_id' => $chatId,
            'text' => mb_substr($html, 0, self::MAX_MESSAGE_LENGTH),
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => 'true',
        ]) !== null;
    }

    /**
     * One Bot API request. Returns the decoded response, or null (and logs why)
     * when Telegram refused it or could not be reached.
     *
     * @param  array<string, string>  $parameters
     * @return array<string, mixed>|null
     */
    public function call(string $method, array $parameters = []): ?array
    {
        if ($this->token() === '') {
            return null;
        }

        return $this->attempt($method, $parameters['chat_id'] ?? null, fn () => Http::timeout(15)->asForm()->post($this->url($method), $parameters));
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
            $allSent = $this->attempt($method, $chatId, fn () => $send($chatId)) !== null && $allSent;
        }

        return $allSent;
    }

    /** @return array<string, mixed>|null */
    private function attempt(string $method, ?string $chatId, callable $send): ?array
    {
        try {
            $response = $send();
            if ($response->successful() && $response->json('ok') === true) {
                return (array) $response->json();
            }
            Log::error('Telegram '.$method.' gagal.', [
                'chat_id' => $chatId,
                'status' => $response->status(),
                'description' => $this->redact((string) $response->json('description')),
            ]);
        } catch (\Throwable $exception) {
            Log::error('Telegram '.$method.' gagal.', [
                'chat_id' => $chatId,
                'error' => $this->redact(class_basename($exception).': '.$exception->getMessage()),
            ]);
        }

        return null;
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
