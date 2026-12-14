<?php

namespace Tests\Feature;

use App\Models\DocumentCirculation;
use App\Services\OperationalDigestService;
use App\Services\PrometheusMetricsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

class MetricsEndpointTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'metrics-token-0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['services.metrics.token' => self::TOKEN]);
    }

    public function test_endpoint_does_not_exist_without_a_configured_token(): void
    {
        config(['services.metrics.token' => '']);

        $this->scrape(self::TOKEN)->assertNotFound();
    }

    public function test_endpoint_rejects_a_missing_or_wrong_token(): void
    {
        $this->getJson('/api/metrics')->assertForbidden();
        $this->scrape('wrong-token')->assertForbidden();
    }

    public function test_endpoint_serves_prometheus_text_with_health_and_queue_metrics(): void
    {
        $response = $this->scrape(self::TOKEN)->assertOk();

        $this->assertStringStartsWith('text/plain; version=0.0.4', (string) $response->headers->get('Content-Type'));
        $body = $response->getContent();
        $this->assertStringContainsString("# TYPE simawar_database_up gauge\nsimawar_database_up 1\n", $body);
        $this->assertStringContainsString("simawar_queue_jobs_pending 0\n", $body);
        $this->assertStringContainsString("simawar_queue_failed_jobs 0\n", $body);
        $this->assertStringContainsString("simawar_attention_items_error 0\n", $body);
        $this->assertStringNotContainsString('simawar_scheduler_last_run_timestamp_seconds', $body);
        $this->assertStringNotContainsString('site_loss_period', $body);
    }

    public function test_scheduler_heartbeat_and_operational_counts_are_exposed(): void
    {
        Cache::forever(PrometheusMetricsService::HEARTBEAT_KEY, 1765700000);
        DocumentCirculation::create([
            'document_title' => 'Menunggu NOP', 'file_name' => 'a.pdf', 'file_path' => 'document-circulation/a.pdf',
            'status' => 'Pending', 'current_step' => 2,
        ]);

        $body = $this->scrape(self::TOKEN)->assertOk()->getContent();

        $this->assertStringContainsString("simawar_scheduler_last_run_timestamp_seconds 1765700000\n", $body);
        $this->assertStringContainsString("simawar_attention_items{category=\"presales_waiting\"} 1\n", $body);
        $this->assertStringContainsString("simawar_attention_items{category=\"failed_uploads\"} 0\n", $body);
    }

    public function test_a_failing_operational_count_still_serves_the_health_metrics(): void
    {
        $this->mock(OperationalDigestService::class)
            ->shouldReceive('counts')
            ->andThrow(new RuntimeException('boom'));

        $body = $this->scrape(self::TOKEN)->assertOk()->getContent();

        $this->assertStringContainsString("simawar_database_up 1\n", $body);
        $this->assertStringContainsString("simawar_attention_items_error 1\n", $body);
        $this->assertStringNotContainsString('simawar_attention_items{', $body);
    }

    private function scrape(string $token): TestResponse
    {
        return $this->get('/api/metrics', ['Authorization' => 'Bearer '.$token]);
    }
}
