<?php

namespace App\Filament\Resources;

use App\Domains\Admin\Services\AdminAuthorizationService;
use App\Domains\Payment\Models\FinancialReconciliationException;
use App\Domains\Payment\Services\FinancialReconciliationService;
use App\Domains\Payment\Services\SettlementStatementExportService;
use App\Domains\Payment\Support\CurrencyPrecision;
use App\Filament\Resources\FinancialReconciliationExceptionResource\Pages;
use App\Models\User;
use Filament\Forms;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Visible financial reconciliation exception queue (Spec 028, F8).
 *
 * Read requires `view_finances` (no `view_all_analytics` bypass). Queue actions
 * route through FinancialReconciliationService; `Waive` is controller-only.
 * Canonical `8|8` gaps are displayed read-only; nothing here mutates pre-Phase-F
 * bookings or stripe_webhook_events. No create/edit/delete.
 */
class FinancialReconciliationExceptionResource extends Resource
{
    protected static ?string $model = FinancialReconciliationException::class;

    protected static ?string $navigationIcon = 'heroicon-o-exclamation-triangle';

    protected static ?string $navigationGroup = 'Finance';

    protected static ?string $navigationLabel = 'Reconciliation Queue';

    protected static ?string $pluralLabel = 'Reconciliation Exceptions';

    protected static ?string $slug = 'financial-reconciliation-exceptions';

    protected static ?string $recordTitleAttribute = 'exception_type';

    protected static ?int $navigationSort = 7;

    public static function canViewAny(): bool
    {
        return self::canViewFinancials(auth()->user());
    }

    public static function canViewFinancials(?User $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        return app(AdminAuthorizationService::class)->can($user, 'view_finances');
    }

    public static function canWorkQueue(?User $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        $authz = app(AdminAuthorizationService::class);

        return $authz->can($user, AdminAuthorizationService::MANAGE_FINANCIAL_DISPUTES)
            || $authz->can($user, AdminAuthorizationService::PROPOSE_FINANCIAL_ADJUSTMENTS);
    }

    public static function canWaive(?User $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        return app(AdminAuthorizationService::class)->can(
            $user,
            AdminAuthorizationService::APPROVE_FINANCIAL_ADJUSTMENTS,
        );
    }

    public static function canView(Model $record): bool
    {
        return self::canViewAny();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function isTerminal(FinancialReconciliationException $record): bool
    {
        return in_array($record->status, [
            FinancialReconciliationException::STATUS_RESOLVED,
            FinancialReconciliationException::STATUS_WAIVED,
        ], true);
    }

    public static function formatMinor(?int $amountMinor, ?string $currency): string
    {
        if ($amountMinor === null) {
            return '—';
        }

        $normalized = CurrencyPrecision::normalize($currency);
        $exponent = CurrencyPrecision::minorUnitExponent($normalized);

        if ($normalized === null || $exponent === null) {
            return $amountMinor . ' ' . strtoupper((string) ($currency ?? 'UNKNOWN')) . ' (minor units)';
        }

        return SettlementStatementExportService::formatMinorUnits($amountMinor, $exponent)
            . ' ' . $normalized;
    }

    /**
     * @return array<int, string>
     */
    public static function assignableUsers(): array
    {
        return User::query()
            ->where('role', 'admin')
            ->where('status', 'active')
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (User $user): array => [(int) $user->id => $user->name])
            ->toArray();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->label('ID')
                    ->sortable(),
                Tables\Columns\TextColumn::make('exception_type')
                    ->label('Exception Type')
                    ->badge()
                    ->searchable(),
                Tables\Columns\TextColumn::make('severity')
                    ->label('Severity')
                    ->badge()
                    ->colors([
                        'info' => fn ($state): bool => $state === FinancialReconciliationException::SEVERITY_INFO,
                        'warning' => fn ($state): bool => $state === FinancialReconciliationException::SEVERITY_WARNING,
                        'danger' => fn ($state): bool => $state === FinancialReconciliationException::SEVERITY_CRITICAL,
                    ]),
                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->colors([
                        'warning' => fn ($state): bool => in_array($state, [
                            FinancialReconciliationException::STATUS_OPEN,
                            FinancialReconciliationException::STATUS_INVESTIGATING,
                        ], true),
                        'success' => fn ($state): bool => $state === FinancialReconciliationException::STATUS_RESOLVED,
                        'gray' => fn ($state): bool => $state === FinancialReconciliationException::STATUS_WAIVED,
                    ]),
                Tables\Columns\TextColumn::make('partner_id')
                    ->label('Partner')
                    ->placeholder('—')
                    ->sortable(),
                Tables\Columns\TextColumn::make('booking.reference')
                    ->label('Booking')
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('currency')
                    ->label('Currency')
                    ->badge()
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('expected_amount_minor')
                    ->label('Expected')
                    ->formatStateUsing(fn (FinancialReconciliationException $record, $state): string => self::formatMinor(
                        $state !== null ? (int) $state : null,
                        $record->currency,
                    )),
                Tables\Columns\TextColumn::make('observed_amount_minor')
                    ->label('Observed')
                    ->formatStateUsing(fn (FinancialReconciliationException $record, $state): string => self::formatMinor(
                        $state !== null ? (int) $state : null,
                        $record->currency,
                    )),
                Tables\Columns\TextColumn::make('delta_minor')
                    ->label('Delta')
                    ->formatStateUsing(fn (FinancialReconciliationException $record, $state): string => self::formatMinor(
                        $state !== null ? (int) $state : null,
                        $record->currency,
                    )),
                Tables\Columns\TextColumn::make('assignee.name')
                    ->label('Assignee')
                    ->placeholder('Unassigned'),
                Tables\Columns\TextColumn::make('first_detected_at')
                    ->label('First Detected')
                    ->dateTime('M j, Y H:i')
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options(array_combine(
                        FinancialReconciliationException::STATUSES,
                        FinancialReconciliationException::STATUSES,
                    )),
                Tables\Filters\SelectFilter::make('severity')
                    ->options(array_combine(
                        FinancialReconciliationException::SEVERITIES,
                        FinancialReconciliationException::SEVERITIES,
                    )),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\Action::make('assign')
                    ->label('Assign')
                    ->icon('heroicon-o-user-plus')
                    ->color('primary')
                    ->requiresConfirmation()
                    ->modalHeading('Assign Reconciliation Exception')
                    ->form([
                        Forms\Components\Select::make('assigned_to_user_id')
                            ->label('Assignee')
                            ->options(self::assignableUsers())
                            ->required(),
                    ])
                    ->visible(fn (FinancialReconciliationException $record): bool => self::canWorkQueue(auth()->user())
                        && ! self::isTerminal($record))
                    ->action(function (FinancialReconciliationException $record, array $data): void {
                        /** @var User $actor */
                        $actor = auth()->user();

                        try {
                            app(FinancialReconciliationService::class)->assign(
                                $actor,
                                $record,
                                (int) $data['assigned_to_user_id'],
                            );
                        } catch (HttpException $e) {
                            Notification::make()->title('Assignment failed')->body($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Reconciliation exception assigned')->success()->send();
                    }),
                Tables\Actions\Action::make('investigate')
                    ->label('Investigate')
                    ->icon('heroicon-o-magnifying-glass')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalHeading('Mark Investigating')
                    ->form([
                        Forms\Components\Textarea::make('notes')
                            ->label('Investigation Notes')
                            ->maxLength(1000),
                    ])
                    ->visible(fn (FinancialReconciliationException $record): bool => self::canWorkQueue(auth()->user())
                        && ! self::isTerminal($record))
                    ->action(function (FinancialReconciliationException $record, array $data): void {
                        /** @var User $actor */
                        $actor = auth()->user();

                        try {
                            app(FinancialReconciliationService::class)->markInvestigating(
                                $actor,
                                $record,
                                isset($data['notes']) ? (string) $data['notes'] : null,
                            );
                        } catch (HttpException $e) {
                            Notification::make()->title('Update failed')->body($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Reconciliation exception marked investigating')->warning()->send();
                    }),
                Tables\Actions\Action::make('resolve')
                    ->label('Resolve')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Resolve Reconciliation Exception')
                    ->form([
                        Forms\Components\Textarea::make('resolution_notes')
                            ->label('Resolution Notes')
                            ->required()
                            ->maxLength(1000),
                    ])
                    ->visible(fn (FinancialReconciliationException $record): bool => self::canWorkQueue(auth()->user())
                        && ! self::isTerminal($record))
                    ->action(function (FinancialReconciliationException $record, array $data): void {
                        /** @var User $actor */
                        $actor = auth()->user();

                        try {
                            app(FinancialReconciliationService::class)->resolve(
                                $actor,
                                $record,
                                (string) $data['resolution_notes'],
                            );
                        } catch (HttpException $e) {
                            Notification::make()->title('Resolution failed')->body($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Reconciliation exception resolved')->success()->send();
                    }),
                Tables\Actions\Action::make('waive')
                    ->label('Waive')
                    ->icon('heroicon-o-shield-exclamation')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Waive Reconciliation Exception')
                    ->modalDescription('Controller-only action. The discrepancy is closed as waived and recorded in the governance audit log.')
                    ->form([
                        Forms\Components\Textarea::make('resolution_notes')
                            ->label('Waiver Notes')
                            ->required()
                            ->maxLength(1000),
                    ])
                    ->visible(fn (FinancialReconciliationException $record): bool => self::canWaive(auth()->user())
                        && ! self::isTerminal($record))
                    ->action(function (FinancialReconciliationException $record, array $data): void {
                        /** @var User $actor */
                        $actor = auth()->user();

                        try {
                            app(FinancialReconciliationService::class)->waive(
                                $actor,
                                $record,
                                (string) $data['resolution_notes'],
                            );
                        } catch (HttpException $e) {
                            Notification::make()->title('Waiver failed')->body($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Reconciliation exception waived')->danger()->send();
                    }),
            ])
            ->bulkActions([])
            ->defaultSort('first_detected_at', 'desc');
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Infolists\Components\Section::make('Reconciliation Exception')
                    ->schema([
                        Infolists\Components\TextEntry::make('id')->label('ID'),
                        Infolists\Components\TextEntry::make('dedupe_key')->label('Dedupe Key')->columnSpan(2),
                        Infolists\Components\TextEntry::make('exception_type')->label('Exception Type')->badge(),
                        Infolists\Components\TextEntry::make('severity')->label('Severity')->badge(),
                        Infolists\Components\TextEntry::make('status')->label('Status')->badge(),
                        Infolists\Components\TextEntry::make('partner_id')->label('Partner')->placeholder('—'),
                        Infolists\Components\TextEntry::make('booking.reference')->label('Booking')->placeholder('—'),
                        Infolists\Components\TextEntry::make('currency')->label('Currency')->badge()->placeholder('—'),
                        Infolists\Components\TextEntry::make('expected_amount_minor')
                            ->label('Expected Amount')
                            ->formatStateUsing(fn (FinancialReconciliationException $record, $state): string => self::formatMinor(
                                $state !== null ? (int) $state : null,
                                $record->currency,
                            )),
                        Infolists\Components\TextEntry::make('observed_amount_minor')
                            ->label('Observed Amount')
                            ->formatStateUsing(fn (FinancialReconciliationException $record, $state): string => self::formatMinor(
                                $state !== null ? (int) $state : null,
                                $record->currency,
                            )),
                        Infolists\Components\TextEntry::make('delta_minor')
                            ->label('Delta')
                            ->formatStateUsing(fn (FinancialReconciliationException $record, $state): string => self::formatMinor(
                                $state !== null ? (int) $state : null,
                                $record->currency,
                            )),
                        Infolists\Components\TextEntry::make('summary')->label('Summary')->columnSpanFull(),
                        Infolists\Components\TextEntry::make('assignee.name')->label('Assignee')->placeholder('Unassigned'),
                        Infolists\Components\TextEntry::make('resolver.name')->label('Resolved By')->placeholder('—'),
                        Infolists\Components\TextEntry::make('resolved_at')->label('Resolved At')->dateTime()->placeholder('—'),
                        Infolists\Components\TextEntry::make('resolution_notes')->label('Resolution Notes')->placeholder('—')->columnSpanFull(),
                        Infolists\Components\TextEntry::make('occurrence_count')->label('Occurrences'),
                        Infolists\Components\TextEntry::make('first_detected_at')->label('First Detected')->dateTime(),
                        Infolists\Components\TextEntry::make('last_seen_at')->label('Last Seen')->dateTime(),
                    ])
                    ->columns(3),
            ]);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListFinancialReconciliationExceptions::route('/'),
            'view' => Pages\ViewFinancialReconciliationException::route('/{record}'),
        ];
    }
}
