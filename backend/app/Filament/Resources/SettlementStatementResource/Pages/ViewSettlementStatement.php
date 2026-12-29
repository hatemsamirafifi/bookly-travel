<?php

namespace App\Filament\Resources\SettlementStatementResource\Pages;

use App\Domains\Payment\Models\SettlementStatement;
use App\Filament\Resources\SettlementStatementResource;
use Filament\Infolists\Infolist;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;

class ViewSettlementStatement extends ViewRecord
{
    protected static string $resource = SettlementStatementResource::class;

    public function getTitle(): string|Htmlable
    {
        /** @var SettlementStatement $record */
        $record = $this->getRecord();

        return "Settlement Statement {$record->statement_number}";
    }

    public function infolist(Infolist $infolist): Infolist
    {
        return SettlementStatementResource::infolist($infolist);
    }
}
