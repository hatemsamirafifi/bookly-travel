<?php

namespace App\Domains\Payment\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Partner\Models\Partner;
use App\Domains\Payment\Data\CommissionCalculationInput;
use App\Domains\Payment\Models\BookingCommissionSnapshot;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Immutable 1:1 booking-time commission snapshot writer (Spec 028, F2).
 *
 * Idempotent per booking: never overwrites an existing snapshot. Protected at
 * both Eloquent layer and PostgreSQL trigger (`trg_bcs_append_only`, SQLSTATE 55000).
 */
final class BookingCommissionSnapshotService
{
    public function __construct(
        private readonly CommissionRuleResolver $resolver,
        private readonly CommissionMathService $math,
    ) {}

    public function captureForBooking(
        Booking $booking,
        ?Partner $partner = null,
        ?CarbonInterface $at = null,
        int $supplierDiscountMinor = 0,
        int $platformDiscountMinor = 0,
        int $taxAmountMinor = 0,
    ): BookingCommissionSnapshot {
        $atUtc = ($at !== null ? CarbonImmutable::instance($at) : CarbonImmutable::now('UTC'))->utc();

        return DB::transaction(function () use (
            $booking,
            $partner,
            $atUtc,
            $supplierDiscountMinor,
            $platformDiscountMinor,
            $taxAmountMinor,
        ): BookingCommissionSnapshot {
            $existing = BookingCommissionSnapshot::query()
                ->where('booking_id', $booking->id)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                $this->assertSnapshotMatches(
                    $existing,
                    $booking,
                    $supplierDiscountMinor,
                    $platformDiscountMinor,
                    $taxAmountMinor,
                );

                return $existing;
            }

            $resolvedPartner = $this->resolvePartner($booking, $partner);
            $resolvedRule = $this->resolver->resolve($resolvedPartner->id, (int) $booking->tour_id, $atUtc);

            if ($resolvedRule->commissionRule === null) {
                throw new RuntimeException('No active persisted commission rule exists for booking snapshot.');
            }

            $breakdown = $this->math->calculateBreakdown(
                new CommissionCalculationInput(
                    grossAmountMinor: (int) $booking->total_price,
                    currency: (string) $booking->currency,
                    supplierDiscountMinor: $supplierDiscountMinor,
                    platformDiscountMinor: $platformDiscountMinor,
                    taxAmountMinor: $taxAmountMinor,
                ),
                rateBps: $resolvedRule->rateBps,
                commissionBasePolicy: $resolvedRule->commissionBasePolicy,
                partialRefundPolicy: $resolvedRule->partialRefundPolicy,
            );

            $destinationAccountId = ($resolvedPartner->stripe_charges_enabled && ! empty($resolvedPartner->stripe_account_id))
                ? (string) $resolvedPartner->stripe_account_id
                : null;
            $settlementChannel = $destinationAccountId !== null
                ? BookingCommissionSnapshot::CHANNEL_STRIPE_DESTINATION_CHARGE
                : BookingCommissionSnapshot::CHANNEL_PLATFORM_HELD_UNTRANSFERRED;

            try {
                return BookingCommissionSnapshot::create([
                    'booking_id' => $booking->id,
                    'partner_id' => $resolvedPartner->id,
                    'tour_id' => $booking->tour_id,
                    'commission_rule_id' => $resolvedRule->commissionRule->id,
                    'rule_code' => $resolvedRule->ruleCode,
                    'rule_version' => $resolvedRule->ruleVersion,
                    'rule_scope' => $resolvedRule->ruleScope,
                    'rate_bps' => $resolvedRule->rateBps,
                    'commission_base_policy' => $breakdown->commissionBasePolicy,
                    'partial_refund_policy' => $breakdown->partialRefundPolicy,
                    'settlement_channel' => $settlementChannel,
                    'destination_account_id' => $destinationAccountId,
                    'currency' => $breakdown->currency,
                    'minor_unit_exponent' => $breakdown->minorUnitExponent,
                    'gross_amount_minor' => $breakdown->grossAmountMinor,
                    'supplier_discount_minor' => $breakdown->supplierDiscountMinor,
                    'platform_discount_minor' => $breakdown->platformDiscountMinor,
                    'tax_amount_minor' => $breakdown->taxAmountMinor,
                    'commission_base_minor' => $breakdown->commissionBaseMinor,
                    'commission_amount_minor' => $breakdown->commissionAmountMinor,
                    'net_supplier_obligation_minor' => $breakdown->netSupplierObligationMinor,
                    'calculated_at' => $atUtc,
                ]);
            } catch (QueryException $e) {
                $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
                if ($sqlState === '23505') {
                    $concurrent = BookingCommissionSnapshot::query()
                        ->where('booking_id', $booking->id)
                        ->firstOrFail();

                    $this->assertSnapshotMatches(
                        $concurrent,
                        $booking,
                        $supplierDiscountMinor,
                        $platformDiscountMinor,
                        $taxAmountMinor,
                    );

                    return $concurrent;
                }

                throw $e;
            }
        });
    }

    /**
     * Backward-compatible hook for CreatePaymentIntentAction:
     * returns an existing snapshot or captures a new one when a persisted
     * commission rule applies; returns null before Phase F rules are seeded.
     */
    public function captureIfRuleExists(
        Booking $booking,
        ?Partner $partner = null,
        ?CarbonInterface $at = null,
    ): ?BookingCommissionSnapshot {
        $existing = BookingCommissionSnapshot::query()
            ->where('booking_id', $booking->id)
            ->first();

        if ($existing !== null) {
            $this->assertSnapshotMatches($existing, $booking, 0, 0, 0);

            return $existing;
        }

        $resolvedPartner = $this->resolvePartner($booking, $partner);
        $resolvedRule = $this->resolver->resolve($resolvedPartner->id, (int) $booking->tour_id, $at);

        if ($resolvedRule->commissionRule === null) {
            return null;
        }

        return $this->captureForBooking($booking, $resolvedPartner, $at);
    }

    private function resolvePartner(Booking $booking, ?Partner $partner): Partner
    {
        if ($partner !== null) {
            return $partner;
        }

        $booking->loadMissing('tour.partnerRecord');
        $resolved = $booking->tour?->partnerRecord;
        if ($booking->accepted_partner_id !== null && $resolved?->id !== $booking->accepted_partner_id) {
            $resolved = Partner::query()->find($booking->accepted_partner_id);
        }

        if ($resolved === null) {
            throw new RuntimeException("Unable to resolve partner for booking [{$booking->id}].");
        }

        return $resolved;
    }

    private function assertSnapshotMatches(
        BookingCommissionSnapshot $existing,
        Booking $booking,
        int $supplierDiscountMinor,
        int $platformDiscountMinor,
        int $taxAmountMinor,
    ): void {
        if (
            (int) $existing->gross_amount_minor !== (int) $booking->total_price
            || strtoupper($existing->currency) !== strtoupper((string) $booking->currency)
            || (int) $existing->supplier_discount_minor !== $supplierDiscountMinor
            || (int) $existing->platform_discount_minor !== $platformDiscountMinor
            || (int) $existing->tax_amount_minor !== $taxAmountMinor
        ) {
            throw new ConflictHttpException(
                "Booking [{$booking->id}] already has an immutable commission snapshot with different monetary terms.",
            );
        }
    }
}
