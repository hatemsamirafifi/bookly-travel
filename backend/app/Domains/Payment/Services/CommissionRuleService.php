<?php

namespace App\Domains\Payment\Services;

use App\Domains\Payment\Exceptions\CommissionRuleImmutableException;
use App\Domains\Payment\Exceptions\CommissionRuleOverlapException;
use App\Domains\Payment\Models\CommissionRule;
use App\Domains\Payment\Models\PartnerPerformanceTier;
use App\Domains\Payment\Support\FinanceAuditActions;
use App\Domains\Payment\Support\FinanceAuditWriter;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Audited lifecycle service for F2 commission rules and prospective
 * performance tiers (Spec 028).
 *
 * Enforces scope consistency, integer basis points, half-open UTC intervals,
 * overlap rejection (application advisory lock + PostgreSQL EXCLUDE USING gist
 * SQLSTATE 23P01), and fail-closed governance audit logging.
 */
final class CommissionRuleService
{
    public function __construct(
        private readonly FinanceAuditWriter $auditWriter,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function createRule(User $actor, array $data, bool $activate = false): CommissionRule
    {
        $ruleCode = trim((string) ($data['rule_code'] ?? ''));
        if ($ruleCode === '' || strlen($ruleCode) > 64) {
            throw new InvalidArgumentException('rule_code must be a non-empty string up to 64 characters.');
        }

        $scopeType = (string) ($data['scope_type'] ?? '');
        $partnerId = isset($data['partner_id']) ? (int) $data['partner_id'] : null;
        $tourId = isset($data['tour_id']) ? (int) $data['tour_id'] : null;
        $tierCode = isset($data['tier_code']) && trim((string) $data['tier_code']) !== ''
            ? trim((string) $data['tier_code'])
            : null;
        $this->assertScopeConsistency($scopeType, $partnerId, $tourId, $tierCode);

        $rateBps = (int) ($data['rate_bps'] ?? -1);
        if ($rateBps < 0 || $rateBps > 10000) {
            throw new InvalidArgumentException('rate_bps must be between 0 and 10000.');
        }

        $basePolicy = (string) ($data['commission_base_policy'] ?? CommissionRule::BASE_GROSS_MINUS_SUPPLIER_DISCOUNT);
        if (! in_array($basePolicy, CommissionRule::BASE_POLICIES, true)) {
            throw new InvalidArgumentException("Unsupported commission_base_policy [{$basePolicy}].");
        }

        $refundPolicy = (string) ($data['partial_refund_policy'] ?? CommissionRule::REFUND_PROPORTIONAL);
        if (! in_array($refundPolicy, CommissionRule::PARTIAL_REFUND_POLICIES, true)) {
            throw new InvalidArgumentException("Unsupported partial_refund_policy [{$refundPolicy}].");
        }

        $reason = trim((string) ($data['reason'] ?? ''));
        if ($reason === '' || strlen($reason) > 500) {
            throw new InvalidArgumentException('reason must be a non-empty string up to 500 characters.');
        }

        $effectiveFrom = $this->toUtc($data['effective_from'] ?? null, 'effective_from');
        $effectiveUntil = isset($data['effective_until'])
            ? $this->toUtc($data['effective_until'], 'effective_until')
            : null;

        if ($effectiveUntil !== null && $effectiveUntil->lessThanOrEqualTo($effectiveFrom)) {
            throw new InvalidArgumentException('effective_until must be strictly after effective_from.');
        }

        $version = isset($data['version'])
            ? (int) $data['version']
            : ((int) CommissionRule::query()->where('rule_code', $ruleCode)->max('version')) + 1;

        if ($version < 1) {
            throw new InvalidArgumentException('version must be >= 1.');
        }

        return $this->auditWriter->withAuditedMutation(
            function () use (
                $actor,
                $ruleCode,
                $version,
                $scopeType,
                $partnerId,
                $tourId,
                $tierCode,
                $rateBps,
                $basePolicy,
                $refundPolicy,
                $activate,
                $effectiveFrom,
                $effectiveUntil,
                $reason,
            ): CommissionRule {
                if ($activate) {
                    $this->acquireRuleScopeLock($scopeType, $partnerId, $tourId, $tierCode);
                    $this->assertNoActiveRuleOverlap($scopeType, $partnerId, $tourId, $tierCode, $effectiveFrom, $effectiveUntil);
                }

                try {
                    return CommissionRule::create([
                        'rule_code' => $ruleCode,
                        'version' => $version,
                        'scope_type' => $scopeType,
                        'partner_id' => $partnerId,
                        'tour_id' => $tourId,
                        'tier_code' => $tierCode,
                        'rate_bps' => $rateBps,
                        'commission_base_policy' => $basePolicy,
                        'partial_refund_policy' => $refundPolicy,
                        'status' => $activate ? CommissionRule::STATUS_ACTIVE : CommissionRule::STATUS_DRAFT,
                        'effective_from' => $effectiveFrom,
                        'effective_until' => $effectiveUntil,
                        'reason' => $reason,
                        'created_by_user_id' => $actor->id,
                        'approved_by_user_id' => $activate ? $actor->id : null,
                        'approved_at' => $activate ? CarbonImmutable::now('UTC') : null,
                    ]);
                } catch (QueryException $e) {
                    if ($this->sqlState($e) === '23P01') {
                        throw new CommissionRuleOverlapException(previous: $e);
                    }

                    throw $e;
                }
            },
            fn (CommissionRule $rule) => $this->auditWriter->recordForActor(
                actor: $actor,
                action: $activate
                    ? FinanceAuditActions::COMMISSION_RULE_ACTIVATED
                    : FinanceAuditActions::COMMISSION_RULE_CREATED,
                target: $rule,
                before: null,
                after: $this->auditWriter->ruleSnapshot($rule),
                metadata: ['reason' => $reason],
            ),
        );
    }

    public function activateRule(User $actor, CommissionRule $rule): CommissionRule
    {
        if (! in_array($rule->status, [CommissionRule::STATUS_DRAFT, CommissionRule::STATUS_PENDING_APPROVAL], true)) {
            throw new CommissionRuleImmutableException("Rule [{$rule->rule_code}:v{$rule->version}] cannot be activated from status [{$rule->status}].");
        }

        $before = $this->auditWriter->ruleSnapshot($rule);

        return $this->auditWriter->withAuditedMutation(
            function () use ($actor, $rule): CommissionRule {
                $locked = CommissionRule::query()->whereKey($rule->id)->lockForUpdate()->firstOrFail();
                if (! in_array($locked->status, [CommissionRule::STATUS_DRAFT, CommissionRule::STATUS_PENDING_APPROVAL], true)) {
                    throw new CommissionRuleImmutableException("Rule [{$locked->rule_code}:v{$locked->version}] cannot be activated from status [{$locked->status}].");
                }

                $this->acquireRuleScopeLock(
                    $locked->scope_type,
                    $locked->partner_id,
                    $locked->tour_id,
                    $locked->tier_code,
                );
                $this->assertNoActiveRuleOverlap(
                    $locked->scope_type,
                    $locked->partner_id,
                    $locked->tour_id,
                    $locked->tier_code,
                    CarbonImmutable::instance($locked->effective_from)->utc(),
                    $locked->effective_until !== null ? CarbonImmutable::instance($locked->effective_until)->utc() : null,
                    excludeRuleId: (int) $locked->id,
                );

                try {
                    $locked->status = CommissionRule::STATUS_ACTIVE;
                    $locked->approved_by_user_id = $actor->id;
                    $locked->approved_at = Carbon::now('UTC');
                    $locked->save();
                } catch (QueryException $e) {
                    if ($this->sqlState($e) === '23P01') {
                        throw new CommissionRuleOverlapException(previous: $e);
                    }

                    throw $e;
                }

                return $locked;
            },
            fn (CommissionRule $updated) => $this->auditWriter->recordForActor(
                actor: $actor,
                action: FinanceAuditActions::COMMISSION_RULE_ACTIVATED,
                target: $updated,
                before: $before,
                after: $this->auditWriter->ruleSnapshot($updated),
            ),
        );
    }

    public function supersedeRule(User $actor, CommissionRule $rule, string $reason): CommissionRule
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException('A non-empty reason is required to supersede a commission rule.');
        }

        if ($rule->status !== CommissionRule::STATUS_ACTIVE) {
            throw new CommissionRuleImmutableException("Only active rules can be superseded; current status is [{$rule->status}].");
        }

        $before = $this->auditWriter->ruleSnapshot($rule);

        return $this->auditWriter->withAuditedMutation(
            function () use ($rule): CommissionRule {
                $locked = CommissionRule::query()->whereKey($rule->id)->lockForUpdate()->firstOrFail();
                if ($locked->status !== CommissionRule::STATUS_ACTIVE) {
                    throw new CommissionRuleImmutableException("Only active rules can be superseded; current status is [{$locked->status}].");
                }

                $locked->status = CommissionRule::STATUS_SUPERSEDED;
                $locked->save();

                return $locked;
            },
            fn (CommissionRule $updated) => $this->auditWriter->recordForActor(
                actor: $actor,
                action: FinanceAuditActions::COMMISSION_RULE_SUPERSEDED,
                target: $updated,
                before: $before,
                after: $this->auditWriter->ruleSnapshot($updated),
                metadata: ['reason' => $reason],
            ),
        );
    }

    /**
     * @param  array<string, mixed>  $metricsSnapshot
     */
    public function assignPerformanceTier(
        User $actor,
        int $partnerId,
        string $tierCode,
        CarbonInterface $evaluationPeriodStart,
        CarbonInterface $evaluationPeriodEnd,
        array $metricsSnapshot,
        CarbonInterface $effectiveFrom,
        ?CarbonInterface $effectiveUntil = null,
        ?string $notes = null,
    ): PartnerPerformanceTier {
        $tierCode = trim($tierCode);
        if ($tierCode === '' || strlen($tierCode) > 32) {
            throw new InvalidArgumentException('tier_code must be a non-empty string up to 32 characters.');
        }

        $evalStartUtc = CarbonImmutable::instance($evaluationPeriodStart)->utc();
        $evalEndUtc = CarbonImmutable::instance($evaluationPeriodEnd)->utc();
        $effectiveFromUtc = CarbonImmutable::instance($effectiveFrom)->utc();
        $effectiveUntilUtc = $effectiveUntil !== null ? CarbonImmutable::instance($effectiveUntil)->utc() : null;

        if ($evalEndUtc->lessThanOrEqualTo($evalStartUtc)) {
            throw new InvalidArgumentException('evaluation_period_end must be strictly after evaluation_period_start.');
        }

        if ($effectiveFromUtc->lessThan($evalEndUtc)) {
            throw new InvalidArgumentException('Performance tiers are prospective-only: effective_from must be >= evaluation_period_end.');
        }

        if ($effectiveUntilUtc !== null && $effectiveUntilUtc->lessThanOrEqualTo($effectiveFromUtc)) {
            throw new InvalidArgumentException('effective_until must be strictly after effective_from.');
        }

        return $this->auditWriter->withAuditedMutation(
            function () use (
                $actor,
                $partnerId,
                $tierCode,
                $evalStartUtc,
                $evalEndUtc,
                $metricsSnapshot,
                $effectiveFromUtc,
                $effectiveUntilUtc,
                $notes,
            ): PartnerPerformanceTier {
                $this->acquireAdvisoryLock("ppt:{$partnerId}");

                $overlap = PartnerPerformanceTier::query()
                    ->where('partner_id', $partnerId)
                    ->where('status', PartnerPerformanceTier::STATUS_ACTIVE)
                    ->where(function ($q) use ($effectiveFromUtc): void {
                        $q->whereNull('effective_until')
                            ->orWhere('effective_until', '>', $effectiveFromUtc);
                    })
                    ->when($effectiveUntilUtc !== null, fn ($q) => $q->where('effective_from', '<', $effectiveUntilUtc))
                    ->exists();

                if ($overlap) {
                    throw new CommissionRuleOverlapException("Active performance tier overlaps existing window for partner [{$partnerId}].");
                }

                try {
                    return PartnerPerformanceTier::create([
                        'partner_id' => $partnerId,
                        'tier_code' => $tierCode,
                        'evaluation_period_start' => $evalStartUtc,
                        'evaluation_period_end' => $evalEndUtc,
                        'metrics_snapshot' => $metricsSnapshot,
                        'effective_from' => $effectiveFromUtc,
                        'effective_until' => $effectiveUntilUtc,
                        'status' => PartnerPerformanceTier::STATUS_ACTIVE,
                        'evaluated_by_user_id' => $actor->id,
                        'notes' => $notes,
                    ]);
                } catch (QueryException $e) {
                    if ($this->sqlState($e) === '23P01') {
                        throw new CommissionRuleOverlapException('Active performance tier overlaps existing window.', $e);
                    }

                    throw $e;
                }
            },
            fn (PartnerPerformanceTier $tier) => $this->auditWriter->recordForActor(
                actor: $actor,
                action: FinanceAuditActions::PERFORMANCE_TIER_EVALUATED,
                target: $tier,
                before: null,
                after: $this->auditWriter->tierSnapshot($tier),
                metadata: $notes !== null ? ['notes' => $notes] : [],
            ),
        );
    }

    public function revokePerformanceTier(User $actor, PartnerPerformanceTier $tier, string $reason): PartnerPerformanceTier
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException('A non-empty reason is required to revoke a performance tier.');
        }

        if ($tier->status !== PartnerPerformanceTier::STATUS_ACTIVE) {
            throw new CommissionRuleImmutableException("Only active performance tiers can be revoked; current status is [{$tier->status}].");
        }

        $before = $this->auditWriter->tierSnapshot($tier);

        return $this->auditWriter->withAuditedMutation(
            function () use ($tier): PartnerPerformanceTier {
                $locked = PartnerPerformanceTier::query()->whereKey($tier->id)->lockForUpdate()->firstOrFail();
                if ($locked->status !== PartnerPerformanceTier::STATUS_ACTIVE) {
                    throw new CommissionRuleImmutableException("Only active performance tiers can be revoked; current status is [{$locked->status}].");
                }

                $locked->status = PartnerPerformanceTier::STATUS_REVOKED;
                $locked->save();

                return $locked;
            },
            fn (PartnerPerformanceTier $updated) => $this->auditWriter->recordForActor(
                actor: $actor,
                action: FinanceAuditActions::PERFORMANCE_TIER_REVOKED,
                target: $updated,
                before: $before,
                after: $this->auditWriter->tierSnapshot($updated),
                metadata: ['reason' => $reason],
            ),
        );
    }

    public function rejectRule(User $actor, CommissionRule $rule, string $reason): CommissionRule
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException('A non-empty reason is required to reject a commission rule.');
        }

        if (! in_array($rule->status, [CommissionRule::STATUS_DRAFT, CommissionRule::STATUS_PENDING_APPROVAL], true)) {
            throw new CommissionRuleImmutableException("Only draft or pending rules can be rejected; current status is [{$rule->status}].");
        }

        $before = $this->auditWriter->ruleSnapshot($rule);

        return $this->auditWriter->withAuditedMutation(
            function () use ($rule): CommissionRule {
                $locked = CommissionRule::query()->whereKey($rule->id)->lockForUpdate()->firstOrFail();
                if (! in_array($locked->status, [CommissionRule::STATUS_DRAFT, CommissionRule::STATUS_PENDING_APPROVAL], true)) {
                    throw new CommissionRuleImmutableException("Only draft or pending rules can be rejected; current status is [{$locked->status}].");
                }

                $locked->status = CommissionRule::STATUS_REJECTED;
                $locked->save();

                return $locked;
            },
            fn (CommissionRule $updated) => $this->auditWriter->recordForActor(
                actor: $actor,
                action: FinanceAuditActions::COMMISSION_RULE_REJECTED,
                target: $updated,
                before: $before,
                after: $this->auditWriter->ruleSnapshot($updated),
                metadata: ['reason' => $reason],
            ),
        );
    }

    public function supersedePerformanceTier(User $actor, PartnerPerformanceTier $tier, string $reason): PartnerPerformanceTier
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException('A non-empty reason is required to supersede a performance tier.');
        }

        if ($tier->status !== PartnerPerformanceTier::STATUS_ACTIVE) {
            throw new CommissionRuleImmutableException("Only active performance tiers can be superseded; current status is [{$tier->status}].");
        }

        $before = $this->auditWriter->tierSnapshot($tier);

        return $this->auditWriter->withAuditedMutation(
            function () use ($tier): PartnerPerformanceTier {
                $locked = PartnerPerformanceTier::query()->whereKey($tier->id)->lockForUpdate()->firstOrFail();
                if ($locked->status !== PartnerPerformanceTier::STATUS_ACTIVE) {
                    throw new CommissionRuleImmutableException("Only active performance tiers can be superseded; current status is [{$locked->status}].");
                }

                $locked->status = PartnerPerformanceTier::STATUS_SUPERSEDED;
                $locked->save();

                return $locked;
            },
            fn (PartnerPerformanceTier $updated) => $this->auditWriter->recordForActor(
                actor: $actor,
                action: FinanceAuditActions::PERFORMANCE_TIER_SUPERSEDED,
                target: $updated,
                before: $before,
                after: $this->auditWriter->tierSnapshot($updated),
                metadata: ['reason' => $reason],
            ),
        );
    }

    private function assertScopeConsistency(string $scopeType, ?int $partnerId, ?int $tourId, ?string $tierCode): void
    {
        $valid = match ($scopeType) {
            CommissionRule::SCOPE_PLATFORM_DEFAULT => $partnerId === null && $tourId === null && $tierCode === null,
            CommissionRule::SCOPE_PERFORMANCE_TIER => $partnerId === null && $tourId === null && $tierCode !== null,
            CommissionRule::SCOPE_SUPPLIER_OVERRIDE => $partnerId !== null && $tourId === null && $tierCode === null,
            CommissionRule::SCOPE_PRODUCT_OVERRIDE => $tourId !== null && $partnerId === null && $tierCode === null,
            default => false,
        };

        if (! $valid) {
            throw new InvalidArgumentException("Invalid scope target combination for scope_type [{$scopeType}].");
        }
    }

    private function assertNoActiveRuleOverlap(
        string $scopeType,
        ?int $partnerId,
        ?int $tourId,
        ?string $tierCode,
        CarbonImmutable $effectiveFrom,
        ?CarbonImmutable $effectiveUntil,
        ?int $excludeRuleId = null,
    ): void {
        $query = CommissionRule::query()
            ->where('status', CommissionRule::STATUS_ACTIVE)
            ->where('scope_type', $scopeType)
            ->where(function ($q) use ($effectiveFrom): void {
                $q->whereNull('effective_until')
                    ->orWhere('effective_until', '>', $effectiveFrom);
            })
            ->when($effectiveUntil !== null, fn ($q) => $q->where('effective_from', '<', $effectiveUntil))
            ->when($excludeRuleId !== null, fn ($q) => $q->where('id', '!=', $excludeRuleId));

        if ($partnerId !== null) {
            $query->where('partner_id', $partnerId);
        } else {
            $query->whereNull('partner_id');
        }

        if ($tourId !== null) {
            $query->where('tour_id', $tourId);
        } else {
            $query->whereNull('tour_id');
        }

        if ($tierCode !== null) {
            $query->where('tier_code', $tierCode);
        } else {
            $query->whereNull('tier_code');
        }

        if ($query->exists()) {
            throw new CommissionRuleOverlapException(
                "Active [{$scopeType}] commission rule overlaps interval [{$effectiveFrom->toIso8601String()}, "
                . ($effectiveUntil?->toIso8601String() ?? 'infinity') . ').',
            );
        }
    }

    private function acquireRuleScopeLock(string $scopeType, ?int $partnerId, ?int $tourId, ?string $tierCode): void
    {
        $key = sprintf(
            'cr:%s:%s:%s:%s',
            $scopeType,
            $partnerId ?? -1,
            $tourId ?? -1,
            $tierCode ?? '',
        );

        $this->acquireAdvisoryLock($key);
    }

    private function acquireAdvisoryLock(string $key): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', [$key]);
        }
    }

    private function toUtc(mixed $value, string $field): CarbonImmutable
    {
        if ($value instanceof CarbonInterface) {
            return CarbonImmutable::instance($value)->utc();
        }

        if (is_string($value) && trim($value) !== '') {
            return CarbonImmutable::parse($value)->utc();
        }

        throw new InvalidArgumentException("{$field} must be a valid timestamp.");
    }

    private function sqlState(QueryException $e): string
    {
        return (string) ($e->errorInfo[0] ?? $e->getCode());
    }
}
