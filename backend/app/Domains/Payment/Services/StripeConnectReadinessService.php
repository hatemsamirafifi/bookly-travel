<?php

namespace App\Domains\Payment\Services;

use App\Domains\Partner\Models\Partner;
use App\Domains\Partner\Models\PartnerStripeReadinessObservation;
use App\Domains\Payment\Actions\ResolveVerifiedChargePayment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Trustworthy Stripe Connect readiness observation writer and strictly
 * side-effect-free readiness read projection (B6-T05, D3, ADR 0026).
 */
final class StripeConnectReadinessService
{
    public function recordObservation(
        Partner $partner,
        string $stripeAccountId,
        bool $livemode,
        string $source,
        bool $chargesEnabled,
        bool $payoutsEnabled,
        bool $detailsSubmitted,
        bool $onboardingCompleted,
        ?CarbonImmutable $observedAt = null,
        ?string $sourceEventId = null,
        ?CarbonImmutable $sourceEventCreatedAt = null,
        ?int $sourceSequence = null,
    ): PartnerStripeReadinessObservation {
        $accountId = trim($stripeAccountId);
        if ($accountId === '') {
            throw new InvalidArgumentException('Stripe connected account ID must be non-empty.');
        }
        if (! in_array($source, PartnerStripeReadinessObservation::SOURCES, true)) {
            throw new InvalidArgumentException("Unsupported readiness observation source [{$source}].");
        }

        $normalizedEventId = null;
        if ($sourceEventId !== null) {
            $normalizedEventId = trim($sourceEventId);
            if ($normalizedEventId === '') {
                throw new InvalidArgumentException('Source event ID must be non-empty when provided.');
            }
        }
        if ($source === PartnerStripeReadinessObservation::SOURCE_STRIPE_WEBHOOK && $normalizedEventId === null) {
            throw new InvalidArgumentException('Webhook readiness observations require a non-empty source event ID.');
        }

        $effectiveObservedAt = ($source === PartnerStripeReadinessObservation::SOURCE_STRIPE_WEBHOOK && $sourceEventCreatedAt !== null)
            ? $sourceEventCreatedAt->utc()
            : ($observedAt ?? CarbonImmutable::now('UTC'))->utc();
        $normalizedEventCreatedAt = $sourceEventCreatedAt?->utc();

        return DB::transaction(function () use (
            $partner,
            $accountId,
            $livemode,
            $source,
            $chargesEnabled,
            $payoutsEnabled,
            $detailsSubmitted,
            $onboardingCompleted,
            $effectiveObservedAt,
            $normalizedEventId,
            $normalizedEventCreatedAt,
            $sourceSequence,
        ): PartnerStripeReadinessObservation {
            // Serialize concurrent observations for the same partner row.
            Partner::query()->whereKey($partner->id)->lockForUpdate()->firstOrFail();

            $existing = PartnerStripeReadinessObservation::query()
                ->where('partner_id', $partner->id)
                ->where('stripe_account_id', $accountId)
                ->where('livemode', $livemode)
                ->lockForUpdate()
                ->first();

            if ($existing === null) {
                return PartnerStripeReadinessObservation::create([
                    'partner_id' => $partner->id,
                    'stripe_account_id' => $accountId,
                    'livemode' => $livemode,
                    'observed_at' => $effectiveObservedAt,
                    'source' => $source,
                    'source_event_id' => $normalizedEventId,
                    'source_event_created_at' => $normalizedEventCreatedAt,
                    'source_sequence' => $sourceSequence,
                    'charges_enabled' => $chargesEnabled,
                    'payouts_enabled' => $payoutsEnabled,
                    'details_submitted' => $detailsSubmitted,
                    'onboarding_completed' => $onboardingCompleted,
                    'is_conflicting' => false,
                ]);
            }

            $sameFlags = $existing->charges_enabled === $chargesEnabled
                && $existing->payouts_enabled === $payoutsEnabled
                && $existing->details_submitted === $detailsSubmitted
                && $existing->onboarding_completed === $onboardingCompleted;

            // Exact same source event replay: idempotent no-op if flags match;
            // mark conflicting without advancing observed_at if flags differ.
            if ($normalizedEventId !== null && $existing->source_event_id === $normalizedEventId) {
                if (! $sameFlags && ! $existing->is_conflicting) {
                    $existing->forceFill(['is_conflicting' => true])->save();
                }

                return $existing;
            }

            // Explicit source sequence regression is stale — never overwrite.
            if ($existing->source_sequence !== null && $sourceSequence !== null && $sourceSequence < $existing->source_sequence) {
                return $existing;
            }

            $existingObservedAt = $existing->observed_at->utc();

            // Strictly older event/observation cannot overwrite newer facts or extend freshness.
            if ($effectiveObservedAt->lt($existingObservedAt)) {
                return $existing;
            }

            $hasHigherSequence = $existing->source_sequence !== null
                && $sourceSequence !== null
                && $sourceSequence > $existing->source_sequence;

            // Equal timestamp without a strictly higher sequence:
            // identical flags are an idempotent no-op; differing flags become conflicting.
            if ($effectiveObservedAt->equalTo($existingObservedAt) && ! $hasHigherSequence) {
                if (! $sameFlags && ! $existing->is_conflicting) {
                    $existing->forceFill(['is_conflicting' => true])->save();
                }

                return $existing;
            }

            // Strictly newer observation (even with unchanged flags) advances observed_at
            // and clears any prior conflict state.
            $existing->forceFill([
                'observed_at' => $effectiveObservedAt,
                'source' => $source,
                'source_event_id' => $normalizedEventId,
                'source_event_created_at' => $normalizedEventCreatedAt,
                'source_sequence' => $sourceSequence,
                'charges_enabled' => $chargesEnabled,
                'payouts_enabled' => $payoutsEnabled,
                'details_submitted' => $detailsSubmitted,
                'onboarding_completed' => $onboardingCompleted,
                'is_conflicting' => false,
            ])->save();

            return $existing;
        });
    }

    /**
     * Side-effect-free readiness projection (zero provider calls, zero DB writes).
     *
     * @return array<string, mixed>
     */
    public function readiness(Partner $partner, bool $canInitiateOnboarding, ?CarbonImmutable $nowUtc = null): array
    {
        $now = ($nowUtc ?? CarbonImmutable::now('UTC'))->utc();
        $accountId = is_string($partner->stripe_account_id) ? trim($partner->stripe_account_id) : '';
        $onboarding = [
            'allowed' => $canInitiateOnboarding,
            'endpoint' => '/api/partner/stripe/onboard',
        ];

        $nullCapabilities = [
            'charges_enabled' => null,
            'payouts_enabled' => null,
            'details_submitted' => null,
            'onboarding_completed' => null,
        ];

        if ($accountId === '') {
            return [
                'data' => [
                    'state' => PartnerStripeReadinessObservation::STATE_MISSING,
                    'observed_at' => null,
                    'is_stale' => false,
                    'freshness_window_hours' => PartnerStripeReadinessObservation::FRESHNESS_HOURS,
                    'capabilities' => $nullCapabilities,
                    'onboarding_action' => $onboarding,
                ],
            ];
        }

        $livemode = ResolveVerifiedChargePayment::configuredLivemode();
        $observation = PartnerStripeReadinessObservation::query()
            ->where('partner_id', $partner->id)
            ->where('stripe_account_id', $accountId)
            ->where('livemode', $livemode)
            ->first();

        if ($observation === null || $observation->is_conflicting) {
            return [
                'data' => [
                    'state' => PartnerStripeReadinessObservation::STATE_UNKNOWN,
                    'observed_at' => $observation?->observed_at->utc()->toIso8601String(),
                    'is_stale' => false,
                    'freshness_window_hours' => PartnerStripeReadinessObservation::FRESHNESS_HOURS,
                    'capabilities' => $nullCapabilities,
                    'onboarding_action' => $onboarding,
                ],
            ];
        }

        $observedAt = $observation->observed_at->utc();
        $staleThreshold = $observedAt->addHours(PartnerStripeReadinessObservation::FRESHNESS_HOURS);
        if ($now->greaterThanOrEqualTo($staleThreshold)) {
            return [
                'data' => [
                    'state' => PartnerStripeReadinessObservation::STATE_STALE,
                    'observed_at' => $observedAt->toIso8601String(),
                    'is_stale' => true,
                    'freshness_window_hours' => PartnerStripeReadinessObservation::FRESHNESS_HOURS,
                    'capabilities' => $nullCapabilities,
                    'onboarding_action' => $onboarding,
                ],
            ];
        }

        $ready = $observation->charges_enabled
            && $observation->payouts_enabled
            && $observation->details_submitted
            && $observation->onboarding_completed;

        return [
            'data' => [
                'state' => $ready
                    ? PartnerStripeReadinessObservation::STATE_READY
                    : PartnerStripeReadinessObservation::STATE_RESTRICTED,
                'observed_at' => $observedAt->toIso8601String(),
                'is_stale' => false,
                'freshness_window_hours' => PartnerStripeReadinessObservation::FRESHNESS_HOURS,
                'capabilities' => [
                    'charges_enabled' => $observation->charges_enabled,
                    'payouts_enabled' => $observation->payouts_enabled,
                    'details_submitted' => $observation->details_submitted,
                    'onboarding_completed' => $observation->onboarding_completed,
                ],
                'onboarding_action' => $onboarding,
            ],
        ];
    }
}
