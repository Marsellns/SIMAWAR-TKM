<?php

namespace App\Services;

use App\Console\Commands\VerifyBackup;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Builds the Prometheus text exposition (format 0.0.4) for /api/metrics.
 * Operational counts reuse OperationalDigestService, the same numbers as the
 * Telegram digest, and are cached because pattern detection is expensive.
 */
class PrometheusMetricsService
{
    public const HEARTBEAT_KEY = 'simawar:scheduler:heartbeat';

    private const ATTENTION_CACHE_KEY = 'simawar:metrics:attention';

    private const ATTENTION_CACHE_SECONDS = 300;

    /** @var list<string> */
    private array $lines = [];

    public function __construct(private readonly OperationalDigestService $digest)
    {
    }

    public function render(): string
    {
        $this->lines = [];

        $databaseUp = $this->databaseUp();
        $this->gauge('simawar_database_up', 'Whether the application can query its database (1 = yes).', $databaseUp ? 1 : 0);

        // CACHE_STORE=database: when MySQL is down the cache is down too, and
        // the endpoint must still answer with simawar_database_up 0.
        $heartbeat = $databaseUp || config('cache.default') !== 'database' ? $this->heartbeat() : null;
        if (is_numeric($heartbeat)) {
            $this->gauge('simawar_scheduler_last_run_timestamp_seconds', 'Unix time of the last scheduler heartbeat.', (int) $heartbeat);
        }
        if ($databaseUp || config('cache.default') !== 'database') {
            $this->backupVerification();
        }

        if ($databaseUp) {
            $this->tableCount('simawar_queue_jobs_pending', 'Jobs waiting in the database queue.', 'jobs');
            $this->tableCount('simawar_queue_failed_jobs', 'Jobs in the failed_jobs table.', 'failed_jobs');
            $this->attentionItems();
        }

        return implode("\n", $this->lines)."\n";
    }

    private function databaseUp(): bool
    {
        try {
            DB::select('select 1');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function heartbeat(): mixed
    {
        try {
            return Cache::get(self::HEARTBEAT_KEY);
        } catch (Throwable) {
            return null;
        }
    }

    /** Result of the last simaster:verify-backup; absent until it has run. */
    private function backupVerification(): void
    {
        try {
            $result = Cache::get(VerifyBackup::RESULT_KEY);
            $lastOk = Cache::get(VerifyBackup::LAST_OK_KEY);
        } catch (Throwable) {
            return;
        }
        if (is_array($result) && isset($result['ok'])) {
            $this->gauge('simawar_backup_verify_ok', 'Whether the last backup verification passed (1 = yes).', $result['ok'] ? 1 : 0);
        }
        if (is_numeric($lastOk)) {
            $this->gauge('simawar_backup_last_verified_timestamp_seconds', 'Unix time of the last successful backup verification.', (int) $lastOk);
        }
    }

    private function tableCount(string $name, string $help, string $table): void
    {
        try {
            $this->gauge($name, $help, DB::table($table)->count());
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function attentionItems(): void
    {
        try {
            $counts = Cache::remember(self::ATTENTION_CACHE_KEY, self::ATTENTION_CACHE_SECONDS, fn () => array_filter(
                $this->digest->counts(),
                fn ($value) => is_int($value),
            ));
            $error = 0;
        } catch (Throwable $exception) {
            report($exception);
            $counts = [];
            $error = 1;
        }

        $this->gauge('simawar_attention_items_error', 'Whether the operational counts failed to load (1 = failed).', $error);
        if ($counts === []) {
            return;
        }

        $this->lines[] = '# HELP simawar_attention_items Operational items that need attention, as in the Telegram digest (cached 5 minutes).';
        $this->lines[] = '# TYPE simawar_attention_items gauge';
        foreach ($counts as $category => $value) {
            $this->lines[] = 'simawar_attention_items{category="'.$this->label((string) $category).'"} '.$value;
        }
    }

    private function gauge(string $name, string $help, int|float $value): void
    {
        $this->lines[] = '# HELP '.$name.' '.$help;
        $this->lines[] = '# TYPE '.$name.' gauge';
        $this->lines[] = $name.' '.$value;
    }

    private function label(string $value): string
    {
        return str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], $value);
    }
}
