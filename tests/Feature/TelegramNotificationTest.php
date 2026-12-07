<?php

namespace Tests\Feature;

use App\Models\DocumentCirculation;
use App\Services\TelegramNotifier;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TelegramNotificationTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = '123456:SECRET-TOKEN';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'notifications.timezone' => 'Asia/Jakarta',
            'notifications.daily_at' => '08:00',
            'notifications.evening_at' => '17:00',
            'services.telegram.bot_token' => self::TOKEN,
            'services.telegram.chat_ids' => '-1001234, -1005678; not-a-chat',
        ]);
        CarbonImmutable::setTestNow('2026-12-07 08:00:00 Asia/Jakarta');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_only_valid_chat_ids_are_used_and_missing_config_disables_telegram(): void
    {
        $this->assertSame(['-1001234', '-1005678'], app(TelegramNotifier::class)->chatIds());

        config(['services.telegram.bot_token' => '']);
        Http::fake();
        $this->artisan('notifications:send-telegram')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_digest_is_sent_once_per_slot_to_every_chat(): void
    {
        $this->waitingPresalesDocument();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);

        $this->artisan('notifications:send-telegram')->assertSuccessful();

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.telegram.org/bot'.self::TOKEN.'/sendMessage'
            && $request['chat_id'] === '-1001234'
            && $request['parse_mode'] === 'HTML'
            && str_contains($request['text'], 'Ringkasan pagi 7 Desember 2026')
            && str_contains($request['text'], 'Presales menunggu approval: 1')
            && str_contains($request['text'], 'Anomali Pola: Centralized 0, Inbuilding 0'));

        // Running again in the same slot does not repeat the digest.
        $this->artisan('notifications:send-telegram')->assertSuccessful();
        Http::assertSentCount(2);

        // The evening slot sends a new one.
        CarbonImmutable::setTestNow('2026-12-07 17:00:00 Asia/Jakarta');
        $this->artisan('notifications:send-telegram')->assertSuccessful();
        Http::assertSentCount(4);
    }

    public function test_nothing_is_sent_when_nothing_needs_attention(): void
    {
        Http::fake();

        $this->artisan('notifications:send-telegram')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_failures_are_logged_without_the_bot_token_and_the_slot_can_retry(): void
    {
        $this->waitingPresalesDocument();
        Log::spy();
        // Http::fake() stubs accumulate, so one stub covers both runs: the first
        // run (one call per chat) fails with a connection error, later calls succeed.
        $calls = 0;
        Http::fake(function () use (&$calls) {
            if (++$calls <= 2) {
                throw new ConnectionException('cURL error 28 for https://api.telegram.org/bot'.self::TOKEN.'/sendMessage');
            }

            return Http::response(['ok' => true, 'result' => []]);
        });

        $this->artisan('notifications:send-telegram')->assertFailed();

        Log::shouldHaveReceived('error')->withArgs(function (string $message, array $context): bool {
            return str_starts_with($message, 'Telegram sendMessage gagal')
                && ! str_contains(json_encode($context), self::TOKEN)
                && str_contains($context['error'], '[redacted]');
        });

        // The failed slot was released, so the next run delivers it.
        $this->artisan('notifications:send-telegram')
            ->expectsOutput('Ringkasan Telegram terkirim ke 2 chat.')
            ->assertSuccessful();
    }

    public function test_executive_report_pdf_is_also_sent_to_telegram(): void
    {
        Storage::fake('private');
        config(['mail.executive_report_to' => '', 'services.telegram.chat_ids' => '-1001234']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);

        $this->artisan('reports:send-executive', ['period' => 'weekly'])->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendDocument') && $request->isMultipart());
    }

    public function test_digest_runs_with_the_morning_and_evening_alerts(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains($event->command ?? '', 'notifications:send-telegram'));
        $this->assertCount(2, $events);

        foreach (['08:00:00' => 1, '12:00:00' => 0, '17:00:00' => 1] as $time => $due) {
            CarbonImmutable::setTestNow('2026-12-07 '.$time.' Asia/Jakarta');
            $this->assertCount($due, $events->filter(fn ($event) => $event->isDue(app())), $time);
        }
    }

    private function waitingPresalesDocument(): void
    {
        DocumentCirculation::create([
            'document_title' => 'Menunggu NOP', 'file_name' => 'a.pdf', 'file_path' => 'document-circulation/a.pdf',
            'status' => 'Pending', 'current_step' => 2,
        ]);
    }
}
