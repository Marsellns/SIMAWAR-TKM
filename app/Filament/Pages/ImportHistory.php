<?php

namespace App\Filament\Pages;

use App\Models\DocumentCirculation;
use App\Models\ImportRun;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/**
 * Read-only history of Excel uploads made through the website.
 */
class ImportHistory extends Page implements HasTable
{
    use InteractsWithTable;

    private const STATUSES = [
        ImportRun::STATUS_SUCCESS => 'Success',
        ImportRun::STATUS_FAILED => 'Failed',
        ImportRun::STATUS_RUNNING => 'Running',
        'interrupted' => 'Interrupted',
    ];

    protected string $view = 'filament.pages.import-history';

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user?->account_status === 'approved' && $user->hasRole('admin') && $user->dashboardViewerRole() === null;
    }

    public function getTitle(): string
    {
        return 'Import History';
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(ImportRun::query())
            ->columns([
                TextColumn::make('started_at')->label('Started (WIB)')
                    ->dateTime('d/m/Y H:i', DocumentCirculation::DISPLAY_TIMEZONE)->sortable(),
                TextColumn::make('module')->label('Module')->searchable()->sortable(),
                TextColumn::make('file_name')->label('File')->searchable()->limit(40)
                    ->tooltip(fn (ImportRun $record): string => $record->file_name),
                TextColumn::make('user_name')->label('User')->placeholder('-')->searchable(),
                TextColumn::make('status')->label('Status')->badge()
                    ->state(fn (ImportRun $record): string => $record->displayStatus())
                    ->formatStateUsing(fn (string $state): string => self::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        ImportRun::STATUS_SUCCESS => 'success',
                        ImportRun::STATUS_FAILED, 'interrupted' => 'danger',
                        default => 'warning',
                    }),
                TextColumn::make('rows_processed')->label('Rows')->numeric(locale: 'id')->placeholder('—'),
                TextColumn::make('rows_skipped')->label('Skipped')->numeric(locale: 'id')->placeholder('—'),
                TextColumn::make('duration_ms')->label('Duration')
                    ->formatStateUsing(fn (?int $state): string => self::duration($state))->placeholder('—'),
                TextColumn::make('result')->label('Result')
                    ->state(fn (ImportRun $record): ?string => $record->error_message ?: $record->summary)
                    ->placeholder('—')->wrap()->limit(160),
            ])
            ->filters([
                SelectFilter::make('status')->label('Status')->options([
                    ImportRun::STATUS_SUCCESS => 'Success',
                    ImportRun::STATUS_FAILED => 'Failed',
                    ImportRun::STATUS_RUNNING => 'Running / interrupted',
                ]),
                SelectFilter::make('module')->label('Module')
                    ->options(fn (): array => ImportRun::query()->distinct()->orderBy('module')->pluck('module', 'module')->all()),
            ])
            ->defaultSort('started_at', 'desc')
            ->emptyStateHeading('No Excel uploads recorded yet');
    }

    public static function duration(?int $milliseconds): string
    {
        return match (true) {
            $milliseconds === null => '—',
            $milliseconds < 1000 => $milliseconds.' ms',
            $milliseconds < 60_000 => number_format($milliseconds / 1000, 1).' s',
            default => sprintf('%d:%02d min', intdiv($milliseconds, 60_000), intdiv($milliseconds % 60_000, 1000)),
        };
    }
}
