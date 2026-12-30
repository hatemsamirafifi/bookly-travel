<?php

namespace App\Filament\Resources;

use App\Domains\Admin\Services\AdminAuthorizationService;
use App\Domains\Payment\Models\FinancialAdjustment;
use App\Domains\Payment\Services\FinancialAdjustmentService;
use App\Domains\Payment\Services\SettlementStatementExportService;
use App\Domains\Payment\Support\CurrencyPrecision;
use App\Filament\Resources\FinancialAdjustmentResource\Pages;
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
 * Maker/Checker manual financial adjustment resource (Spec 028, F8, OC-F-05).
 *
 * Read requires `view_finances` (no `view_all_analytics` bypass). Proposals are
 * created through FinancialAdjustmentService::propose() gated on
 * `propose_financial_adjustments`. Approve/Reject actions are only visible to
 * checkers holding `approve_financial_adjustments` on pending rows they did not
 * propose. No direct edit/delete.
 */
class FinancialAdjustmentResource extends Resource
{
    protected static ?string $model = FinancialAdjustment::class;

    protected static ?string $navigationIcon = 'heroicon-o-adjustments-horizontal';

    protected static ?string $navigationGroup = 'Finance';

    protected static ?string $navigationLabel = 'Financial Adjustments';

    protected static ?string $pluralLabel = 'Financial Adjustments';

    protected static ?string $slug = 'financial-adjustments';

    protected static ?string $recordTitleAttribute = 'adjustment_reference';

    protected static ?int $navigationSort = 6;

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

    public static function canPropose(?User $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        return app(AdminAuthorizationService::class)->can(
            $user,
            AdminAuthorizationService::PROPOSE_FINANCIAL_ADJUSTMENTS,
        );
    }

    public static function canApprove(?User $user, FinancialAdjustment $adjustment): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        if (! app(AdminAuthorizationService::class)->can(
            $user,
            AdminAuthorizationService::APPROVE_FINANCIAL_ADJUSTMENTS,
        )) {
            return false;
        }

        return $adjustment->status === FinancialAdjustment::STATUS_PENDING_APPROVAL
            && (int) $adjustment->proposed_by_user_id !== (int) $user->id;
    }

    public static function canCancel(?User $user, FinancialAdjustment $adjustment): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        if ($adjustment->status !== FinancialAdjustment::STATUS_PENDING_APPROVAL) {
            return false;
        }

        $authz = app(AdminAuthorizationService::class);

        if ($authz->can($user, AdminAuthorizationService::APPROVE_FINANCIAL_ADJUSTMENTS)) {
            return true;
        }

        return $authz->can($user, AdminAuthorizationService::PROPOSE_FINANCIAL_ADJUSTMENTS)
            && (int) $adjustment->proposed_by_user_id === (int) $user->id;
    }

    public static function canView(Model $record): bool
    {
        return self::canViewAny();
    }

    public static function canCreate(): bool
    {
        return self::canPropose(auth()->user());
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

    public static function formatMinor(int $amountMinor, ?string $currency): string
    {
        $exponent = CurrencyPrecision::minorUnitExponent($currency);

        if ($exponent === null) {
            return $amountMinor . ' ' . strtoupper((string) $currency) . ' (minor units)';
        }

        return SettlementStatementExportService::formatMinorUnits($amountMinor, $exponent)
            . ' ' . strtoupper((string) $currency);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('adjustment_reference')
                    ->label('Reference')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('partner_id')
                    ->label('Partner')
                    ->sortable(),
                Tables\Columns\TextColumn::make('direction')
                    ->label('Direction')
                    ->badge()
                    ->colors([
                        'success' => fn ($state): bool => $state === 'credit',
                        'danger' => fn ($state): bool => $state === 'debit',
                    ]),
                Tables\Columns\TextColumn::make('balance_bucket')
                    ->label('Balance Bucket'),
                Tables\Columns\TextColumn::make('amount_minor')
                    ->label('Amount')
                    ->formatStateUsing(fn (FinancialAdjustment $record, $state): string => self::formatMinor(
                        (int) $state,
                        (string) $record->currency,
                    ))
                    ->sortable(),
                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->colors([
                        'warning' => fn ($state): bool => $state === FinancialAdjustment::STATUS_PENDING_APPROVAL,
                        'success' => fn ($state): bool => $state === FinancialAdjustment::STATUS_APPROVED,
                        'danger' => fn ($state): bool => $state === FinancialAdjustment::STATUS_REJECTED,
                        'gray' => fn ($state): bool => $state === FinancialAdjustment::STATUS_CANCELLED,
                    ]),
                Tables\Columns\TextColumn::make('proposedBy.name')
                    ->label('Proposed By')
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('reviewedBy.name')
                    ->label('Reviewed By')
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Created At')
                    ->dateTime('M j, Y H:i')
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options(array_combine(FinancialAdjustment::STATUSES, FinancialAdjustment::STATUSES)),
                Tables\Filters\SelectFilter::make('direction')
                    ->options([
                        'credit' => 'Credit',
                        'debit' => 'Debit',
                    ]),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\Action::make('approve')
                    ->label('Approve')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Approve Financial Adjustment')
                    ->modalDescription('Approval posts an append-only manual adjustment entry to the supplier earnings ledger and records a governance audit entry.')
                    ->form([
                        Forms\Components\Textarea::make('review_notes')
                            ->label('Review Notes')
                            ->maxLength(1000),
                    ])
                    ->visible(fn (FinancialAdjustment $record): bool => self::canApprove(auth()->user(), $record))
                    ->action(function (FinancialAdjustment $record, array $data): void {
                        /** @var User $actor */
                        $actor = auth()->user();

                        try {
                            app(FinancialAdjustmentService::class)->approve(
                                $actor,
                                $record,
                                isset($data['review_notes']) ? (string) $data['review_notes'] : null,
                            );
                        } catch (HttpException $e) {
                            Notification::make()->title('Approval failed')->body($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Adjustment approved')->success()->send();
                    }),
                Tables\Actions\Action::make('reject')
                    ->label('Reject')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Reject Financial Adjustment')
                    ->form([
                        Forms\Components\Textarea::make('review_notes')
                            ->label('Review Notes')
                            ->required()
                            ->maxLength(1000),
                    ])
                    ->visible(fn (FinancialAdjustment $record): bool => self::canApprove(auth()->user(), $record))
                    ->action(function (FinancialAdjustment $record, array $data): void {
                        /** @var User $actor */
                        $actor = auth()->user();

                        try {
                            app(FinancialAdjustmentService::class)->reject(
                                $actor,
                                $record,
                                (string) $data['review_notes'],
                            );
                        } catch (HttpException $e) {
                            Notification::make()->title('Rejection failed')->body($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Adjustment rejected')->warning()->send();
                    }),
                Tables\Actions\Action::make('cancel')
                    ->label('Cancel')
                    ->icon('heroicon-o-no-symbol')
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalHeading('Cancel Financial Adjustment')
                    ->form([
                        Forms\Components\Textarea::make('notes')
                            ->label('Notes')
                            ->maxLength(1000),
                    ])
                    ->visible(fn (FinancialAdjustment $record): bool => self::canCancel(auth()->user(), $record))
                    ->action(function (FinancialAdjustment $record, array $data): void {
                        /** @var User $actor */
                        $actor = auth()->user();

                        try {
                            app(FinancialAdjustmentService::class)->cancel(
                                $actor,
                                $record,
                                isset($data['notes']) ? (string) $data['notes'] : null,
                            );
                        } catch (HttpException $e) {
                            Notification::make()->title('Cancellation failed')->body($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Adjustment cancelled')->success()->send();
                    }),
            ])
            ->bulkActions([])
            ->defaultSort('created_at', 'desc');
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Infolists\Components\Section::make('Financial Adjustment')
                    ->schema([
                        Infolists\Components\TextEntry::make('id')->label('ID'),
                        Infolists\Components\TextEntry::make('adjustment_reference')->label('Reference'),
                        Infolists\Components\TextEntry::make('status')->label('Status')->badge(),
                        Infolists\Components\TextEntry::make('partner_id')->label('Partner'),
                        Infolists\Components\TextEntry::make('booking_id')->label('Booking')->placeholder('—'),
                        Infolists\Components\TextEntry::make('direction')->label('Direction')->badge(),
                        Infolists\Components\TextEntry::make('balance_bucket')->label('Balance Bucket'),
                        Infolists\Components\TextEntry::make('amount_minor')
                            ->label('Amount')
                            ->formatStateUsing(fn (FinancialAdjustment $record, $state): string => self::formatMinor(
                                (int) $state,
                                (string) $record->currency,
                            )),
                        Infolists\Components\TextEntry::make('reason_code')->label('Reason Code'),
                        Infolists\Components\TextEntry::make('rationale')->label('Rationale')->columnSpanFull(),
                        Infolists\Components\TextEntry::make('supporting_reference')->label('Supporting Reference')->placeholder('—'),
                        Infolists\Components\TextEntry::make('proposedBy.name')->label('Proposed By')->placeholder('—'),
                        Infolists\Components\TextEntry::make('reviewedBy.name')->label('Reviewed By')->placeholder('—'),
                        Infolists\Components\TextEntry::make('reviewed_at')->label('Reviewed At')->dateTime()->placeholder('—'),
                        Infolists\Components\TextEntry::make('review_notes')->label('Review Notes')->placeholder('—')->columnSpanFull(),
                        Infolists\Components\TextEntry::make('posted_ledger_entry_id')->label('Posted Ledger Entry')->placeholder('—'),
                        Infolists\Components\TextEntry::make('created_at')->label('Created At')->dateTime(),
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
            'index' => Pages\ListFinancialAdjustments::route('/'),
            'create' => Pages\CreateFinancialAdjustment::route('/create'),
            'view' => Pages\ViewFinancialAdjustment::route('/{record}'),
        ];
    }
}
