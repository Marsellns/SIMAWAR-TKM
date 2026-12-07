<?php

namespace App\Console\Commands;

use App\Services\OperationalDigestService;
use App\Services\TelegramNotifier;
use App\Support\DailyNotificationGate;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class SendTelegramDigest extends Command
{
    protected $signature = 'notifications:send-telegram';

    protected $description = 'Kirim ringkasan alert operasional pagi/sore ke grup Telegram';

    public function handle(OperationalDigestService $digest, TelegramNotifier $telegram): int
    {
        if (! $telegram->enabled()) {
            $this->info('Telegram belum dikonfigurasi (TELEGRAM_BOT_TOKEN / TELEGRAM_CHAT_IDS); tidak ada yang dikirim.');

            return self::SUCCESS;
        }

        $timezone = (string) config('notifications.timezone', 'Asia/Jakarta');
        $now = CarbonImmutable::now($timezone);
        $slotLabel = ($now->hour < 12 ? 'Ringkasan pagi ' : 'Ringkasan sore ').$now->locale('id')->translatedFormat('j F Y, H:i').' WIB';
        $message = $digest->telegramMessage($slotLabel, $now);
        if ($message === null) {
            $this->info('Tidak ada kondisi yang perlu diperhatikan; ringkasan Telegram tidak dikirim.');

            return self::SUCCESS;
        }

        $claim = DailyNotificationGate::reserve('telegram', 'operational-digest');
        if ($claim === null) {
            $this->info('Ringkasan Telegram untuk slot ini sudah dikirim atau slot belum dimulai.');

            return self::SUCCESS;
        }

        if (! $telegram->sendMessage($message)) {
            DailyNotificationGate::release($claim);
            $this->error('Ringkasan Telegram gagal dikirim; lihat log untuk detail.');

            return self::FAILURE;
        }

        $this->info('Ringkasan Telegram terkirim ke '.count($telegram->chatIds()).' chat.');

        return self::SUCCESS;
    }
}
