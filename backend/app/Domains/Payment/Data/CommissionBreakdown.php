<?php

namespace App\Domains\Payment\Data;

final readonly class CommissionBreakdown
{
    public function __construct(
        public string $currency,
        public int $minorUnitExponent,
        public int $grossAmountMinor,
        public int $supplierDiscountMinor,
        public int $platformDiscountMinor,
        public int $taxAmountMinor,
        public int $commissionBaseMinor,
        public int $rateBps,
        public int $commissionAmountMinor,
        public int $netSupplierObligationMinor,
        public string $commissionBasePolicy,
        public string $partialRefundPolicy,
    ) {}
}
