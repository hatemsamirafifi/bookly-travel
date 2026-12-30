<?php

namespace App\Filament\Resources\StripeSettlementObjectResource\Pages;

use App\Domains\Payment\Models\StripeSettlementObject;
use App\Filament\Resources\StripeSettlementObjectResource;
use Filament\Infolists\Infolist;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;

class ViewStripeSettlementObject extends ViewRecord
{
    protected static string $resource = StripeSettlementObjectResource::class;

    public function getTitle(): string|Htmlable
    {
        /** @var StripeSettlementObject $record */
        $record = $this->getRecord();

        return 'Settlement Object ' . StripeSettlementObjectResource::objectTypeLabel($record->object_type) . " {$record->provider_id}";
    }

    public function infolist(Infolist $infolist): Infolist
    {
        return StripeSettlementObjectResource::infolist($infolist);
    }
}
