<?php

namespace App\Domains\Payment\Data;

use App\Domains\Payment\Models\CommissionRule;
use App\Domains\Payment\Models\PartnerPerformanceTier;

final readonly class ResolvedCommissionRule
{
    public function __construct(
        public ?CommissionRule $commissionRule,
        public string $ruleCode,
        public int $ruleVersion,
        public string $ruleScope,
        public int $rateBps,
        public string $commissionBasePolicy,
        public string $partialRefundPolicy,
        public ?PartnerPerformanceTier $performanceTier = null,
    ) {}
}
