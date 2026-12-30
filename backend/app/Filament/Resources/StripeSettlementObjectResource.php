<?php

namespace App\Filament\Resources;

use App\Domains\Admin\Services\AdminAuthorizationService;
use App\Domains\Payment\Models\StripeSettlementObject;
use App\Domains\Payment\Services\FinancialReconciliationService;
use App\Domains\Payment\Services\SettlementStatementExportService;
use App\Domains\Payment\Support\CurrencyPrecision;
use App\Filament\Resources\StripeSettlementObjectResource\Pages;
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
 * Read-only viewer for observed Stripe Connect settlement objects (Spec 028, F8).
 *
 * Visibility-only under OC-F-06: zero live Stripe API calls, no create/edit/delete.
 * Transfers and bank payouts carry distinct labels. Disputes expose an audited
 * internal note action gated on `manage_financial_disputes`.
 */
class StripeSettlementObjectResource extends Resource
{
    protected static ?string $model = StripeSettlementObject::class;

    protected static ?string $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationGroup = 'Finance';

    protected static ?string $navigationLabel = 'Stripe Settlement Objects';

    protected static ?string $pluralLabel = 'Stripe Settlement Objects';

    protected static ?string $slug = 'stripe-settlement-objects';

    protected static ?string $recordTitleAttribute = 'provider_id';

    protected static ?int $navigationSort = 9;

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

    public static function canManageDisputes(?User $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        return app(AdminAuthorizationService::class)->can(
            $user,
            AdminAuthorizationService::MANAGE_FINANCIAL_DISPUTES,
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

    public static function objectTypeLabel(?string $objectType): string
    {
        return match ($objectType) {
            StripeSettlementObject::TYPE_TRANSFER => 'Connect Transfer (platform → partner)',
            StripeSettlementObject::TYPE_TRANSFER_REVERSAL => 'Connect Transfer Reversal',
            StripeSettlementObject::TYPE_PAYOUT => 'Bank Payout (Stripe → bank)',
            StripeSettlementObject::TYPE_APPLICATION_FEE => 'Application Fee',
            StripeSettlementObject::TYPE_APPLICATION_FEE_REFUND => 'Application Fee Refund',
            StripeSettlementObject::TYPE_DISPUTE => 'Dispute',
            default => (string) $objectType,
        };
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

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->label('ID')
                    ->sortable(),
                Tables\Columns\TextColumn::make('object_type')
                    ->label('Object Type')
                    ->badge()
                    ->formatStateUsing(fn ($state): string => self::objectTypeLabel(is_string($state) ? $state : null))
                    ->colors([
                        'info' => fn ($state): bool => $state === StripeSettlementObject::TYPE_TRANSFER,
                        'success' => fn ($state): bool => $state === StripeSettlementObject::TYPE_PAYOUT,
                        'danger' => fn ($state): bool => $state === StripeSettlementObject::TYPE_DISPUTE,
                        'gray' => fn ($state): bool => ! in_array($state, [
                            StripeSettlementObject::TYPE_TRANSFER,
                            StripeSettlementObject::TYPE_PAYOUT,
                            StripeSettlementObject::TYPE_DISPUTE,
                        ], true),
                    ]),
                Tables\Columns\TextColumn::make('provider_id')
                    ->label('Provider ID')
                    ->searchable()
                    ->limit(32),
                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->badge(),
                Tables\Columns\TextColumn::make('partner_id')
                    ->label('Partner')
                    ->placeholder('—')
                    ->sortable(),
                Tables\Columns\TextColumn::make('amount_minor')
                    ->label('Amount')
                    ->formatStateUsing(fn (StripeSettlementObject $record, $state): string => self::formatMinor(
                        $state !== null ? (int) $state : null,
                        $record->currency,
                    )),
                Tables\Columns\TextColumn::make('fee_minor')
                    ->label('Fee')
                    ->formatStateUsing(fn (StripeSettlementObject $record, $state): string => self::formatMinor(
                        $state !== null ? (int) $state : null,
                        $record->currency,
                    )),
                Tables\Columns\TextColumn::make('currency')
                    ->label('Currency')
                    ->badge(),
                Tables\Columns\TextColumn::make('livemode')
                    ->label('Mode')
                    ->formatStateUsing(fn ($state): string => $state ? 'Live' : 'Test')
                    ->badge()
                    ->color(fn ($state): string => $state ? 'danger' : 'gray'),
                Tables\Columns\TextColumn::make('provider_event_created_at')
                    ->label('Provider Event At')
                    ->dateTime('M j, Y H:i')
                    ->sortable(),
                Tables\Columns\TextColumn::make('evidence_due_at')
                    ->label('Evidence Due')
                    ->dateTime('M j, Y H:i')
                    ->placeholder('—')
                    ->toggleable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('object_type')
                    ->label('Object Type')
                    ->options([
                        StripeSettlementObject::TYPE_TRANSFER => self::objectTypeLabel(StripeSettlementObject::TYPE_TRANSFER),
                        StripeSettlementObject::TYPE_PAYOUT => self::objectTypeLabel(StripeSettlementObject::TYPE_PAYOUT),
                        StripeSettlementObject::TYPE_DISPUTE => self::objectTypeLabel(StripeSettlementObject::TYPE_DISPUTE),
                        StripeSettlementObject::TYPE_TRANSFER_REVERSAL => self::objectTypeLabel(StripeSettlementObject::TYPE_TRANSFER_REVERSAL),
                        StripeSettlementObject::TYPE_APPLICATION_FEE => self::objectTypeLabel(StripeSettlementObject::TYPE_APPLICATION_FEE),
                        StripeSettlementObject::TYPE_APPLICATION_FEE_REFUND => self::objectTypeLabel(StripeSettlementObject::TYPE_APPLICATION_FEE_REFUND),
                    ]),
                Tables\Filters\SelectFilter::make('status')
                    ->label('Status')
                    ->options(fn (): array => StripeSettlementObject::query()
                        ->distinct()
                        ->orderBy('status')
                        ->pluck('status', 'status')
                        ->toArray()),
                Tables\Filters\TernaryFilter::make('livemode')
                    ->label('Live Mode'),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\Action::make('add_note')
                    ->label('Add Internal Note')
                    ->icon('heroicon-o-chat-bubble-left-ellipsis')
                    ->color('warning')
                    ->visible(fn (StripeSettlementObject $record): bool => self::canManageDisputes(auth()->user())
                        && $record->object_type === StripeSettlementObject::TYPE_DISPUTE)
                    ->form([
                        Forms\Components\Textarea::make('note')
                            ->label('Internal Note')
                            ->helperText('Internal only. PII, IBAN, card numbers and secrets are redacted before persistence.')
                            ->required()
                            ->maxLength(1000),
                    ])
                    ->action(function (StripeSettlementObject $record, array $data): void {
                        /** @var User $actor */
                        $actor = auth()->user();

                        try {
                            app(FinancialReconciliationService::class)->addDisputeNote(
                                $actor,
                                $record,
                                (string) $data['note'],
                            );
                        } catch (HttpException $e) {
                            Notification::make()->title('Note failed')->body($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title('Internal dispute note appended')->success()->send();
                    }),
            ])
            ->bulkActions([])
            ->defaultSort('provider_event_created_at', 'desc');
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Infolists\Components\Section::make('Observed Stripe Settlement Object')
                    ->schema([
                        Infolists\Components\TextEntry::make('id')->label('ID'),
                        Infolists\Components\TextEntry::make('object_type')
                            ->label('Object Type')
                            ->badge()
                            ->formatStateUsing(fn ($state): string => self::objectTypeLabel(is_string($state) ? $state : null)),
                        Infolists\Components\TextEntry::make('provider_id')->label('Provider ID'),
                        Infolists\Components\TextEntry::make('provider_account')->label('Provider Account'),
                        Infolists\Components\TextEntry::make('status')->label('Status')->badge(),
                        Infolists\Components\TextEntry::make('livemode')
                            ->label('Mode')
                            ->formatStateUsing(fn ($state): string => $state ? 'Live' : 'Test')
                            ->badge(),
                        Infolists\Components\TextEntry::make('partner_id')->label('Partner')->placeholder('—'),
                        Infolists\Components\TextEntry::make('booking_id')->label('Booking')->placeholder('—'),
                        Infolists\Components\TextEntry::make('currency')->label('Currency')->badge(),
                        Infolists\Components\TextEntry::make('amount_minor')
                            ->label('Amount')
                            ->formatStateUsing(fn (StripeSettlementObject $record, $state): string => self::formatMinor(
                                $state !== null ? (int) $state : null,
                                $record->currency,
                            )),
                        Infolists\Components\TextEntry::make('fee_minor')
                            ->label('Fee')
                            ->formatStateUsing(fn (StripeSettlementObject $record, $state): string => self::formatMinor(
                                $state !== null ? (int) $state : null,
                                $record->currency,
                            )),
                        Infolists\Components\TextEntry::make('failure_code')->label('Failure Code')->placeholder('—'),
                        Infolists\Components\TextEntry::make('failure_message')->label('Failure Message')->placeholder('—')->columnSpan(2),
                        Infolists\Components\TextEntry::make('arrival_date')->label('Arrival Date')->date()->placeholder('—'),
                        Infolists\Components\TextEntry::make('evidence_due_at')->label('Evidence Due')->dateTime()->placeholder('—'),
                        Infolists\Components\TextEntry::make('provider_event_created_at')->label('Provider Event At')->dateTime(),
                        Infolists\Components\TextEntry::make('is_conflicting')
                            ->label('Conflicting Observation')
                            ->formatStateUsing(fn ($state): string => $state ? 'Yes' : 'No'),
                    ])
                    ->columns(3),
                Infolists\Components\Section::make('Sanitized Facts')
                    ->schema([
                        Infolists\Components\TextEntry::make('sanitized_facts')
                            ->label('Sanitized Facts')
                            ->formatStateUsing(fn ($state): string => is_array($state)
                                ? (string) json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
                                : (string) $state)
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListStripeSettlementObjects::route('/'),
            'view' => Pages\ViewStripeSettlementObject::route('/{record}'),
        ];
    }
}
