<?php

namespace App\Filament\Resources\CommissionRuleResource\Pages;

use App\Domains\Payment\Models\CommissionRule;
use App\Domains\Payment\Services\CommissionRuleService;
use App\Filament\Resources\CommissionRuleResource;
use App\Models\User;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateCommissionRule extends CreateRecord
{
    protected static string $resource = CommissionRuleResource::class;

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Rule Terms')
                    ->schema([
                        Forms\Components\TextInput::make('rule_code')
                            ->label('Rule Code')
                            ->required()
                            ->maxLength(64),
                        Forms\Components\Select::make('scope_type')
                            ->label('Scope')
                            ->options(array_combine(CommissionRule::SCOPE_TYPES, CommissionRule::SCOPE_TYPES))
                            ->required(),
                        Forms\Components\Select::make('partner_id')
                            ->label('Partner')
                            ->relationship('partner', 'id')
                            ->required(fn (Forms\Get $get): bool => $get('scope_type') === CommissionRule::SCOPE_SUPPLIER_OVERRIDE),
                        Forms\Components\Select::make('tour_id')
                            ->label('Tour')
                            ->relationship('tour', 'id')
                            ->required(fn (Forms\Get $get): bool => $get('scope_type') === CommissionRule::SCOPE_PRODUCT_OVERRIDE),
                        Forms\Components\TextInput::make('tier_code')
                            ->label('Tier Code')
                            ->maxLength(32)
                            ->required(fn (Forms\Get $get): bool => $get('scope_type') === CommissionRule::SCOPE_PERFORMANCE_TIER),
                        Forms\Components\TextInput::make('rate_bps')
                            ->label('Rate (basis points)')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(10000)
                            ->required(),
                        Forms\Components\Select::make('commission_base_policy')
                            ->label('Commission Base Policy')
                            ->options(array_combine(CommissionRule::BASE_POLICIES, CommissionRule::BASE_POLICIES))
                            ->default(CommissionRule::BASE_GROSS_MINUS_SUPPLIER_DISCOUNT)
                            ->required(),
                        Forms\Components\Select::make('partial_refund_policy')
                            ->label('Partial Refund Policy')
                            ->options(array_combine(CommissionRule::PARTIAL_REFUND_POLICIES, CommissionRule::PARTIAL_REFUND_POLICIES))
                            ->default(CommissionRule::REFUND_PROPORTIONAL)
                            ->required(),
                        Forms\Components\DateTimePicker::make('effective_from')
                            ->label('Effective From (UTC)')
                            ->required(),
                        Forms\Components\DateTimePicker::make('effective_until')
                            ->label('Effective Until (UTC)'),
                        Forms\Components\Textarea::make('reason')
                            ->label('Reason')
                            ->required()
                            ->maxLength(500)
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
            ]);
    }

    protected function handleRecordCreation(array $data): Model
    {
        /** @var User $actor */
        $actor = auth()->user();

        return app(CommissionRuleService::class)->createRule($actor, $data, false);
    }

    protected function getRedirectUrl(): string
    {
        /** @var CommissionRule $record */
        $record = $this->getRecord();

        return CommissionRuleResource::getUrl('view', ['record' => $record->getKey()]);
    }
}
