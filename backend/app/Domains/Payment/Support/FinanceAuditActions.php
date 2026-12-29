<?php

namespace App\Domains\Payment\Support;

/**
 * Governance audit action catalog for Spec 028 Phase F finance operations.
 *
 * Every action string fits within governance_audit_logs.action (varchar(40)).
 */
final class FinanceAuditActions
{
    public const MAX_ACTION_LENGTH = 40;

    public const MAX_ACTOR_TYPE_LENGTH = 20;

    public const MAX_TARGET_TYPE_LENGTH = 60;

    public const COMMISSION_RULE_CREATED = 'finance.commission_rule.created';

    public const COMMISSION_RULE_ACTIVATED = 'finance.commission_rule.activated';

    public const COMMISSION_RULE_SUPERSEDED = 'finance.commission_rule.superseded';

    public const COMMISSION_RULE_REJECTED = 'finance.commission_rule.rejected';

    public const PERFORMANCE_TIER_EVALUATED = 'finance.performance_tier.evaluated';

    public const PERFORMANCE_TIER_SUPERSEDED = 'finance.performance_tier.superseded';

    public const PERFORMANCE_TIER_REVOKED = 'finance.performance_tier.revoked';

    public const LEDGER_REVERSAL_POSTED = 'finance.ledger.reversal_posted';

    public const SETTLEMENT_OBJECT_INGESTED = 'finance.settlement.object_ingested';

    public const RECONCILIATION_EXCEPTION_OPENED = 'finance.reconciliation.exception_opened';

    public const STATEMENT_DRAFT_GENERATED = 'finance.statement.draft_generated';

    public const STATEMENT_HELD_DISCREPANCY = 'finance.statement.held_discrepancy';

    public const STATEMENT_ISSUED = 'finance.statement.issued';

    public const STATEMENT_CORRECTION_ISSUED = 'finance.statement.correction_issued';

    public const STATEMENT_EXPORTED = 'finance.statement.exported';

    /** @var list<string> */
    public const ALL = [
        self::COMMISSION_RULE_CREATED,
        self::COMMISSION_RULE_ACTIVATED,
        self::COMMISSION_RULE_SUPERSEDED,
        self::COMMISSION_RULE_REJECTED,
        self::PERFORMANCE_TIER_EVALUATED,
        self::PERFORMANCE_TIER_SUPERSEDED,
        self::PERFORMANCE_TIER_REVOKED,
        self::LEDGER_REVERSAL_POSTED,
        self::SETTLEMENT_OBJECT_INGESTED,
        self::RECONCILIATION_EXCEPTION_OPENED,
        self::STATEMENT_DRAFT_GENERATED,
        self::STATEMENT_HELD_DISCREPANCY,
        self::STATEMENT_ISSUED,
        self::STATEMENT_CORRECTION_ISSUED,
        self::STATEMENT_EXPORTED,
    ];

    public static function isValid(string $action): bool
    {
        return strlen($action) <= self::MAX_ACTION_LENGTH
            && in_array($action, self::ALL, true);
    }
}
