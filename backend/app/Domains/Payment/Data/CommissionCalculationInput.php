<?php

namespace App\Domains\Payment\Data;

final readonly class CommissionCalculationInput
{
    public function __construct(
        public int $grossAmountMinor,
        public string $currency,
        public int $supplierDiscountMinor = 0,
        public int $platformDiscountMinor = 0,
        public int $taxAmountMinor = 0,
        public int $stripeFeeMinor = 0,
    ) {}
}
