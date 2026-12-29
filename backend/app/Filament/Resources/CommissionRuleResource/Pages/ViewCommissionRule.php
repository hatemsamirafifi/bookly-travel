<?php

namespace App\Filament\Resources\CommissionRuleResource\Pages;

use App\Domains\Payment\Models\CommissionRule;
use App\Filament\Resources\CommissionRuleResource;
use Filament\Infolists\Infolist;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;

class ViewCommissionRule extends ViewRecord
{
    protected static string $resource = CommissionRuleResource::class;

    public function getTitle(): string|Htmlable
    {
        /** @var CommissionRule $record */
        $record = $this->getRecord();

        return "Commission Rule {$record->rule_code} v{$record->version}";
    }

    public function infolist(Infolist $infolist): Infolist
    {
        return CommissionRuleResource::infolist($infolist);
    }
}
