<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * One website Excel upload and its outcome.
 *
 * Recording is best effort: a failure to write history is reported but never
 * interrupts the import itself (e.g. before the migration has been run).
 */
class ImportRun extends Model
{
    public const STATUS_RUNNING = 'running';

    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILED = 'failed';

    /** A run still "running" after this many minutes was cut off (timeout/crash). */
    public const INTERRUPTED_AFTER_MINUTES = 30;

    protected $fillable = [
        'module', 'file_name', 'file_size', 'user_id', 'user_name', 'status',
        'rows_processed', 'rows_skipped', 'summary', 'error_message',
        'started_at', 'finished_at', 'duration_ms',
    ];

    protected $casts = [
        'file_size' => 'integer',
        'rows_processed' => 'integer',
        'rows_skipped' => 'integer',
        'duration_ms' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    private ?int $startedNs = null;

    /** Shown as the user of imports started from the command line. */
    public const CLI_USER = 'CLI (artisan)';

    public static function begin(string $module, ?UploadedFile $file): ?self
    {
        try {
            $user = auth()->user();
        } catch (Throwable $exception) {
            report($exception);
            $user = null;
        }

        return self::start([
            'module' => $module,
            'file_name' => (string) ($file?->getClientOriginalName() ?: '-'),
            'file_size' => $file?->getSize() ?: null,
            'user_id' => $user?->getKey(),
            'user_name' => $user?->name,
        ]);
    }

    /** An import run by an artisan command; $fileName is the workbook it read, if known. */
    public static function beginCli(string $module, ?string $fileName = null): ?self
    {
        return self::start([
            'module' => $module,
            'file_name' => $fileName === null || $fileName === '' ? '-' : basename(str_replace('\\', '/', $fileName)),
            'file_size' => null,
            'user_id' => null,
            'user_name' => self::CLI_USER,
        ]);
    }

    private static function start(array $attributes): ?self
    {
        try {
            $run = self::create([
                ...$attributes,
                'module' => mb_substr($attributes['module'], 0, 100),
                'file_name' => mb_substr($attributes['file_name'], 0, 255),
                'status' => self::STATUS_RUNNING,
                'started_at' => now(),
            ]);
            $run->startedNs = hrtime(true);

            return $run;
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    public function succeed(?int $processed = null, ?int $skipped = null, ?string $summary = null): void
    {
        $this->finish([
            'status' => self::STATUS_SUCCESS,
            'rows_processed' => $processed,
            'rows_skipped' => $skipped,
            'summary' => $summary === null ? null : mb_strimwidth($summary, 0, 500, '…', 'UTF-8'),
        ]);
    }

    public function fail(Throwable|string $error): void
    {
        $message = match (true) {
            is_string($error) => $error,
            $error instanceof ValidationException => implode(' ', $error->validator->errors()->all()),
            default => class_basename($error).': '.$error->getMessage(),
        };

        $this->finish([
            'status' => self::STATUS_FAILED,
            'error_message' => mb_strimwidth($message, 0, 1000, '…', 'UTF-8'),
        ]);
    }

    /** Status shown to users; long-running leftovers count as interrupted. */
    public function displayStatus(): string
    {
        if ($this->status === self::STATUS_RUNNING
            && $this->started_at?->lt(now()->subMinutes(self::INTERRUPTED_AFTER_MINUTES))) {
            return 'interrupted';
        }

        return $this->status;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    private function finish(array $attributes): void
    {
        try {
            $duration = $this->startedNs !== null
                ? intdiv(hrtime(true) - $this->startedNs, 1_000_000)
                : (int) $this->started_at?->diffInMilliseconds(now());

            $this->forceFill([...$attributes, 'finished_at' => now(), 'duration_ms' => max(0, $duration)])->save();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
