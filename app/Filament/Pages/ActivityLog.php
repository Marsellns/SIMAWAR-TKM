<?php

namespace App\Filament\Pages;

use App\Models\DocumentCirculation;
use App\Models\InputUploadTagihanIbc;
use App\Models\PoHq;
use App\Models\PoVarcost;
use App\Models\Site;
use App\Models\SiteMonthlyMetric;
use App\Models\StatusPembayaran;
use App\Models\User;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Spatie\Activitylog\Models\Activity;

/**
 * Read-only audit trail of data changes recorded by spatie/laravel-activitylog.
 */
class ActivityLog extends Page implements HasTable
{
    use InteractsWithTable;

    /** Audited models and the module/data name shown to users. */
    public const SUBJECTS = [
        Site::class => 'Site',
        SiteMonthlyMetric::class => 'Profit & Loss',
        PoHq::class => 'PO HQ',
        PoVarcost::class => 'PO Varcost',
        StatusPembayaran::class => 'Status Pembayaran',
        InputUploadTagihanIbc::class => 'Tagihan IBC',
        DocumentCirculation::class => 'Presales',
        User::class => 'User Account',
    ];

    private const EVENTS = ['created' => 'Created', 'updated' => 'Updated', 'deleted' => 'Deleted'];

    protected string $view = 'filament.pages.activity-log';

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
        return 'Activity Log';
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(Activity::query()->with('causer'))
            ->columns([
                TextColumn::make('created_at')->label('Time (WIB)')
                    ->dateTime('d/m/Y H:i', DocumentCirculation::DISPLAY_TIMEZONE)->sortable(),
                TextColumn::make('causer.name')->label('User')->placeholder('System / import'),
                TextColumn::make('event')->label('Action')->badge()
                    ->formatStateUsing(fn (?string $state): string => self::EVENTS[$state] ?? (string) $state)
                    ->color(fn (?string $state): string => match ($state) {
                        'created' => 'success',
                        'deleted' => 'danger',
                        default => 'warning',
                    }),
                TextColumn::make('subject_type')->label('Data')
                    ->formatStateUsing(fn (?string $state): string => self::SUBJECTS[$state] ?? class_basename((string) $state)),
                TextColumn::make('subject_id')->label('ID'),
                TextColumn::make('change_summary')->label('Changes')
                    ->state(fn (Activity $record): array => self::summarize($record))
                    ->listWithLineBreaks()
                    ->limitList(4)
                    ->expandableLimitedList()
                    ->wrap(),
            ])
            ->filters([
                SelectFilter::make('subject_type')->label('Data')->options(self::SUBJECTS),
                SelectFilter::make('event')->label('Action')->options(self::EVENTS),
            ])
            ->defaultSort('created_at', 'desc')
            ->emptyStateHeading('No recorded changes yet');
    }

    /**
     * One "field: old → new" line per changed attribute. Values are shown as
     * plain text (Filament escapes them) and long values are shortened.
     *
     * @return list<string>
     */
    public static function summarize(Activity $activity): array
    {
        $changes = $activity->changes;
        $new = (array) ($changes->get('attributes') ?? []);
        $old = (array) ($changes->get('old') ?? []);
        $lines = [];
        foreach (array_unique([...array_keys($new), ...array_keys($old)]) as $field) {
            $before = array_key_exists($field, $old) ? self::display($old[$field]) : null;
            $after = array_key_exists($field, $new) ? self::display($new[$field]) : null;
            $lines[] = match (true) {
                $before === null => "{$field}: {$after}",
                $after === null => "{$field}: {$before} (removed)",
                default => "{$field}: {$before} → {$after}",
            };
        }

        return $lines === [] ? ['-'] : $lines;
    }

    private static function display(mixed $value): string
    {
        $text = match (true) {
            $value === null || $value === '' => '(empty)',
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '-',
        };

        return mb_strimwidth($text, 0, 80, '…', 'UTF-8');
    }
}
