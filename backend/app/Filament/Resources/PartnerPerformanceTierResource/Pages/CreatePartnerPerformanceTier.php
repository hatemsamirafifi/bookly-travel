<?php

namespace App\Filament\Resources\PartnerPerformanceTierResource\Pages;

use App\Domains\Payment\Models\PartnerPerformanceTier;
use App\Domains\Payment\Services\CommissionRuleService;
use App\Filament\Resources\PartnerPerformanceTierResource;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreatePartnerPerformanceTier extends CreateRecord
{
    protected static string $resource = PartnerPerformanceTierResource::class;

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Prospective Tier Evaluation')
                    ->schema([
                        Forms\Components\Select::make('partner_id')
                            ->label('Partner')
                            ->relationship('partner', 'id')
                            ->required(),
                        Forms\Components\TextInput::make('tier_code')
                            ->label('Tier Code')
                            ->required()
                            ->maxLength(32),
                        Forms\Components\DateTimePicker::make('evaluation_period_start')
                            ->label('Evaluation Period Start (UTC)')
                            ->required(),
                        Forms\Components\DateTimePicker::make('evaluation_period_end')
                            ->label('Evaluation Period End (UTC)')
                            ->required(),
                        Forms\Components\DateTimePicker::make('effective_from')
                            ->label('Effective From (UTC)')
                            ->required(),
                        Forms\Components\DateTimePicker::make('effective_until')
                            ->label('Effective Until (UTC)'),
                        Forms\Components\Textarea::make('metrics_snapshot_json')
                            ->label('Metrics Snapshot (JSON)')
                            ->default('{}')
                            ->columnSpanFull(),
                        Forms\Components\Textarea::make('notes')
                            ->label('Notes')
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

        $metrics = [];
        $rawMetrics = trim((string) ($data['metrics_snapshot_json'] ?? ''));
        if ($rawMetrics !== '') {
            $decoded = json_decode($rawMetrics, true);
            if (! is_array($decoded)) {
                throw ValidationException::withMessages([
                    'metrics_snapshot_json' => 'Metrics snapshot must be a JSON object.',
                ]);
            }
            $metrics = $decoded;
        }

        $effectiveUntil = ! empty($data['effective_until'])
            ? CarbonImmutable::parse((string) $data['effective_until'])
            : null;

        return app(CommissionRuleService::class)->assignPerformanceTier(
            actor: $actor,
            partnerId: (int) $data['partner_id'],
            tierCode: (string) $data['tier_code'],
            evaluationPeriodStart: CarbonImmutable::parse((string) $data['evaluation_period_start']),
            evaluationPeriodEnd: CarbonImmutable::parse((string) $data['evaluation_period_end']),
            metricsSnapshot: $metrics,
            effectiveFrom: CarbonImmutable::parse((string) $data['effective_from']),
            effectiveUntil: $effectiveUntil,
            notes: isset($data['notes']) && trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null,
        );
    }

    protected function getRedirectUrl(): string
    {
        /** @var PartnerPerformanceTier $record */
        $record = $this->getRecord();

        return PartnerPerformanceTierResource::getUrl('view', ['record' => $record->getKey()]);
    }
}
