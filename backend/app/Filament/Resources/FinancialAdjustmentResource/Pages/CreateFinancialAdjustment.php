<?php

namespace App\Filament\Resources\FinancialAdjustmentResource\Pages;

use App\Domains\Payment\Models\FinancialAdjustment;
use App\Domains\Payment\Models\SupplierEarningLedgerEntry;
use App\Domains\Payment\Services\FinancialAdjustmentService;
use App\Filament\Resources\FinancialAdjustmentResource;
use App\Models\User;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class CreateFinancialAdjustment extends CreateRecord
{
    protected static string $resource = FinancialAdjustmentResource::class;

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Adjustment Proposal')
                    ->schema([
                        Forms\Components\Select::make('partner_id')
                            ->label('Partner')
                            ->relationship('partner', 'id')
                            ->required(),
                        Forms\Components\TextInput::make('booking_id')
                            ->label('Booking ID')
                            ->numeric()
                            ->nullable(),
                        Forms\Components\TextInput::make('reconciliation_exception_id')
                            ->label('Reconciliation Exception ID')
                            ->numeric()
                            ->nullable(),
                        Forms\Components\Select::make('direction')
                            ->label('Direction')
                            ->options([
                                'credit' => 'Credit',
                                'debit' => 'Debit',
                            ])
                            ->required(),
                        Forms\Components\Select::make('balance_bucket')
                            ->label('Balance Bucket')
                            ->options(array_combine(
                                SupplierEarningLedgerEntry::BALANCE_BUCKETS,
                                SupplierEarningLedgerEntry::BALANCE_BUCKETS,
                            ))
                            ->default(SupplierEarningLedgerEntry::BUCKET_AVAILABLE_EARNINGS)
                            ->required(),
                        Forms\Components\TextInput::make('amount_minor')
                            ->label('Amount (minor units)')
                            ->numeric()
                            ->minValue(1)
                            ->required(),
                        Forms\Components\TextInput::make('currency')
                            ->label('Currency (ISO 4217)')
                            ->default('EUR')
                            ->maxLength(3)
                            ->required(),
                        Forms\Components\TextInput::make('reason_code')
                            ->label('Reason Code')
                            ->required()
                            ->maxLength(48),
                        Forms\Components\Textarea::make('rationale')
                            ->label('Rationale')
                            ->required()
                            ->maxLength(1000)
                            ->columnSpanFull(),
                        Forms\Components\TextInput::make('supporting_reference')
                            ->label('Supporting Reference')
                            ->maxLength(255),
                        Forms\Components\TextInput::make('idempotency_key')
                            ->label('Idempotency Key')
                            ->default(fn (): string => (string) Str::uuid())
                            ->maxLength(191)
                            ->required(),
                    ])
                    ->columns(2),
            ]);
    }

    protected function handleRecordCreation(array $data): Model
    {
        /** @var User $actor */
        $actor = auth()->user();

        return app(FinancialAdjustmentService::class)->propose($actor, $data);
    }

    protected function getRedirectUrl(): string
    {
        /** @var FinancialAdjustment $record */
        $record = $this->getRecord();

        return FinancialAdjustmentResource::getUrl('view', ['record' => $record->getKey()]);
    }
}
