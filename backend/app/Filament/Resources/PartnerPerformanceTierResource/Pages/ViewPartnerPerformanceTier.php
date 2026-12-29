<?php

namespace App\Filament\Resources\PartnerPerformanceTierResource\Pages;

use App\Domains\Payment\Models\PartnerPerformanceTier;
use App\Filament\Resources\PartnerPerformanceTierResource;
use Filament\Infolists\Infolist;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;

class ViewPartnerPerformanceTier extends ViewRecord
{
    protected static string $resource = PartnerPerformanceTierResource::class;

    public function getTitle(): string|Htmlable
    {
        /** @var PartnerPerformanceTier $record */
        $record = $this->getRecord();

        return "Performance Tier {$record->tier_code}";
    }

    public function infolist(Infolist $infolist): Infolist
    {
        return PartnerPerformanceTierResource::infolist($infolist);
    }
}
