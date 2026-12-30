<?php

namespace App\Domains\Payment\Data;

final readonly class ProportionalRefundAllocation
{
    public function __construct(
        public int $refundPrincipalMinor,
        public int $cumulativeRefundPrincipalMinor,
        public int $commissionReversalMinor,
        public int $cumulativeCommissionReversalMinor,
        public int $netSupplierDeductionMinor,
        public int $remainingCommissionMinor,
    ) {}
}
