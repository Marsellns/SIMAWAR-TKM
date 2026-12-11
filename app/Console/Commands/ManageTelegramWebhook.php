<?php

namespace App\Console\Commands;

use App\Services\TelegramNotifier;
use Illuminate\Console\Command;

class ManageTelegramWebhook extends Command
{
    protected $signature = 'telegram:webhook {action : set, delete, atau info}';

    protected $description = 'Daftarkan, hapus, atau periksa webhook bot Telegram';

    public function handle(TelegramNotifier $telegram): int
    {
        if (! $telegram->enabled()) {
            $this->error('Isi TELEGRAM_BOT_TOKEN dan TELEGRAM_CHAT_IDS lebih dulu.');

            return self::FAILURE;
        }

        return match ($this->argument('action')) {
            'set' => $this->register($telegram),
            'delete' => $this->remove($telegram),
            'info' => $this->status($telegram),
            default => $this->unknownAction(),
        };
    }

    private function register(TelegramNotifier $telegram): int
    {
        $secret = (string) config('services.telegram.webhook_secret', '');
        if (preg_match('/^[A-Za-z0-9_-]{16,256}$/', $secret) !== 1) {
            $this->error('TELEGRAM_WEBHOOK_SECRET harus 16-256 karakter: huruf, angka, "_" atau "-".');

            return self::FAILURE;
        }

        $url = route('telegram.webhook');
        if (! str_starts_with($url, 'https://')) {
            $this->error('Webhook Telegram butuh HTTPS; periksa APP_URL (sekarang '.$url.').');

            return self::FAILURE;
        }

        $registered = $telegram->call('setWebhook', [
            'url' => $url,
            'secret_token' => $secret,
            'allowed_updates' => json_encode(['message']),
        ]);

        return $this->report($registered !== null, 'Webhook terdaftar: '.$url);
    }

    private function remove(TelegramNotifier $telegram): int
    {
        return $this->report($telegram->call('deleteWebhook') !== null, 'Webhook dihapus.');
    }

    private function status(TelegramNotifier $telegram): int
    {
        $response = $telegram->call('getWebhookInfo');
        if ($response === null) {
            return $this->report(false, '');
        }

        $info = (array) ($response['result'] ?? []);
        $this->line('URL: '.(($info['url'] ?? '') ?: '(belum terdaftar)'));
        $this->line('Pesan tertunda: '.($info['pending_update_count'] ?? 0));
        $this->line('Error terakhir: '.($info['last_error_message'] ?? '-'));

        return self::SUCCESS;
    }

    private function report(bool $ok, string $message): int
    {
        if (! $ok) {
            $this->error('Permintaan ke Telegram gagal; lihat log untuk detail.');

            return self::FAILURE;
        }
        $this->info($message);

        return self::SUCCESS;
    }

    private function unknownAction(): int
    {
        $this->error('Aksi tidak dikenal. Gunakan set, delete, atau info.');

        return self::FAILURE;
    }
}
