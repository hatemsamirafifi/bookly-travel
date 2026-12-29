<?php

namespace App\Filament\Resources;

use App\Domains\Admin\Services\AdminAuthorizationService;
use App\Domains\Payment\Models\SettlementStatement;
use App\Domains\Payment\Services\SettlementStatementExportService;
use App\Domains\Payment\Services\SettlementStatementService;
use App\Domains\Payment\Support\CurrencyPrecision;
use App\Filament\Resources\SettlementStatementResource\Pages;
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
use Throwable;

/**
 * Non-fiscal monthly settlement statements resource (Spec 028, F8, OC-F-04).
 *
 * Read requires `view_finances` (no `view_all_analytics` bypass). Drafts are
 * generated via SettlementStatementService; Issue/Correction require
 * `manage_settlement_statements`; governed PDF/CSV downloads require
 * `export_financial_reports`. No direct create/edit/delete.
 */
class SettlementStatementResource extends Resource
{
    protected static ?string $model = SettlementStatement::class;

    protected static ?string $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationGroup = 'Finance';

    protected static ?string $navigationLabel = 'Settlement Statements';

    protected static ?string $pluralLabel = 'Settlement Statements';

    protected static ?string $slug = 'settlement-statements';

    protected static ?string $recordTitleAttribute = 'statement_number';

    protected static ?int $navigationSort = 8;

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

    public static function canGenerateDraft(?User $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        $authz = app(AdminAuthorizationService::class);

        return $authz->can($user, AdminAuthorizationService::MANAGE_SETTLEMENT_STATEMENTS)
            || $authz->can($user, AdminAuthorizationService::PROPOSE_FINANCIAL_ADJUSTMENTS);
    }

    public static function canManageStatements(?User $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        return app(AdminAuthorizationService::class)->can(
            $user,
            AdminAuthorizationService::MANAGE_SETTLEMENT_STATEMENTS,
        );
    }

    public static function canExportStatements(?User $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        return app(AdminAuthorizationService::class)->can($user, 'export_financial_reports');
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

    public static function formatStatementMinor(?int $amountMinor, SettlementStatement $statement): string
    {
        if ($amountMinor === null) {
            return '—';
        }

        $exponent = (int) $statement->minor_unit_exponent;
        if (CurrencyPrecision::minorUnitExponent($statement->currency) === null) {
            return $amountMinor . ' ' . strtoupper((string) $statement->currency) . ' (minor units)';
        }

        return SettlementStatementExportService::formatMinorUnits($amountMinor, $exponent);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('statement_number')
                    ->label('Statement Number')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('partner_id')
                    ->label('Partner')
                    ->sortable(),
                Tables\Columns\TextColumn::make('currency')
                    ->label('Currency')
                    ->badge(),
                Tables\Columns\TextColumn::make('period_year')
                    ->label('Period')
                    ->formatStateUsing(fn (SettlementStatement $record): string => sprintf(
                        '%04d-%02d (UTC)',
                        (int) $record->period_year,
                        (int) $record->period_month,
                    )),
                Tables\Columns\TextColumn::make('version')
                    ->label('Version')
                    ->sortable(),
                Tables\Columns\TextColumn::make('document_type')
                    ->label('Document Type')
                    ->badge(),
                Tables\Columns\TextColumn::make('status')
                    ->label('State')
                    ->badge()
                    ->formatStateUsing(fn (SettlementStatement $record): string => $record->effectiveIssuanceState())
                    ->colors([
                        'warning' => fn ($state): bool => in_array($state, [
                            SettlementStatement::STATUS_DRAFT,
                            SettlementStatement::ISSUANCE_STATE_HELD_DISCREPANCY,
                        ], true),
                        'success' => fn ($state): bool => $state === SettlementStatement::STATUS_ISSUED,
                        'gray' => fn ($state): bool => $state === SettlementStatement::STATUS_SUPERSEDED,
                    ]),
                Tables\Columns\TextColumn::make('closing_balance_minor')
                    ->label('Closing Balance')
                    ->formatStateUsing(fn (SettlementStatement $record, $state): string => self::formatStatementMinor(
                        $state !== null ? (int) $state : null,
                        $record,
                    )),
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Created At')
                    ->dateTime('M j, Y H:i')
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options(array_combine(SettlementStatement::STATUSES, SettlementStatement::STATUSES)),
                Tables\Filters\SelectFilter::make('currency')
                    ->options([
                        'EUR' => 'EUR',
                        'USD' => 'USD',
                        'GBP' => 'GBP',
                        'JPY' => 'JPY',
                        'KWD' => 'KWD',
                    ]),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\Action::make('issue')
                    ->label('Issue')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Issue Settlement Statement')
                    ->modalDescription('Issuing freezes the statement. Open critical discrepancies will hold issuance.')
                    ->visible(fn (SettlementStatement $record): bool => self::canManageStatements(auth()->user())
                        && $record->status === SettlementStatement::STATUS_DRAFT)
                    ->action(function (SettlementStatement $record): void {
                        /** @var User $actor */
                        $actor = auth()->user();

                        try {
                            app(SettlementStatementService::class)->issueStatement($record, $actor);
                        } catch (HttpException $e) {
                            Notification::make()->title('Issuance failed')->body($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Settlement statement issued')->success()->send();
                    }),
                Tables\Actions\Action::make('create_correction')
                    ->label('Create Correction (v+1)')
                    ->icon('heroicon-o-arrow-path')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalHeading('Create Correction Statement (v+1)')
                    ->form([
                        Forms\Components\Select::make('document_type')
                            ->label('Document Type')
                            ->options([
                                SettlementStatement::TYPE_ADJUSTMENT => SettlementStatement::TYPE_ADJUSTMENT,
                                SettlementStatement::TYPE_CREDIT_ADJUSTMENT => SettlementStatement::TYPE_CREDIT_ADJUSTMENT,
                            ])
                            ->default(SettlementStatement::TYPE_ADJUSTMENT)
                            ->required(),
                        Forms\Components\Textarea::make('reason')
                            ->label('Reason')
                            ->required()
                            ->maxLength(500),
                    ])
                    ->visible(fn (SettlementStatement $record): bool => self::canManageStatements(auth()->user())
                        && $record->status === SettlementStatement::STATUS_ISSUED)
                    ->action(function (SettlementStatement $record, array $data): void {
                        /** @var User $actor */
                        $actor = auth()->user();

                        try {
                            app(SettlementStatementService::class)->createCorrectionStatement(
                                $record,
                                (string) $data['reason'],
                                $actor,
                                (string) ($data['document_type'] ?? SettlementStatement::TYPE_ADJUSTMENT),
                            );
                        } catch (Throwable $e) {
                            Notification::make()->title('Correction failed')->body($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Correction statement created')->success()->send();
                    }),
                Tables\Actions\Action::make('download_pdf')
                    ->label('Download PDF')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('gray')
                    ->visible(fn (SettlementStatement $record): bool => self::canExportStatements(auth()->user()))
                    ->action(function (SettlementStatement $record) {
                        /** @var User $actor */
                        $actor = auth()->user();
                        $file = app(SettlementStatementExportService::class)->export(
                            $record,
                            SettlementStatementExportService::FORMAT_PDF,
                            $actor,
                        );

                        return response($file->content, 200, $file->headers);
                    }),
                Tables\Actions\Action::make('download_csv')
                    ->label('Download CSV')
                    ->icon('heroicon-o-document-arrow-down')
                    ->color('gray')
                    ->visible(fn (SettlementStatement $record): bool => self::canExportStatements(auth()->user()))
                    ->action(function (SettlementStatement $record) {
                        /** @var User $actor */
                        $actor = auth()->user();
                        $file = app(SettlementStatementExportService::class)->export(
                            $record,
                            SettlementStatementExportService::FORMAT_CSV,
                            $actor,
                        );

                        return response($file->content, 200, $file->headers);
                    }),
            ])
            ->bulkActions([])
            ->defaultSort('created_at', 'desc');
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Infolists\Components\Section::make('Statement')
                    ->schema([
                        Infolists\Components\TextEntry::make('id')->label('ID'),
                        Infolists\Components\TextEntry::make('statement_number')->label('Statement Number'),
                        Infolists\Components\TextEntry::make('partner_id')->label('Partner'),
                        Infolists\Components\TextEntry::make('currency')->label('Currency')->badge(),
                        Infolists\Components\TextEntry::make('period_year')
                            ->label('Period')
                            ->formatStateUsing(fn (SettlementStatement $record): string => sprintf(
                                '%04d-%02d (UTC)',
                                (int) $record->period_year,
                                (int) $record->period_month,
                            )),
                        Infolists\Components\TextEntry::make('version')->label('Version'),
                        Infolists\Components\TextEntry::make('document_type')->label('Document Type')->badge(),
                        Infolists\Components\TextEntry::make('document_classification')->label('Classification'),
                        Infolists\Components\TextEntry::make('status')
                            ->label('State')
                            ->badge()
                            ->formatStateUsing(fn (SettlementStatement $record): string => $record->effectiveIssuanceState()),
                        Infolists\Components\TextEntry::make('has_open_discrepancies')
                            ->label('Open Discrepancies')
                            ->formatStateUsing(fn ($state): string => $state ? 'Yes' : 'No'),
                    ])
                    ->columns(3),
                Infolists\Components\Section::make('Balances')
                    ->schema([
                        Infolists\Components\TextEntry::make('opening_balance_minor')->label('Opening Balance')
                            ->formatStateUsing(fn (SettlementStatement $record, $state): string => self::formatStatementMinor(
                                $state !== null ? (int) $state : null,
                                $record,
                            )),
                        Infolists\Components\TextEntry::make('gross_sales_minor')->label('Gross Sales')
                            ->formatStateUsing(fn (SettlementStatement $record, $state): string => self::formatStatementMinor(
                                $state !== null ? (int) $state : null,
                                $record,
                            )),
                        Infolists\Components\TextEntry::make('supplier_discounts_minor')->label('Supplier Discounts')
                            ->formatStateUsing(fn (SettlementStatement $record, $state): string => self::formatStatementMinor(
                                $state !== null ? (int) $state : null,
                                $record,
                            )),
                        Infolists\Components\TextEntry::make('commission_minor')->label('Commission')
                            ->formatStateUsing(fn (SettlementStatement $record, $state): string => self::formatStatementMinor(
                                $state !== null ? (int) $state : null,
                                $record,
                            )),
                        Infolists\Components\TextEntry::make('tax_withheld_minor')->label('Tax Withheld')
                            ->formatStateUsing(fn (SettlementStatement $record, $state): string => self::formatStatementMinor(
                                $state !== null ? (int) $state : null,
                                $record,
                            )),
                        Infolists\Components\TextEntry::make('refund_principal_minor')->label('Refund Principal')
                            ->formatStateUsing(fn (SettlementStatement $record, $state): string => self::formatStatementMinor(
                                $state !== null ? (int) $state : null,
                                $record,
                            )),
                        Infolists\Components\TextEntry::make('refund_commission_reversal_minor')->label('Refund Commission Reversal')
                            ->formatStateUsing(fn (SettlementStatement $record, $state): string => self::formatStatementMinor(
                                $state !== null ? (int) $state : null,
                                $record,
                            )),
                        Infolists\Components\TextEntry::make('dispute_loss_minor')->label('Dispute Loss')
                            ->formatStateUsing(fn (SettlementStatement $record, $state): string => self::formatStatementMinor(
                                $state !== null ? (int) $state : null,
                                $record,
                            )),
                        Infolists\Components\TextEntry::make('dispute_fee_minor')->label('Dispute Fee')
                            ->formatStateUsing(fn (SettlementStatement $record, $state): string => self::formatStatementMinor(
                                $state !== null ? (int) $state : null,
                                $record,
                            )),
                        Infolists\Components\TextEntry::make('held_dispute_minor')->label('Held Dispute')
                            ->formatStateUsing(fn (SettlementStatement $record, $state): string => self::formatStatementMinor(
                                $state !== null ? (int) $state : null,
                                $record,
                            )),
                        Infolists\Components\TextEntry::make('manual_adjustments_minor')->label('Manual Adjustments')
                            ->formatStateUsing(fn (SettlementStatement $record, $state): string => self::formatStatementMinor(
                                $state !== null ? (int) $state : null,
                                $record,
                            )),
                        Infolists\Components\TextEntry::make('transferred_to_connect_minor')->label('Transferred to Connect')
                            ->formatStateUsing(fn (SettlementStatement $record, $state): string => self::formatStatementMinor(
                                $state !== null ? (int) $state : null,
                                $record,
                            )),
                        Infolists\Components\TextEntry::make('settled_bank_payout_minor')->label('Settled Bank Payout')
                            ->formatStateUsing(fn (SettlementStatement $record, $state): string => self::formatStatementMinor(
                                $state !== null ? (int) $state : null,
                                $record,
                            )),
                        Infolists\Components\TextEntry::make('closing_balance_minor')->label('Closing Balance')
                            ->formatStateUsing(fn (SettlementStatement $record, $state): string => self::formatStatementMinor(
                                $state !== null ? (int) $state : null,
                                $record,
                            )),
                    ])
                    ->columns(3),
                Infolists\Components\Section::make('Governance')
                    ->schema([
                        Infolists\Components\TextEntry::make('content_sha256')->label('Content SHA-256')->placeholder('—')->columnSpanFull(),
                        Infolists\Components\TextEntry::make('issuedBy.name')->label('Issued By')->placeholder('—'),
                        Infolists\Components\TextEntry::make('issued_at')->label('Issued At')->dateTime()->placeholder('—'),
                        Infolists\Components\TextEntry::make('superseded_at')->label('Superseded At')->dateTime()->placeholder('—'),
                        Infolists\Components\TextEntry::make('notes')->label('Notes')->placeholder('—')->columnSpanFull(),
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
            'index' => Pages\ListSettlementStatements::route('/'),
            'view' => Pages\ViewSettlementStatement::route('/{record}'),
        ];
    }
}
