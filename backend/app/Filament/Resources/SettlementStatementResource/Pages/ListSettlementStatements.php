<?php

namespace App\Filament\Resources\SettlementStatementResource\Pages;

use App\Domains\Partner\Models\Partner;
use App\Domains\Payment\Services\SettlementStatementService;
use App\Filament\Resources\SettlementStatementResource;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class ListSettlementStatements extends ListRecords
{
    protected static string $resource = SettlementStatementResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('generate_draft')
                ->label('Generate Draft')
                ->icon('heroicon-o-document-plus')
                ->color('primary')
                ->modalHeading('Generate Settlement Statement Draft')
                ->modalDescription('Generates a non-fiscal monthly settlement statement draft for the partner, currency and UTC period. Generation is recorded in the governance audit log.')
                ->form([
                    Forms\Components\Select::make('partner_id')
                        ->label('Partner')
                        ->options(fn (): array => Partner::query()->orderBy('id')->pluck('id', 'id')->toArray())
                        ->required(),
                    Forms\Components\TextInput::make('currency')
                        ->label('Currency (ISO 4217)')
                        ->default('EUR')
                        ->maxLength(3)
                        ->required(),
                    Forms\Components\TextInput::make('year')
                        ->label('Period Year (UTC)')
                        ->numeric()
                        ->default((int) now('UTC')->year)
                        ->required(),
                    Forms\Components\TextInput::make('month')
                        ->label('Period Month (UTC)')
                        ->numeric()
                        ->default((int) now('UTC')->month)
                        ->required(),
                ])
                ->visible(fn (): bool => SettlementStatementResource::canGenerateDraft(auth()->user()))
                ->action(function (array $data): void {
                    /** @var User $actor */
                    $actor = auth()->user();

                    try {
                        app(SettlementStatementService::class)->generateDraft(
                            (int) $data['partner_id'],
                            (string) $data['currency'],
                            (int) $data['year'],
                            (int) $data['month'],
                            $actor,
                        );
                    } catch (HttpException $e) {
                        Notification::make()->title('Draft generation failed')->body($e->getMessage())->danger()->send();

                        return;
                    } catch (Throwable $e) {
                        Notification::make()->title('Draft generation failed')->body($e->getMessage())->danger()->send();

                        return;
                    }

                    Notification::make()->title('Settlement statement draft generated')->success()->send();
                }),
        ];
    }
}
