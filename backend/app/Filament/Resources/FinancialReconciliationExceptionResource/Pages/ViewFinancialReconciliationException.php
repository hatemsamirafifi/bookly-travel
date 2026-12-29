<?php

namespace App\Filament\Resources\FinancialReconciliationExceptionResource\Pages;

use App\Domains\Payment\Models\FinancialReconciliationException;
use App\Filament\Resources\FinancialReconciliationExceptionResource;
use Filament\Infolists\Infolist;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;

class ViewFinancialReconciliationException extends ViewRecord
{
    protected static string $resource = FinancialReconciliationExceptionResource::class;

    public function getTitle(): string|Htmlable
    {
        /** @var FinancialReconciliationException $record */
        $record = $this->getRecord();

        return "Reconciliation Exception #{$record->id}";
    }

    public function infolist(Infolist $infolist): Infolist
    {
        return FinancialReconciliationExceptionResource::infolist($infolist);
    }
}
