<?php

namespace Tests\Feature;

use App\Support\OperationalDatasets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class TelegramCommandTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:SECRET-TOKEN';

    private const SECRET = 'webhook-secret-0123456789';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'services.telegram.bot_token' => self::TOKEN,
            'services.telegram.chat_ids' => '-1001234',
            'services.telegram.webhook_secret' => self::SECRET,
        ]);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
    }

    public function test_webhook_rejects_a_wrong_secret_and_is_off_without_one(): void
    {
        $this->update('/help', secret: 'wrong')->assertForbidden();

        config(['services.telegram.webhook_secret' => '']);
        $this->update('/help', secret: '')->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_unlisted_chats_and_ordinary_messages_get_no_reply(): void
    {
        $this->update('/ringkasan', chatId: -999)->assertOk();
        $this->update('selamat pagi')->assertOk();

        Http::assertNothingSent();
    }

    public function test_help_summary_and_anomaly_commands_reply_to_the_asking_chat(): void
    {
        $this->update('/help@simawar_bot')->assertOk();
        $this->assertReply('/site &lt;Site ID&gt;');

        $this->update('/ringkasan')->assertOk();
        $this->assertReply('Tidak ada kondisi yang perlu diperhatikan');

        $this->update('/anomali')->assertOk();
        $this->assertReply('<b>Centralized</b>: 0 temuan');
    }

    public function test_site_command_shows_one_site_and_escapes_its_values(): void
    {
        OperationalDatasets::save('pnl', ['site_code' => 'JKT001', 'site_name' => 'Jakarta <Satu>', 'bulan' => 11, 'tahun' => 2026, 'revenue' => 1000, 'cost' => 200], true, 'Tester');

        $this->update('/site jkt001')->assertOk();
        $this->assertReply('<b>JKT001</b> - Jakarta &lt;Satu&gt;');
        $this->assertReply('Profit: Rp 800');

        $this->update('/site <x>')->assertOk();
        $this->assertReply('Tidak ada data untuk Site ID &lt;X&gt;.');

        $this->update('/site')->assertOk();
        $this->assertReply('contoh: /site ABC001');
    }

    public function test_health_command_reports_late_data_and_findings_or_that_all_is_well(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-15 07:30', 'Asia/Jakarta'));

        $this->update('/kesehatan')->assertOk();
        $this->assertReply('Semua data terbaru dan tidak ada temuan kualitas data.');

        \Illuminate\Support\Facades\DB::table('payment_pln')->insert(['id_pelanggan' => 'ACC-X', 'site_id' => 'SX', 'bulan' => 9, 'tahun' => 2026, 'harga' => 1]);
        \App\Support\ReportDataVersion::changed();

        $this->update('/kesehatan@simawar_bot')->assertOk();
        $this->assertReply('• Data terlambat: Payment PLN (Centralized) (terakhir September 2026)');
        $this->assertReply('• Rekening Payment PLN tidak ada di master Listrik PLN: 1 rekening');
    }

    public function test_webhook_command_registers_the_https_url_with_the_secret(): void
    {
        config(['app.url' => 'https://beta.example.test']);
        \Illuminate\Support\Facades\URL::forceRootUrl('https://beta.example.test');
        \Illuminate\Support\Facades\URL::forceScheme('https');

        $this->artisan('telegram:webhook', ['action' => 'set'])->assertSuccessful();

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/setWebhook')
            && $request['url'] === 'https://beta.example.test/api/telegram/webhook'
            && $request['secret_token'] === self::SECRET);

        config(['services.telegram.webhook_secret' => 'short']);
        $this->artisan('telegram:webhook', ['action' => 'set'])->assertFailed();
        Http::assertSentCount(1);
    }

    private function update(string $text, int $chatId = -1001234, string $secret = self::SECRET): TestResponse
    {
        return $this->postJson(
            '/api/telegram/webhook',
            ['update_id' => 1, 'message' => ['chat' => ['id' => $chatId], 'text' => $text]],
            ['X-Telegram-Bot-Api-Secret-Token' => $secret],
        );
    }

    private function assertReply(string $expected): void
    {
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === '-1001234'
            && str_contains($request['text'], $expected));
    }
}
