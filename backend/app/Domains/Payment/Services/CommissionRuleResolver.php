<?php

namespace App\Domains\Payment\Services;

use App\Domains\Payment\Data\ResolvedCommissionRule;
use App\Domains\Payment\Exceptions\CommissionRuleOverlapException;
use App\Domains\Payment\Models\CommissionRule;
use App\Domains\Payment\Models\PartnerPerformanceTier;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Deterministic UTC commission rule resolver (Spec 028, F2).
 *
 * Precedence (strictly descending):
 *   1. product_override   (matching tour_id)
 *   2. supplier_override  (matching partner_id)
 *   3. performance_tier   (matching partner's active prospective tier_code)
 *   4. platform_default   (global active fallback, or OC-F-01 1500 bps config)
 *
 * SCOPE-08: Must never be read by search, discovery, or organic ranking paths.
 */
final class CommissionRuleResolver
{
    public const DEFAULT_RATE_BPS = 1500;

    public const FALLBACK_RULE_CODE = 'PLATFORM_DEFAULT_FALLBACK';

    public function __construct(
        private readonly ApplicationFeeCalculator $feeCalculator,
    ) {}

    public function resolve(int $partnerId, int $tourId, ?CarbonInterface $at = null): ResolvedCommissionRule
    {
        $atUtc = ($at !== null ? CarbonImmutable::instance($at) : CarbonImmutable::now('UTC'))->utc();

        // 1. product_override (highest precedence)
        $productRule = $this->resolveUniqueActiveRule(
            CommissionRule::SCOPE_PRODUCT_OVERRIDE,
            $atUtc,
            tourId: $tourId,
        );
        if ($productRule !== null) {
            return $this->fromModel($productRule);
        }

        // 2. supplier_override
        $supplierRule = $this->resolveUniqueActiveRule(
            CommissionRule::SCOPE_SUPPLIER_OVERRIDE,
            $atUtc,
            partnerId: $partnerId,
        );
        if ($supplierRule !== null) {
            return $this->fromModel($supplierRule);
        }

        // 3. performance_tier (prospective tier active at $atUtc)
        $activeTier = $this->resolveUniqueActiveTier($partnerId, $atUtc);
        if ($activeTier !== null) {
            $tierRule = $this->resolveUniqueActiveRule(
                CommissionRule::SCOPE_PERFORMANCE_TIER,
                $atUtc,
                tierCode: $activeTier->tier_code,
            );
            if ($tierRule !== null) {
                return $this->fromModel($tierRule, $activeTier);
            }
        }

        // 4. platform_default
        $defaultRule = $this->resolveUniqueActiveRule(
            CommissionRule::SCOPE_PLATFORM_DEFAULT,
            $atUtc,
        );
        if ($defaultRule !== null) {
            return $this->fromModel($defaultRule);
        }

        // Safe OC-F-01 / OC-F-02 / OC-F-03 fallback when no DB default rule is seeded yet.
        return new ResolvedCommissionRule(
            commissionRule: null,
            ruleCode: self::FALLBACK_RULE_CODE,
            ruleVersion: 1,
            ruleScope: CommissionRule::SCOPE_PLATFORM_DEFAULT,
            rateBps: $this->defaultFallbackRateBps(),
            commissionBasePolicy: CommissionRule::BASE_GROSS_MINUS_SUPPLIER_DISCOUNT,
            partialRefundPolicy: CommissionRule::REFUND_PROPORTIONAL,
        );
    }

    public function defaultFallbackRateBps(): int
    {
        $configured = config('services.stripe.platform_commission_percent');
        if (is_string($configured) && trim($configured) !== '') {
            return $this->feeCalculator->percentageToBasisPoints($configured);
        }

        return self::DEFAULT_RATE_BPS;
    }

    private function resolveUniqueActiveRule(
        string $scopeType,
        CarbonImmutable $atUtc,
        ?int $partnerId = null,
        ?int $tourId = null,
        ?string $tierCode = null,
    ): ?CommissionRule {
        $query = CommissionRule::query()
            ->where('status', CommissionRule::STATUS_ACTIVE)
            ->where('scope_type', $scopeType)
            ->where('effective_from', '<=', $atUtc)
            ->where(function ($window) use ($atUtc): void {
                $window->whereNull('effective_until')
                    ->orWhere('effective_until', '>', $atUtc);
            });

        if ($partnerId !== null) {
            $query->where('partner_id', $partnerId);
        }

        if ($tourId !== null) {
            $query->where('tour_id', $tourId);
        }

        if ($tierCode !== null) {
            $query->where('tier_code', $tierCode);
        }

        $matches = $query->orderByDesc('version')->orderByDesc('id')->limit(2)->get();

        if ($matches->count() > 1) {
            throw new CommissionRuleOverlapException(
                "Multiple active [{$scopeType}] commission rules overlap at {$atUtc->toIso8601String()}.",
            );
        }

        return $matches->first();
    }

    private function resolveUniqueActiveTier(int $partnerId, CarbonImmutable $atUtc): ?PartnerPerformanceTier
    {
        $matches = PartnerPerformanceTier::query()
            ->where('status', PartnerPerformanceTier::STATUS_ACTIVE)
            ->where('partner_id', $partnerId)
            ->where('effective_from', '<=', $atUtc)
            ->where(function ($window) use ($atUtc): void {
                $window->whereNull('effective_until')
                    ->orWhere('effective_until', '>', $atUtc);
            })
            ->orderByDesc('id')
            ->limit(2)
            ->get();

        if ($matches->count() > 1) {
            throw new CommissionRuleOverlapException(
                "Multiple active performance tiers overlap for partner [{$partnerId}] at {$atUtc->toIso8601String()}.",
            );
        }

        return $matches->first();
    }

    private function fromModel(CommissionRule $rule, ?PartnerPerformanceTier $tier = null): ResolvedCommissionRule
    {
        return new ResolvedCommissionRule(
            commissionRule: $rule,
            ruleCode: $rule->rule_code,
            ruleVersion: (int) $rule->version,
            ruleScope: $rule->scope_type,
            rateBps: (int) $rule->rate_bps,
            commissionBasePolicy: $rule->commission_base_policy,
            partialRefundPolicy: $rule->partial_refund_policy,
            performanceTier: $tier,
        );
    }
}
