<?php

namespace App\Filament\Resources\FinancialAdjustmentResource\Pages;

use App\Domains\Payment\Models\FinancialAdjustment;
use App\Filament\Resources\FinancialAdjustmentResource;
use Filament\Infolists\Infolist;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;

class ViewFinancialAdjustment extends ViewRecord
{
    protected static string $resource = FinancialAdjustmentResource::class;

    public function getTitle(): string|Htmlable
    {
        /** @var FinancialAdjustment $record */
        $record = $this->getRecord();

        return "Financial Adjustment {$record->adjustment_reference}";
    }

    public function infolist(Infolist $infolist): Infolist
    {
        return FinancialAdjustmentResource::infolist($infolist);
    }
}
