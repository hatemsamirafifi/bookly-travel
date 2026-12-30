<?php

namespace App\Domains\Payment\Services;

use App\Domains\Payment\Data\CommissionBreakdown;
use App\Domains\Payment\Data\CommissionCalculationInput;
use App\Domains\Payment\Data\ProportionalRefundAllocation;
use App\Domains\Payment\Exceptions\UnsupportedCurrencyException;
use App\Domains\Payment\Models\BookingCommissionSnapshot;
use App\Domains\Payment\Models\CommissionRule;
use App\Domains\Payment\Support\CurrencyPrecision;
use InvalidArgumentException;

/**
 * Integer-exact commission and cumulative partial-refund arithmetic (Spec 028, F2).
 *
 * Strictly zero binary floating point: all arithmetic uses integer minor units,
 * integer basis points (0..10000), and BCMath half-up rounding.
 */
final class CommissionMathService
{
    private const BASIS_POINTS_MAX = 10000;

    public function __construct(
        private readonly ApplicationFeeCalculator $feeCalculator,
    ) {}

    public function calculateBreakdown(
        CommissionCalculationInput $input,
        int $rateBps,
        string $commissionBasePolicy = CommissionRule::BASE_GROSS_MINUS_SUPPLIER_DISCOUNT,
        string $partialRefundPolicy = CommissionRule::REFUND_PROPORTIONAL,
    ): CommissionBreakdown {
        $currency = CurrencyPrecision::normalize($input->currency);
        $exponent = CurrencyPrecision::minorUnitExponent($input->currency);
        if ($currency === null || $exponent === null) {
            throw new UnsupportedCurrencyException("Unsupported or invalid currency [{$input->currency}].");
        }

        if ($rateBps < 0 || $rateBps > self::BASIS_POINTS_MAX) {
            throw new InvalidArgumentException('Commission rate_bps must be between 0 and 10000.');
        }

        if (! in_array($commissionBasePolicy, CommissionRule::BASE_POLICIES, true)) {
            throw new InvalidArgumentException("Unsupported commission base policy [{$commissionBasePolicy}].");
        }

        if (! in_array($partialRefundPolicy, CommissionRule::PARTIAL_REFUND_POLICIES, true)) {
            throw new InvalidArgumentException("Unsupported partial refund policy [{$partialRefundPolicy}].");
        }

        if (
            $input->grossAmountMinor < 0
            || $input->supplierDiscountMinor < 0
            || $input->platformDiscountMinor < 0
            || $input->taxAmountMinor < 0
            || $input->stripeFeeMinor < 0
        ) {
            throw new InvalidArgumentException('Commission calculation amounts must be non-negative minor-unit integers.');
        }

        if ($input->supplierDiscountMinor + $input->taxAmountMinor > $input->grossAmountMinor) {
            throw new InvalidArgumentException('Supplier discount plus itemized tax cannot exceed gross amount.');
        }

        $commissionBaseMinor = match ($commissionBasePolicy) {
            CommissionRule::BASE_GROSS_MINUS_SUPPLIER_DISCOUNT => max(
                0,
                $input->grossAmountMinor - $input->supplierDiscountMinor - $input->taxAmountMinor,
            ),
            CommissionRule::BASE_GROSS_PRICE => $input->grossAmountMinor,
            CommissionRule::BASE_GROSS_MINUS_STRIPE_FEE => max(0, $input->grossAmountMinor - $input->stripeFeeMinor),
        };

        $rawCommission = $this->feeCalculator->calculateFromBasisPoints($commissionBaseMinor, $rateBps);
        $commissionAmountMinor = min($input->grossAmountMinor, $rawCommission);

        // Net supplier obligation respects itemized tax and supplier-funded discount.
        // Under OC-F-02, Bookly absorbs Stripe processor fees from its commission.
        $netSupplierObligationMinor = max(
            0,
            $input->grossAmountMinor - $input->supplierDiscountMinor - $input->taxAmountMinor - $commissionAmountMinor,
        );

        return new CommissionBreakdown(
            currency: $currency,
            minorUnitExponent: $exponent,
            grossAmountMinor: $input->grossAmountMinor,
            supplierDiscountMinor: $input->supplierDiscountMinor,
            platformDiscountMinor: $input->platformDiscountMinor,
            taxAmountMinor: $input->taxAmountMinor,
            commissionBaseMinor: $commissionBaseMinor,
            rateBps: $rateBps,
            commissionAmountMinor: $commissionAmountMinor,
            netSupplierObligationMinor: $netSupplierObligationMinor,
            commissionBasePolicy: $commissionBasePolicy,
            partialRefundPolicy: $partialRefundPolicy,
        );
    }

    /**
     * Cumulative rounding-safe partial refund commission reversal (Spec 028 §4, OC-F-03).
     *
     * Computing the cumulative target commission refund first eliminates multi-step
     * rounding drift and guarantees exact zero residual when cumulative refunded
     * principal equals grossAmountMinor.
     */
    public function calculatePartialRefundCommission(
        int $grossAmountMinor,
        int $originalCommissionMinor,
        int $priorRefundedPrincipalMinor,
        int $priorRefundedCommissionMinor,
        int $currentRefundPrincipalMinor,
        string $partialRefundPolicy = CommissionRule::REFUND_PROPORTIONAL,
    ): ProportionalRefundAllocation {
        if ($grossAmountMinor <= 0) {
            throw new InvalidArgumentException('Gross amount must be strictly positive.');
        }

        if ($originalCommissionMinor < 0 || $originalCommissionMinor > $grossAmountMinor) {
            throw new InvalidArgumentException('Original commission must be between 0 and gross amount.');
        }

        if ($currentRefundPrincipalMinor <= 0) {
            throw new InvalidArgumentException('Current refund principal must be strictly positive.');
        }

        if ($priorRefundedPrincipalMinor < 0) {
            throw new InvalidArgumentException('Prior refunded principal cannot be negative.');
        }

        if ($priorRefundedCommissionMinor < 0 || $priorRefundedCommissionMinor > $originalCommissionMinor) {
            throw new InvalidArgumentException('Prior refunded commission must be between 0 and original commission.');
        }

        if (! in_array($partialRefundPolicy, CommissionRule::PARTIAL_REFUND_POLICIES, true)) {
            throw new InvalidArgumentException("Unsupported partial refund policy [{$partialRefundPolicy}].");
        }

        $cumulativePrincipal = $priorRefundedPrincipalMinor + $currentRefundPrincipalMinor;
        if ($cumulativePrincipal > $grossAmountMinor) {
            throw new InvalidArgumentException('Cumulative refunded principal cannot exceed gross amount.');
        }

        $remainingCommissionBefore = $originalCommissionMinor - $priorRefundedCommissionMinor;

        $commissionReversal = match ($partialRefundPolicy) {
            CommissionRule::REFUND_PROPORTIONAL => $this->proportionalIncrementalReversal(
                $grossAmountMinor,
                $originalCommissionMinor,
                $cumulativePrincipal,
                $priorRefundedCommissionMinor,
                $remainingCommissionBefore,
            ),
            CommissionRule::REFUND_NON_REFUNDABLE_PARTIAL_ONLY => $cumulativePrincipal === $grossAmountMinor
                ? $remainingCommissionBefore
                : 0,
            CommissionRule::REFUND_STRICTLY_NON_REFUNDABLE => 0,
        };

        $cumulativeCommission = $priorRefundedCommissionMinor + $commissionReversal;
        $netSupplierDeduction = $currentRefundPrincipalMinor - $commissionReversal;
        $remainingCommissionAfter = $originalCommissionMinor - $cumulativeCommission;

        return new ProportionalRefundAllocation(
            refundPrincipalMinor: $currentRefundPrincipalMinor,
            cumulativeRefundPrincipalMinor: $cumulativePrincipal,
            commissionReversalMinor: $commissionReversal,
            cumulativeCommissionReversalMinor: $cumulativeCommission,
            netSupplierDeductionMinor: $netSupplierDeduction,
            remainingCommissionMinor: $remainingCommissionAfter,
        );
    }

    public function calculatePartialRefundFromSnapshot(
        BookingCommissionSnapshot $snapshot,
        int $priorRefundedPrincipalMinor,
        int $priorRefundedCommissionMinor,
        int $currentRefundPrincipalMinor,
    ): ProportionalRefundAllocation {
        return $this->calculatePartialRefundCommission(
            grossAmountMinor: (int) $snapshot->gross_amount_minor,
            originalCommissionMinor: (int) $snapshot->commission_amount_minor,
            priorRefundedPrincipalMinor: $priorRefundedPrincipalMinor,
            priorRefundedCommissionMinor: $priorRefundedCommissionMinor,
            currentRefundPrincipalMinor: $currentRefundPrincipalMinor,
            partialRefundPolicy: $snapshot->partial_refund_policy,
        );
    }

    private function proportionalIncrementalReversal(
        int $grossAmountMinor,
        int $originalCommissionMinor,
        int $cumulativePrincipalMinor,
        int $priorRefundedCommissionMinor,
        int $remainingCommissionBefore,
    ): int {
        if ($originalCommissionMinor === 0 || $remainingCommissionBefore === 0) {
            return 0;
        }

        if ($cumulativePrincipalMinor === $grossAmountMinor) {
            return $remainingCommissionBefore;
        }

        $gross = (string) $grossAmountMinor;
        $halfGross = bcdiv($gross, '2', 0);
        $numerator = bcadd(
            bcmul((string) $originalCommissionMinor, (string) $cumulativePrincipalMinor, 0),
            $halfGross,
            0,
        );
        $targetCumulative = (int) bcdiv($numerator, $gross, 0);
        $incremental = max(0, $targetCumulative - $priorRefundedCommissionMinor);

        return min($remainingCommissionBefore, $incremental);
    }
}
