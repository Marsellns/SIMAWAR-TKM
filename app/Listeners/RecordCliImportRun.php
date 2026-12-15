<?php

namespace App\Listeners;

use App\Models\ImportRun;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Symfony\Component\Console\Input\InputInterface;
use Throwable;

/**
 * Records artisan dataset imports in Import History, next to website uploads.
 *
 * Laravel raises these events for a command started from the command line
 * (not for a command another command calls), so `dataset:import-all` is one
 * run. Commands do not report row totals, so those stay empty ("—").
 */
class RecordCliImportRun
{
    /** @var array<string, list<ImportRun|null>> open runs per command name */
    private array $open = [];

    public static function isImportCommand(?string $command): bool
    {
        $command = (string) $command;

        return str_starts_with($command, 'dataset:import')
            || in_array($command, ['simawar:import-pnl', 'equipment:import-inventory'], true);
    }

    public function starting(CommandStarting $event): void
    {
        if (! self::isImportCommand($event->command)) {
            return;
        }

        $this->open[$event->command][] = ImportRun::beginCli($event->command, $this->sourceFile($event->input));
    }

    public function finished(CommandFinished $event): void
    {
        if (! self::isImportCommand($event->command) || empty($this->open[$event->command])) {
            return;
        }

        $run = array_pop($this->open[$event->command]);
        if ($event->exitCode === 0) {
            $run?->succeed(null, null, 'Command finished successfully.');
        } else {
            $run?->fail("Command exited with code {$event->exitCode}. See the command output or storage/logs/laravel.log.");
        }
    }

    /** The workbook given with --file or a `file` argument, when the command has one. */
    private function sourceFile(InputInterface $input): ?string
    {
        try {
            foreach (['option' => 'file', 'argument' => 'file'] as $kind => $name) {
                $value = $kind === 'option'
                    ? ($input->hasOption($name) ? $input->getOption($name) : null)
                    : ($input->hasArgument($name) ? $input->getArgument($name) : null);
                if (is_string($value) && $value !== '') {
                    return $value;
                }
            }
        } catch (Throwable) {
            // The input is not bound to the command yet; the file is optional.
        }

        return null;
    }
}
