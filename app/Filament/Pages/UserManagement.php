<?php

namespace App\Filament\Pages;

use App\Models\User;
use App\Services\DeleteUserAccount;
use App\Support\DashboardViewerRole;
use App\Support\RoleChangeLog;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;

class UserManagement extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.user-management';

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
        return 'Kelola Pengguna';
    }

    public function table(Table $table): Table
    {
        $accessOptions = ['viewer' => 'Viewer (all modules)', ...DashboardViewerRole::options()];

        return $table
            ->query(User::query()->with('roles'))
            ->columns([
                TextColumn::make('name')->label('Name')->searchable()->sortable(),
                TextColumn::make('email')->label('Email / Login ID')->searchable(),
                TextColumn::make('roles.name')->label('Role')->badge()->placeholder('None yet'),
                TextColumn::make('account_status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'approved' => 'Approved',
                        'pending' => 'Pending',
                        'rejected' => 'Rejected',
                        default => $state,
                    })
                    ->color(fn (User $record): string => match ($record->account_status) {
                        'approved' => 'success',
                        'pending' => 'warning',
                        default => 'danger',
                    }),
                TextColumn::make('created_at')->label('Created')->dateTime('d/m/Y H:i')->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->recordActions([
                Action::make('changeDashboardAccess')
                    ->label('Change dashboard access')
                    ->icon('heroicon-o-key')
                    ->visible(fn (User $record): bool => static::canAccess() && $this->canChangeDashboardAccess($record))
                    ->schema([
                        Select::make('role')
                            ->label('Access role')
                            ->options($accessOptions)
                            ->in(array_keys($accessOptions))
                            ->default(fn (User $record) => $record->dashboardViewerRole()?->value
                                ?? ($record->hasRole('viewer') ? 'viewer' : null))
                            ->required(),
                    ])
                    ->action(function (User $record, array $data): void {
                        abort_unless(static::canAccess(), 403);

                        DB::transaction(function () use ($record, $data): void {
                            $user = User::query()->lockForUpdate()->findOrFail($record->getKey());
                            abort_unless($this->canChangeDashboardAccess($user), 403);
                            RoleChangeLog::sync($user, [$data['role']], 'dashboard access change');
                        });

                        Notification::make()->title('Dashboard access updated successfully')->success()->send();
                    }),
                // Admin access is never granted by self-registration. An admin
                // grants it here deliberately, retyping the target's e-mail.
                Action::make('makeAdmin')
                    ->label('Make admin')
                    ->icon('heroicon-o-shield-check')
                    ->color('warning')
                    ->visible(fn (User $record): bool => static::canAccess() && $this->canChangeDashboardAccess($record)
                        && $record->getKey() !== auth()->id())
                    ->modalHeading(fn (User $record): string => 'Give administrator access to '.$record->email.'?')
                    ->modalDescription('Administrators can change every module\'s data, approve accounts and manage users. Retype the e-mail to confirm.')
                    ->modalSubmitActionLabel('Make admin')
                    ->schema([
                        TextInput::make('confirm_email')
                            ->label('Retype e-mail / login ID')
                            ->required()
                            ->in(fn (User $record): array => [$record->email]),
                    ])
                    ->action(function (User $record, array $data): void {
                        abort_unless(static::canAccess(), 403);

                        DB::transaction(function () use ($record, $data): void {
                            $user = User::query()->lockForUpdate()->findOrFail($record->getKey());
                            abort_unless($this->canChangeDashboardAccess($user) && $user->getKey() !== auth()->id(), 403);
                            abort_unless(hash_equals((string) $user->email, (string) ($data['confirm_email'] ?? '')), 422);
                            RoleChangeLog::sync($user, ['admin'], 'granted administrator access');
                        });

                        Notification::make()->title('Administrator access granted')->success()->send();
                    }),
                Action::make('deleteUser')
                    ->label('Delete')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->visible(fn (User $record): bool => static::canAccess() && $record->getKey() !== auth()->id())
                    ->requiresConfirmation()
                    ->modalHeading(fn (User $record): string => 'Delete user '.$record->email.'?')
                    ->modalDescription('This account will be permanently deleted and can no longer be used to sign in.')
                    ->modalSubmitActionLabel('Yes, delete user')
                    ->action(function (User $record): void {
                        abort_unless(static::canAccess(), 403);

                        $deleted = app(DeleteUserAccount::class)->delete(auth()->user(), $record);

                        $notification = Notification::make()
                            ->title($deleted ? 'User deleted successfully' : 'The user could not be deleted');

                        if ($deleted) {
                            $notification->success();
                        } else {
                            $notification->danger();
                        }

                        $notification->send();
                    }),
            ]);
    }

    private function canChangeDashboardAccess(User $user): bool
    {
        return $user->account_status === 'approved' && ! $user->hasRole('admin');
    }
}
