<?php

namespace Tests\Feature\Payment;

use App\Domains\Admin\Models\AdminRole;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDO;
use RuntimeException;
use Tests\TestCase;

/**
 * Real-DB PostgreSQL 15 concurrency race verification for Spec 028 Phase F (F-T10).
 *
 * Uses committed rows over a direct PDO connection (outside RefreshDatabase) and
 * parallel PHP worker processes launched via proc_open behind a shared barrier
 * start-gate file. Every scenario executes 3 repetitions.
 */
class PhaseFConcurrencyTest extends TestCase
{
    private const REPETITIONS = 3;

    private const CONNECT_SECRET = 'whsec_f10_connect_race_secret_test';

    private ?PDO $pdo = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('settlement_statements') || ! Schema::hasTable('financial_adjustments')) {
            $exit = Artisan::call('migrate:fresh', ['--force' => true]);
            if ($exit !== 0) {
                throw new RuntimeException('migrate:fresh failed: ' . Artisan::output());
            }
        }

        config(['services.stripe.connect_webhook_secret' => self::CONNECT_SECRET]);
        $this->pdo = $this->openPdo();
    }

    public function test_concurrent_stripe_connect_webhook_replay_persists_exactly_once(): void
    {
        for ($rep = 0; $rep < self::REPETITIONS; $rep++) {
            $fx = $this->seedPartnerAndBooking('wh-race', 'EUR', 10000);
            $eventId = 'evt_f10_po_' . Str::lower(Str::random(12));
            $payoutId = 'po_f10_' . Str::lower(Str::random(12));
            $payload = json_encode([
                'id' => $eventId,
                'object' => 'event',
                'type' => 'payout.paid',
                'livemode' => false,
                'created' => 1763200000,
                'account' => $fx['stripe_account_id'],
                'data' => [
                    'object' => [
                        'id' => $payoutId,
                        'object' => 'payout',
                        'amount' => 8500,
                        'currency' => 'eur',
                        'status' => 'paid',
                        'arrival_date' => 1763286400,
                    ],
                ],
            ], JSON_THROW_ON_ERROR);
            $timestamp = time();
            $signedPayload = "{$timestamp}.{$payload}";
            $signature = "t={$timestamp},v1=" . hash_hmac('sha256', $signedPayload, self::CONNECT_SECRET);

            try {
                $outcomes = $this->runParallelWorkers([
                    ['action' => 'connect_webhook', 'payload' => $payload, 'signature' => $signature, 'connect_secret' => self::CONNECT_SECRET],
                    ['action' => 'connect_webhook', 'payload' => $payload, 'signature' => $signature, 'connect_secret' => self::CONNECT_SECRET],
                ]);

                foreach ($outcomes as $o) {
                    $this->assertSame(200, (int) ($o['json']['status'] ?? 0), "Rep {$rep}: " . json_encode($outcomes));
                }

                $this->assertSame(1, (int) $this->pdoValue('SELECT count(*) FROM stripe_webhook_events WHERE stripe_event_id = ?', [$eventId]));
                $this->assertSame(1, (int) $this->pdoValue('SELECT count(*) FROM stripe_settlement_objects WHERE provider_id = ?', [$payoutId]));
                $this->assertSame(
                    1,
                    (int) $this->pdoValue(
                        "SELECT count(*) FROM supplier_earning_ledger_entries WHERE partner_id = ? AND entry_type = 'bank_payout_settled'",
                        [$fx['partner_id']],
                    ),
                );
            } finally {
                $this->cleanupFixtures([$fx['partner_id']], [$fx['owner_id'], $fx['traveler_id']], [$eventId]);
            }
        }
    }

    public function test_concurrent_multi_step_partial_refunds_serialize_with_zero_residual(): void
    {
        for ($rep = 0; $rep < self::REPETITIONS; $rep++) {
            $fx = $this->seedPartnerAndBooking('ref-race', 'EUR', 10000);
            $chargeEffectId = $this->insertChargeEffect($fx['booking_id'], $fx['stripe_account_id'], 10000, 'EUR');
            $ref1 = $this->insertRefundEffect($fx['booking_id'], $chargeEffectId, $fx['stripe_account_id'], 3333, 'EUR');
            $ref2 = $this->insertRefundEffect($fx['booking_id'], $chargeEffectId, $fx['stripe_account_id'], 3333, 'EUR');
            $ref3 = $this->insertRefundEffect($fx['booking_id'], $chargeEffectId, $fx['stripe_account_id'], 3334, 'EUR');

            try {
                $outcomes = $this->runParallelWorkers([
                    ['action' => 'refund_effect', 'effect_id' => $ref1],
                    ['action' => 'refund_effect', 'effect_id' => $ref2],
                    ['action' => 'refund_effect', 'effect_id' => $ref3],
                ]);

                foreach ($outcomes as $o) {
                    $this->assertSame(200, (int) ($o['json']['status'] ?? 0), "Rep {$rep}: " . json_encode($outcomes));
                }

                $principalSum = (int) $this->pdoValue(
                    "SELECT COALESCE(SUM(amount_minor), 0) FROM supplier_earning_ledger_entries WHERE booking_id = ? AND entry_type = 'refund_principal'",
                    [$fx['booking_id']],
                );
                $commissionSum = (int) $this->pdoValue(
                    "SELECT COALESCE(SUM(amount_minor), 0) FROM supplier_earning_ledger_entries WHERE booking_id = ? AND entry_type = 'refund_commission_reversal'",
                    [$fx['booking_id']],
                );
                $refundRowCount = (int) $this->pdoValue(
                    "SELECT count(*) FROM supplier_earning_ledger_entries WHERE booking_id = ? AND entry_type = 'refund_principal'",
                    [$fx['booking_id']],
                );

                $this->assertSame(3, $refundRowCount);
                $this->assertSame(10000, $principalSum);
                $this->assertSame(1500, $commissionSum);
            } finally {
                $this->cleanupFixtures([$fx['partner_id']], [$fx['owner_id'], $fx['traveler_id']]);
            }
        }
    }

    public function test_concurrent_overlapping_commission_rule_activation_admits_exactly_one(): void
    {
        for ($rep = 0; $rep < self::REPETITIONS; $rep++) {
            $fx = $this->seedPartnerAndBooking('rule-race', 'EUR', 10000, seedActiveOverride: false);
            $adminId = $this->insertAdminWithRole('finance_controller');
            $codeA = 'F10_OVR_A_' . Str::upper(Str::random(6));
            $codeB = 'F10_OVR_B_' . Str::upper(Str::random(6));

            try {
                $outcomes = $this->runParallelWorkers([
                    [
                        'action' => 'activate_rule',
                        'admin_id' => $adminId,
                        'rule_code' => $codeA,
                        'partner_id' => $fx['partner_id'],
                        'rate_bps' => 1100,
                        'effective_from' => '2027-02-01T00:00:00Z',
                        'effective_until' => '2027-06-01T00:00:00Z',
                    ],
                    [
                        'action' => 'activate_rule',
                        'admin_id' => $adminId,
                        'rule_code' => $codeB,
                        'partner_id' => $fx['partner_id'],
                        'rate_bps' => 1200,
                        'effective_from' => '2027-03-01T00:00:00Z',
                        'effective_until' => '2027-07-01T00:00:00Z',
                    ],
                ]);

                $statuses = array_map(static fn (array $o): int => (int) ($o['json']['status'] ?? 0), $outcomes);
                sort($statuses);
                $this->assertSame([201, 409], $statuses, "Rep {$rep}: " . json_encode($outcomes));

                $loser = collect($outcomes)->firstWhere('json.status', 409);
                $this->assertSame('COMMISSION_RULE_OVERLAP', $loser['json']['error_code'] ?? null);

                $activeCount = (int) $this->pdoValue(
                    "SELECT count(*) FROM commission_rules WHERE partner_id = ? AND scope_type = 'supplier_override' AND status = 'active'",
                    [$fx['partner_id']],
                );
                $this->assertSame(1, $activeCount);
            } finally {
                $this->cleanupFixtures([$fx['partner_id']], [$fx['owner_id'], $fx['traveler_id'], $adminId]);
            }
        }
    }

    public function test_concurrent_maker_checker_approval_posts_exactly_one_ledger_entry(): void
    {
        for ($rep = 0; $rep < self::REPETITIONS; $rep++) {
            $fx = $this->seedPartnerAndBooking('adj-race', 'EUR', 10000);
            $makerId = $this->insertAdminWithRole('finance_operator');
            $checkerAId = $this->insertAdminWithRole('finance_controller');
            $checkerBId = $this->insertAdminWithRole('finance_controller');

            $adjRef = 'ADJ-F10-' . Str::upper(Str::random(8));
            $idemKey = 'f10-adj-' . Str::lower(Str::random(12));
            $stmt = $this->pdo->prepare(
                "INSERT INTO financial_adjustments (adjustment_reference, partner_id, booking_id, direction, balance_bucket, amount_minor, currency, minor_unit_exponent, reason_code, rationale, idempotency_key, status, proposed_by_user_id, proposed_at, created_at, updated_at) VALUES (?, ?, ?, 'credit', 'available_earnings', 1250, 'EUR', 2, 'goodwill_credit', 'Concurrency race adjustment', ?, 'pending_approval', ?, now(), now(), now()) RETURNING id",
            );
            $stmt->execute([$adjRef, $fx['partner_id'], $fx['booking_id'], $idemKey, $makerId]);
            $adjustmentId = (int) $stmt->fetchColumn();

            try {
                $outcomes = $this->runParallelWorkers([
                    ['action' => 'approve_adjustment', 'adjustment_id' => $adjustmentId, 'checker_id' => $checkerAId],
                    ['action' => 'approve_adjustment', 'adjustment_id' => $adjustmentId, 'checker_id' => $checkerBId],
                ]);

                $statuses = array_map(static fn (array $o): int => (int) ($o['json']['status'] ?? 0), $outcomes);
                sort($statuses);
                $this->assertSame([200, 409], $statuses, "Rep {$rep}: " . json_encode($outcomes));

                $loser = collect($outcomes)->firstWhere('json.status', 409);
                $this->assertSame('ADJUSTMENT_ALREADY_DECIDED', $loser['json']['error_code'] ?? null);

                $this->assertSame(1, (int) $this->pdoValue("SELECT count(*) FROM supplier_earning_ledger_entries WHERE adjustment_id = ? AND provenance = 'approved_manual_adjustment'", [$adjustmentId]));
                $this->assertSame(1, (int) $this->pdoValue("SELECT count(*) FROM governance_audit_logs WHERE target_type = 'financial_adjustment' AND target_id = ? AND action = 'finance.adjustment.approved'", [$adjustmentId]));
            } finally {
                $this->cleanupFixtures([$fx['partner_id']], [$fx['owner_id'], $fx['traveler_id'], $makerId, $checkerAId, $checkerBId]);
            }
        }
    }

    public function test_concurrent_monthly_statement_draft_and_issue_produce_single_statement_and_audit(): void
    {
        for ($rep = 0; $rep < self::REPETITIONS; $rep++) {
            $fx = $this->seedPartnerAndBooking('stmt-race', 'EUR', 10000);
            $controllerId = $this->insertAdminWithRole('finance_controller');
            $this->insertLedgerEntry($fx['partner_id'], $fx['booking_id'], $fx['snapshot_id'], 'booking_gross_earning', 'credit', 'pending_earnings', 10000, 'EUR', 2, '2026-11-15T10:00:00Z');
            $this->insertLedgerEntry($fx['partner_id'], $fx['booking_id'], $fx['snapshot_id'], 'booking_commission', 'debit', 'pending_earnings', 1500, 'EUR', 2, '2026-11-15T10:00:00Z');

            try {
                // Concurrent draft generation.
                $draftOutcomes = $this->runParallelWorkers([
                    ['action' => 'generate_draft', 'partner_id' => $fx['partner_id'], 'currency' => 'EUR', 'year' => 2026, 'month' => 11, 'actor_id' => $controllerId],
                    ['action' => 'generate_draft', 'partner_id' => $fx['partner_id'], 'currency' => 'EUR', 'year' => 2026, 'month' => 11, 'actor_id' => $controllerId],
                ]);

                foreach ($draftOutcomes as $o) {
                    $this->assertSame(200, (int) ($o['json']['status'] ?? 0), "Draft Rep {$rep}: " . json_encode($draftOutcomes));
                }

                $stmtCount = (int) $this->pdoValue(
                    "SELECT count(*) FROM settlement_statements WHERE partner_id = ? AND currency = 'EUR' AND period_year = 2026 AND period_month = 11 AND version = 1",
                    [$fx['partner_id']],
                );
                $this->assertSame(1, $stmtCount);

                $statementId = (int) $this->pdoValue(
                    "SELECT id FROM settlement_statements WHERE partner_id = ? AND currency = 'EUR' AND period_year = 2026 AND period_month = 11 AND version = 1",
                    [$fx['partner_id']],
                );
                $this->assertSame(2, (int) $this->pdoValue('SELECT count(*) FROM settlement_statement_lines WHERE statement_id = ?', [$statementId]));
                $this->assertSame(
                    1,
                    (int) $this->pdoValue(
                        "SELECT count(*) FROM governance_audit_logs WHERE target_type = 'settlement_statement' AND target_id = ? AND action = 'finance.statement.draft_generated'",
                        [$statementId],
                    ),
                );

                // Concurrent statement issuance.
                $issueOutcomes = $this->runParallelWorkers([
                    ['action' => 'issue_statement', 'statement_id' => $statementId, 'actor_id' => $controllerId],
                    ['action' => 'issue_statement', 'statement_id' => $statementId, 'actor_id' => $controllerId],
                ]);

                $issueStatuses = array_map(static fn (array $o): int => (int) ($o['json']['status'] ?? 0), $issueOutcomes);
                sort($issueStatuses);
                $this->assertSame([200, 409], $issueStatuses, "Issue Rep {$rep}: " . json_encode($issueOutcomes));

                $issueLoser = collect($issueOutcomes)->firstWhere('json.status', 409);
                $this->assertSame('STATEMENT_IMMUTABLE', $issueLoser['json']['error_code'] ?? null);
                $this->assertSame(
                    1,
                    (int) $this->pdoValue(
                        "SELECT count(*) FROM governance_audit_logs WHERE target_type = 'settlement_statement' AND target_id = ? AND action = 'finance.statement.issued'",
                        [$statementId],
                    ),
                );
            } finally {
                $this->cleanupFixtures([$fx['partner_id']], [$fx['owner_id'], $fx['traveler_id'], $controllerId]);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $specs
     * @return list<array{code: int, stdout: string, stderr: string, json: array<string, mixed>}>
     */
    private function runParallelWorkers(array $specs): array
    {
        $dir = sys_get_temp_dir() . '/bookly-f10-race-' . Str::random(12);
        if (! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException("Unable to create race barrier directory [{$dir}].");
        }

        $workerFile = base_path('storage/framework/testing_f10_worker_' . Str::random(8) . '.php');
        file_put_contents($workerFile, $this->workerScript());

        $gate = $dir . '/go';
        $procs = [];
        $pipesList = [];
        $readyFiles = [];

        try {
            foreach ($specs as $idx => $spec) {
                $ready = $dir . "/ready_{$idx}";
                $readyFiles[] = $ready;
                $encoded = base64_encode(json_encode($spec, JSON_THROW_ON_ERROR));

                $cmd = [PHP_BINARY, $workerFile, $ready, $gate, $encoded];
                $descriptors = [
                    0 => ['pipe', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ];

                $proc = proc_open($cmd, $descriptors, $pipes, base_path());
                if (! is_resource($proc)) {
                    throw new RuntimeException("Failed to spawn worker {$idx}.");
                }
                fclose($pipes[0]);
                $procs[$idx] = $proc;
                $pipesList[$idx] = $pipes;
            }

            $deadline = microtime(true) + 15.0;
            while (microtime(true) < $deadline) {
                $allReady = true;
                foreach ($readyFiles as $rf) {
                    if (! file_exists($rf)) {
                        $allReady = false;
                        break;
                    }
                }
                if ($allReady) {
                    break;
                }
                usleep(5000);
            }

            file_put_contents($gate, 'go');

            $outcomes = [];
            foreach ($procs as $idx => $proc) {
                $stdout = trim((string) stream_get_contents($pipesList[$idx][1]));
                $stderr = trim((string) stream_get_contents($pipesList[$idx][2]));
                fclose($pipesList[$idx][1]);
                fclose($pipesList[$idx][2]);
                $code = proc_close($proc);

                $decoded = json_decode($stdout, true);
                if (! is_array($decoded)) {
                    throw new RuntimeException("Worker {$idx} failed (exit {$code}): stdout=[{$stdout}] stderr=[{$stderr}]");
                }

                $outcomes[] = [
                    'code' => $code,
                    'stdout' => $stdout,
                    'stderr' => $stderr,
                    'json' => $decoded,
                ];
            }

            return $outcomes;
        } finally {
            @unlink($workerFile);
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    private function workerScript(): string
    {
        return <<<'PHP'
<?php
require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$readyFile = $argv[1];
$gateFile = $argv[2];
$spec = json_decode((string) base64_decode($argv[3], true), true, 512, JSON_THROW_ON_ERROR);
$action = (string) ($spec['action'] ?? '');

if (isset($spec['connect_secret'])) {
    config(['services.stripe.connect_webhook_secret' => (string) $spec['connect_secret']]);
}

Illuminate\Support\Facades\DB::connection()->getPdo();
file_put_contents($readyFile, '1');

$deadline = microtime(true) + 15.0;
while (! file_exists($gateFile) && microtime(true) < $deadline) {
    usleep(1000);
}

try {
    if ($action === 'connect_webhook') {
        app(App\Domains\Payment\Actions\ProcessStripeConnectWebhookAction::class)
            ->execute((string) $spec['payload'], (string) $spec['signature']);
        echo json_encode(['action' => $action, 'status' => 200]);
        exit(0);
    }

    if ($action === 'refund_effect') {
        $effect = App\Domains\Payment\Models\FinancialEffect::query()->findOrFail((int) $spec['effect_id']);
        app(App\Domains\Payment\Services\SupplierEarningsLedgerService::class)
            ->recordVerifiedRefundEffect($effect);
        echo json_encode(['action' => $action, 'status' => 200]);
        exit(0);
    }

    if ($action === 'activate_rule') {
        $admin = App\Models\User::query()->findOrFail((int) $spec['admin_id']);
        $rule = app(App\Domains\Payment\Services\CommissionRuleService::class)->createRule($admin, [
            'rule_code' => (string) $spec['rule_code'],
            'scope_type' => App\Domains\Payment\Models\CommissionRule::SCOPE_SUPPLIER_OVERRIDE,
            'partner_id' => (int) $spec['partner_id'],
            'rate_bps' => (int) $spec['rate_bps'],
            'effective_from' => (string) $spec['effective_from'],
            'effective_until' => (string) $spec['effective_until'],
            'reason' => 'F-T10 concurrency race test',
        ], activate: true);
        echo json_encode(['action' => $action, 'status' => 201, 'rule_id' => (int) $rule->id]);
        exit(0);
    }

    if ($action === 'approve_adjustment') {
        $checker = App\Models\User::query()->findOrFail((int) $spec['checker_id']);
        $adj = App\Domains\Payment\Models\FinancialAdjustment::query()->findOrFail((int) $spec['adjustment_id']);
        $approved = app(App\Domains\Payment\Services\FinancialAdjustmentService::class)
            ->approve($checker, $adj, 'F-T10 concurrent approval');
        echo json_encode(['action' => $action, 'status' => 200, 'ledger_entry_id' => (int) $approved->posted_ledger_entry_id]);
        exit(0);
    }

    if ($action === 'generate_draft') {
        $actor = App\Models\User::query()->findOrFail((int) $spec['actor_id']);
        $stmt = app(App\Domains\Payment\Services\SettlementStatementService::class)->generateDraft(
            (int) $spec['partner_id'],
            (string) $spec['currency'],
            (int) $spec['year'],
            (int) $spec['month'],
            $actor,
        );
        echo json_encode(['action' => $action, 'status' => 200, 'statement_id' => (int) $stmt->id]);
        exit(0);
    }

    if ($action === 'issue_statement') {
        $actor = App\Models\User::query()->findOrFail((int) $spec['actor_id']);
        $stmt = App\Domains\Payment\Models\SettlementStatement::query()->findOrFail((int) $spec['statement_id']);
        app(App\Domains\Payment\Services\SettlementStatementService::class)->issueStatement($stmt, $actor);
        echo json_encode(['action' => $action, 'status' => 200]);
        exit(0);
    }

    echo json_encode(['action' => $action, 'status' => 500, 'message' => 'Unknown action']);
    exit(1);
} catch (App\Domains\Payment\Exceptions\CommissionRuleOverlapException $e) {
    echo json_encode(['action' => $action, 'status' => 409, 'error_code' => App\Domains\Payment\Exceptions\CommissionRuleOverlapException::ERROR_CODE, 'message' => $e->getMessage()]);
    exit(0);
} catch (App\Domains\Payment\Exceptions\AdjustmentAlreadyDecidedException $e) {
    echo json_encode(['action' => $action, 'status' => 409, 'error_code' => App\Domains\Payment\Exceptions\AdjustmentAlreadyDecidedException::ERROR_CODE, 'message' => $e->getMessage()]);
    exit(0);
} catch (App\Domains\Payment\Exceptions\StatementImmutableException $e) {
    echo json_encode(['action' => $action, 'status' => 409, 'error_code' => App\Domains\Payment\Exceptions\StatementImmutableException::ERROR_CODE, 'message' => $e->getMessage()]);
    exit(0);
} catch (Throwable $e) {
    echo json_encode(['action' => $action, 'status' => 500, 'class' => $e::class, 'message' => $e->getMessage()]);
    exit(0);
}
PHP;
    }

    /**
     * @return array{owner_id: int, traveler_id: int, partner_id: int, tour_id: int, booking_id: int, snapshot_id: int, rule_id: int, stripe_account_id: string}
     */
    private function seedPartnerAndBooking(string $tag, string $currency, int $grossMinor, bool $seedActiveOverride = true): array
    {
        $ownerId = $this->insertUser("{$tag}-owner-" . Str::lower(Str::random(8)) . '@example.test', 'partner');
        $travelerId = $this->insertUser("{$tag}-trav-" . Str::lower(Str::random(8)) . '@example.test', 'traveler');
        $stripeAccountId = 'acct_f10_' . Str::lower(Str::random(12));

        $stmt = $this->pdo->prepare(
            "INSERT INTO partners (user_id, role, onboarding_status, is_active, stripe_account_id, created_at, updated_at) VALUES (?, 'partner', 'approved', true, ?, now(), now()) RETURNING id",
        );
        $stmt->execute([$ownerId, $stripeAccountId]);
        $partnerId = (int) $stmt->fetchColumn();

        $catId = (int) $this->pdoValue("SELECT id FROM categories WHERE slug = 'f10-race-cat'");
        if ($catId === 0) {
            $stmt = $this->pdo->prepare(
                "INSERT INTO categories (slug, name, is_active, display_order, created_at, updated_at) VALUES ('f10-race-cat', 'F10 Race', true, 1, now(), now()) RETURNING id",
            );
            $stmt->execute();
            $catId = (int) $stmt->fetchColumn();
        }

        $stmt = $this->pdo->prepare(
            "INSERT INTO tours (partner_id, category_id, slug, location, duration_minutes, duration_label, group_size_min, group_size_max, price_amount, status, source_locale, created_at, updated_at) VALUES (?, ?, ?, 'Cairo', 120, '2 hours', 1, 10, ?, 'published', 'en', now(), now()) RETURNING id",
        );
        $stmt->execute([$partnerId, $catId, 'f10-tour-' . Str::lower(Str::random(10)), $grossMinor]);
        $tourId = (int) $stmt->fetchColumn();

        $ref = 'F10-' . Str::upper(Str::random(8));
        $stmt = $this->pdo->prepare(
            "INSERT INTO bookings (reference, traveler_id, tour_id, accepted_partner_id, tour_date, participant_count, price_per_person, total_price, currency, status, idempotency_key, locale, created_at, updated_at) VALUES (?, ?, ?, ?, '2026-12-20', 1, ?, ?, ?, 'confirmed', ?, 'en', now(), now()) RETURNING id",
        );
        $stmt->execute([$ref, $travelerId, $tourId, $partnerId, $grossMinor, $grossMinor, $currency, (string) Str::uuid()]);
        $bookingId = (int) $stmt->fetchColumn();

        $ruleCode = 'F10_DEF_' . Str::upper(Str::random(8));
        $ruleScope = $seedActiveOverride ? 'supplier_override' : 'platform_default';
        $rulePartnerId = $seedActiveOverride ? $partnerId : null;
        $stmt = $this->pdo->prepare(
            "INSERT INTO commission_rules (rule_code, version, scope_type, partner_id, rate_bps, commission_base_policy, partial_refund_policy, status, effective_from, reason, created_by_user_id, approved_by_user_id, approved_at, created_at, updated_at) VALUES (?, 1, ?, ?, 1500, 'gross_minus_supplier_discount', 'proportional_commission_refund', 'active', '2026-01-01T00:00:00Z', 'F10 default race rule', ?, ?, now(), now(), now()) RETURNING id",
        );
        $stmt->execute([$ruleCode, $ruleScope, $rulePartnerId, $ownerId, $ownerId]);
        $ruleId = (int) $stmt->fetchColumn();

        $commission = (int) bcdiv(bcadd(bcmul((string) $grossMinor, '1500', 0), '5000', 0), '10000', 0);
        $net = $grossMinor - $commission;
        $exp = $currency === 'JPY' ? 0 : ($currency === 'KWD' ? 3 : 2);

        $stmt = $this->pdo->prepare(
            "INSERT INTO booking_commission_snapshots (booking_id, partner_id, tour_id, commission_rule_id, rule_code, rule_version, rule_scope, rate_bps, commission_base_policy, partial_refund_policy, settlement_channel, destination_account_id, currency, minor_unit_exponent, gross_amount_minor, supplier_discount_minor, platform_discount_minor, tax_amount_minor, commission_base_minor, commission_amount_minor, net_supplier_obligation_minor, calculated_at, created_at) VALUES (?, ?, ?, ?, ?, 1, ?, 1500, 'gross_minus_supplier_discount', 'proportional_commission_refund', 'stripe_destination_charge', ?, ?, ?, ?, 0, 0, 0, ?, ?, ?, '2026-11-15T09:00:00Z', now()) RETURNING id",
        );
        $stmt->execute([$bookingId, $partnerId, $tourId, $ruleId, $ruleCode, $ruleScope, $stripeAccountId, $currency, $exp, $grossMinor, $grossMinor, $commission, $net]);
        $snapshotId = (int) $stmt->fetchColumn();

        return [
            'owner_id' => $ownerId,
            'traveler_id' => $travelerId,
            'partner_id' => $partnerId,
            'tour_id' => $tourId,
            'booking_id' => $bookingId,
            'snapshot_id' => $snapshotId,
            'rule_id' => $ruleId,
            'stripe_account_id' => $stripeAccountId,
        ];
    }

    private function insertChargeEffect(int $bookingId, string $account, int $amount, string $currency): int
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO payments (booking_id, stripe_payment_intent_id, type, amount, currency, status, created_at, updated_at) VALUES (?, ?, 'charge', ?, ?, 'succeeded', now(), now()) RETURNING id",
        );
        $stmt->execute([$bookingId, 'pi_f10_' . Str::lower(Str::random(12)), $amount, $currency]);
        $paymentId = (int) $stmt->fetchColumn();

        $stmt = $this->pdo->prepare(
            "INSERT INTO financial_ledger_entries (booking_id, payment_id, entry_type, amount, currency, actor, description, created_at) VALUES (?, ?, 'debit', ?, ?, 'system', 'F10 charge', now()) RETURNING id",
        );
        $stmt->execute([$bookingId, $paymentId, $amount, $currency]);
        $ledgerId = (int) $stmt->fetchColumn();

        $stmt = $this->pdo->prepare(
            "INSERT INTO provider_effects (booking_id, payment_id, ledger_entry_id, provider_account, livemode, type, provider_id, amount, currency, created_at, updated_at) VALUES (?, ?, ?, ?, false, 'charge', ?, ?, ?, now(), now()) RETURNING id",
        );
        $stmt->execute([$bookingId, $paymentId, $ledgerId, $account, 'ch_f10_' . Str::lower(Str::random(12)), $amount, $currency]);

        return (int) $stmt->fetchColumn();
    }

    private function insertRefundEffect(int $bookingId, int $chargeEffectId, string $account, int $amount, string $currency): int
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO payments (booking_id, stripe_payment_intent_id, stripe_refund_id, type, amount, currency, status, created_at, updated_at) VALUES (?, ?, ?, 'refund', ?, ?, 'succeeded', now(), now()) RETURNING id",
        );
        $refId = 're_f10_' . Str::lower(Str::random(12));
        $stmt->execute([$bookingId, 'pi_f10_ref_' . Str::lower(Str::random(10)), $refId, $amount, $currency]);
        $paymentId = (int) $stmt->fetchColumn();

        $stmt = $this->pdo->prepare(
            "INSERT INTO financial_ledger_entries (booking_id, payment_id, entry_type, amount, currency, actor, description, created_at) VALUES (?, ?, 'credit', ?, ?, 'system', 'F10 refund', now()) RETURNING id",
        );
        $stmt->execute([$bookingId, $paymentId, $amount, $currency]);
        $ledgerId = (int) $stmt->fetchColumn();

        $stmt = $this->pdo->prepare(
            "INSERT INTO provider_effects (booking_id, payment_id, ledger_entry_id, charge_effect_id, provider_account, livemode, type, provider_id, amount, currency, created_at, updated_at) VALUES (?, ?, ?, ?, ?, false, 'refund', ?, ?, ?, now(), now()) RETURNING id",
        );
        $stmt->execute([$bookingId, $paymentId, $ledgerId, $chargeEffectId, $account, $refId, $amount, $currency]);

        return (int) $stmt->fetchColumn();
    }

    private function insertLedgerEntry(int $partnerId, int $bookingId, int $snapshotId, string $entryType, string $direction, string $bucket, int $amount, string $currency, int $exp, string $effectiveAt): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO supplier_earning_ledger_entries (partner_id, booking_id, commission_snapshot_id, entry_type, direction, balance_bucket, amount_minor, currency, minor_unit_exponent, provenance, idempotency_key, actor_type, description, effective_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'verified_provider_effect', ?, 'system', 'F10 seed', ?, now())",
        );
        $stmt->execute([$partnerId, $bookingId, $snapshotId, $entryType, $direction, $bucket, $amount, $currency, $exp, 'f10-' . Str::random(16), $effectiveAt]);
    }

    private function insertUser(string $email, string $role): int
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO users (name, email, password, role, status, locale, email_verified_at, created_at, updated_at) VALUES (?, ?, ?, ?, 'active', 'en', now(), now(), now()) RETURNING id",
        );
        $stmt->execute(['F10 User', strtolower($email), Hash::make('StrongPass123!'), $role]);

        return (int) $stmt->fetchColumn();
    }

    private function insertAdminWithRole(string $roleSlug): int
    {
        $adminId = $this->insertUser("f10-{$roleSlug}-" . Str::lower(Str::random(8)) . '@example.test', 'admin');
        $roleId = (int) $this->pdoValue('SELECT id FROM admin_roles WHERE slug = ?', [$roleSlug]);
        if ($roleId === 0) {
            AdminRole::ensureSystemRoles();
            $roleId = (int) $this->pdoValue('SELECT id FROM admin_roles WHERE slug = ?', [$roleSlug]);
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO admin_role_user (admin_role_id, user_id, created_at, updated_at) VALUES (?, ?, now(), now())',
        );
        $stmt->execute([$roleId, $adminId]);

        return $adminId;
    }

    /**
     * @param  list<int>  $partnerIds
     * @param  list<int>  $userIds
     * @param  list<string>  $eventIds
     */
    private function cleanupFixtures(array $partnerIds, array $userIds, array $eventIds = []): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec('ALTER TABLE supplier_earning_ledger_entries DISABLE TRIGGER ALL');
            $this->pdo->exec('ALTER TABLE settlement_statement_lines DISABLE TRIGGER ALL');
            $this->pdo->exec('ALTER TABLE settlement_statements DISABLE TRIGGER ALL');
            $this->pdo->exec('ALTER TABLE booking_commission_snapshots DISABLE TRIGGER ALL');
            $this->pdo->exec('ALTER TABLE commission_rules DISABLE TRIGGER ALL');
            $this->pdo->exec('ALTER TABLE governance_audit_logs DISABLE TRIGGER ALL');

            if ($eventIds !== []) {
                $eph = implode(',', array_fill(0, count($eventIds), '?'));
                $this->pdo->prepare("DELETE FROM stripe_webhook_events WHERE stripe_event_id IN ({$eph})")->execute($eventIds);
            }

            if ($partnerIds !== []) {
                $pph = implode(',', array_fill(0, count($partnerIds), '?'));
                $stmtIds = $this->pdo->prepare("SELECT id FROM settlement_statements WHERE partner_id IN ({$pph})");
                $stmtIds->execute($partnerIds);
                $sids = array_map('intval', $stmtIds->fetchAll(PDO::FETCH_COLUMN));
                if ($sids !== []) {
                    $sph = implode(',', array_fill(0, count($sids), '?'));
                    $this->pdo->prepare("DELETE FROM settlement_statement_lines WHERE statement_id IN ({$sph})")->execute($sids);
                    $this->pdo->prepare("DELETE FROM governance_audit_logs WHERE target_type = 'settlement_statement' AND target_id IN ({$sph})")->execute($sids);
                    $this->pdo->prepare("UPDATE settlement_statements SET supersedes_statement_id = NULL, superseded_by_statement_id = NULL WHERE id IN ({$sph})")->execute($sids);
                    $this->pdo->prepare("DELETE FROM settlement_statements WHERE id IN ({$sph})")->execute($sids);
                }

                $adjIds = $this->pdo->prepare("SELECT id FROM financial_adjustments WHERE partner_id IN ({$pph})");
                $adjIds->execute($partnerIds);
                $aids = array_map('intval', $adjIds->fetchAll(PDO::FETCH_COLUMN));
                if ($aids !== []) {
                    $aph = implode(',', array_fill(0, count($aids), '?'));
                    $this->pdo->prepare("UPDATE financial_adjustments SET status = 'pending_approval', reviewed_by_user_id = NULL, reviewed_at = NULL, posted_ledger_entry_id = NULL WHERE id IN ({$aph})")->execute($aids);
                    $this->pdo->prepare("DELETE FROM governance_audit_logs WHERE target_type = 'financial_adjustment' AND target_id IN ({$aph})")->execute($aids);
                }

                $this->pdo->prepare("DELETE FROM supplier_earning_ledger_entries WHERE partner_id IN ({$pph})")->execute($partnerIds);
                $this->pdo->prepare("DELETE FROM financial_adjustments WHERE partner_id IN ({$pph})")->execute($partnerIds);
                $this->pdo->prepare("DELETE FROM financial_reconciliation_exceptions WHERE partner_id IN ({$pph})")->execute($partnerIds);
                $this->pdo->prepare("DELETE FROM stripe_settlement_objects WHERE partner_id IN ({$pph})")->execute($partnerIds);
                $this->pdo->prepare("DELETE FROM booking_commission_snapshots WHERE partner_id IN ({$pph})")->execute($partnerIds);

                $bookIds = $this->pdo->prepare("SELECT id FROM bookings WHERE accepted_partner_id IN ({$pph})");
                $bookIds->execute($partnerIds);
                $bids = array_map('intval', $bookIds->fetchAll(PDO::FETCH_COLUMN));
                if ($bids !== []) {
                    $bph = implode(',', array_fill(0, count($bids), '?'));
                    $this->pdo->exec('ALTER TABLE provider_effects DISABLE TRIGGER ALL');
                    $this->pdo->exec('ALTER TABLE financial_ledger_entries DISABLE TRIGGER ALL');
                    $this->pdo->prepare("DELETE FROM provider_effects WHERE booking_id IN ({$bph})")->execute($bids);
                    $this->pdo->prepare("DELETE FROM financial_ledger_entries WHERE booking_id IN ({$bph})")->execute($bids);
                    $this->pdo->prepare("DELETE FROM payments WHERE booking_id IN ({$bph})")->execute($bids);
                    $this->pdo->prepare("DELETE FROM bookings WHERE id IN ({$bph})")->execute($bids);
                    $this->pdo->exec('ALTER TABLE provider_effects ENABLE TRIGGER ALL');
                    $this->pdo->exec('ALTER TABLE financial_ledger_entries ENABLE TRIGGER ALL');
                }

                $ruleIds = $this->pdo->prepare("SELECT id FROM commission_rules WHERE partner_id IN ({$pph}) OR created_by_user_id IN (SELECT user_id FROM partners WHERE id IN ({$pph}))");
                $ruleIds->execute(array_merge($partnerIds, $partnerIds));
                $rids = array_map('intval', $ruleIds->fetchAll(PDO::FETCH_COLUMN));
                if ($rids !== []) {
                    $rph = implode(',', array_fill(0, count($rids), '?'));
                    $this->pdo->prepare("DELETE FROM governance_audit_logs WHERE target_type = 'commission_rule' AND target_id IN ({$rph})")->execute($rids);
                }
                $this->pdo->prepare("DELETE FROM commission_rules WHERE partner_id IN ({$pph}) OR created_by_user_id IN (SELECT user_id FROM partners WHERE id IN ({$pph}))")->execute(array_merge($partnerIds, $partnerIds));
                $this->pdo->prepare("DELETE FROM tours WHERE partner_id IN ({$pph})")->execute($partnerIds);
                $this->pdo->prepare("DELETE FROM partners WHERE id IN ({$pph})")->execute($partnerIds);
            }

            if ($userIds !== []) {
                $uph = implode(',', array_fill(0, count($userIds), '?'));
                $this->pdo->prepare("DELETE FROM admin_role_user WHERE user_id IN ({$uph})")->execute($userIds);
                $this->pdo->prepare("DELETE FROM governance_audit_logs WHERE actor_id IN ({$uph})")->execute($userIds);
                $this->pdo->prepare("DELETE FROM users WHERE id IN ({$uph})")->execute($userIds);
            }
        } finally {
            $this->pdo->exec('ALTER TABLE supplier_earning_ledger_entries ENABLE TRIGGER ALL');
            $this->pdo->exec('ALTER TABLE settlement_statement_lines ENABLE TRIGGER ALL');
            $this->pdo->exec('ALTER TABLE settlement_statements ENABLE TRIGGER ALL');
            $this->pdo->exec('ALTER TABLE booking_commission_snapshots ENABLE TRIGGER ALL');
            $this->pdo->exec('ALTER TABLE commission_rules ENABLE TRIGGER ALL');
            $this->pdo->exec('ALTER TABLE governance_audit_logs ENABLE TRIGGER ALL');
            $this->pdo->commit();
        }
    }

    private function openPdo(): PDO
    {
        $cfg = config('database.connections.pgsql');
        $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $cfg['host'], $cfg['port'], $cfg['database']);
        $pdo = new PDO($dsn, $cfg['username'], $cfg['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        return $pdo;
    }

    /**
     * @param  list<mixed>  $params
     */
    private function pdoValue(string $sql, array $params = []): mixed
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchColumn();
    }
}
