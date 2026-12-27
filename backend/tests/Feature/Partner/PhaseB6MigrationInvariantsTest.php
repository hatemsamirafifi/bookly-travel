<?php

namespace Tests\Feature\Partner;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingSupportRequest;
use App\Domains\Partner\Models\PartnerStripeReadinessObservation;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * PostgreSQL schema invariants for the two additive B6 migrations.
 *
 * Manages schema state directly against the disposable `bookly_test` database
 * rather than wrapping DDL inside RefreshDatabase transactions. Every test
 * leaves a clean, empty, fully migrated schema in place.
 */
class PhaseB6MigrationInvariantsTest extends TestCase
{
    private const B6_MIGRATIONS = [
        '2026_12_23_000001_create_partner_stripe_readiness_observations_table',
        '2026_12_23_000002_create_booking_support_requests_table',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $exit = Artisan::call('migrate:fresh', ['--force' => true]);
        if ($exit !== 0) {
            throw new RuntimeException('migrate:fresh failed: ' . Artisan::output());
        }
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->app)) {
                $exit = Artisan::call('migrate:fresh', ['--force' => true]);
                if ($exit !== 0) {
                    throw new RuntimeException('tearDown migrate:fresh failed: ' . Artisan::output());
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_fresh_install_enforces_constraints_indexes_and_restrict_fks(): void
    {
        $this->assertTrue(Schema::hasTable('partner_stripe_readiness_observations'));
        $this->assertTrue(Schema::hasTable('booking_support_requests'));

        // Unique constraints
        $this->assertConstraintExists('partner_stripe_readiness_partner_account_mode_unique', 'u');
        $this->assertConstraintExists('booking_support_requests_reference_unique', 'u');
        $this->assertConstraintExists('booking_support_requests_idempotency_unique', 'u');

        // Secondary indexes
        $this->assertIndexExists('partner_stripe_readiness_account_mode_idx');
        $this->assertIndexExists('partner_stripe_readiness_partner_observed_idx');
        $this->assertIndexExists('booking_support_requests_supplier_chronology_idx');
        $this->assertIndexExists('booking_support_requests_booking_history_idx');
        $this->assertIndexExists('booking_support_requests_queue_idx');
        $this->assertIndexExists('booking_support_requests_follow_up_idx');

        $fixture = $this->seedMinimalFixture();

        // Readiness unique + CHECK constraints
        $obsBase = [
            'partner_id' => $fixture['partner_id'],
            'stripe_account_id' => 'acct_1b6check',
            'livemode' => false,
            'observed_at' => now(),
            'source' => PartnerStripeReadinessObservation::SOURCE_STRIPE_WEBHOOK,
            'charges_enabled' => true,
            'payouts_enabled' => true,
            'details_submitted' => true,
            'onboarding_completed' => true,
            'is_conflicting' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        $observationId = DB::table('partner_stripe_readiness_observations')->insertGetId($obsBase);

        $this->assertSqlState('23505', fn () => DB::table('partner_stripe_readiness_observations')->insert($obsBase), 'readiness unique');
        $this->assertSqlState('23514', fn () => DB::table('partner_stripe_readiness_observations')->insert(array_merge($obsBase, ['stripe_account_id' => '   '])), 'account nonempty');
        $this->assertSqlState('23514', fn () => DB::table('partner_stripe_readiness_observations')->insert(array_merge($obsBase, ['stripe_account_id' => 'acct_src', 'source' => 'invalid_source'])), 'source check');
        $this->assertSqlState('23514', fn () => DB::table('partner_stripe_readiness_observations')->insert(array_merge($obsBase, ['stripe_account_id' => 'acct_evt', 'source_event_id' => '   '])), 'event_id nonempty');

        // Support request unique + CHECK constraints
        $caseBase = [
            'reference' => 'BSR-CHKBASE01',
            'booking_id' => $fixture['booking_id'],
            'accepted_partner_id' => $fixture['partner_id'],
            'created_by_user_id' => $fixture['partner_user_id'],
            'category' => BookingSupportRequest::CATEGORY_PAYMENT_OR_REFUND,
            'status' => BookingSupportRequest::STATUS_OPEN,
            'request_body' => 'Valid booking support request.',
            'idempotency_key' => 'idem-chk-base',
            'payload_fingerprint' => hash('sha256', 'chk-base'),
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        $caseId = DB::table('booking_support_requests')->insertGetId($caseBase);

        $this->assertSqlState('23505', fn () => DB::table('booking_support_requests')->insert(array_merge($caseBase, ['idempotency_key' => 'idem-chk-dup-ref'])), 'reference unique');
        $this->assertSqlState('23505', fn () => DB::table('booking_support_requests')->insert(array_merge($caseBase, ['reference' => 'BSR-CHKDUP02'])), 'idempotency unique');

        $seq = 0;
        $caseRejects = function (array $overrides, string $label) use (&$seq, $caseBase): void {
            $seq++;
            $row = array_merge($caseBase, [
                'reference' => 'BSR-NEG-' . $seq,
                'idempotency_key' => 'idem-neg-' . $seq,
            ], $overrides);

            $this->assertSqlState('23514', fn () => DB::table('booking_support_requests')->insert($row), $label);
        };

        $caseRejects(['reference' => '   '], 'reference nonempty');
        $caseRejects(['category' => 'invalid_category'], 'category check');
        $caseRejects(['status' => 'closed'], 'status check');
        $caseRejects(['request_body' => '   '], 'request_body blank');
        $caseRejects(['request_body' => str_repeat('x', 2001)], 'request_body > 2000');
        $caseRejects(['status' => 'open', 'resolution_body' => 'res', 'resolved_at' => now(), 'resolved_by_user_id' => $fixture['partner_user_id']], 'open with resolution');
        $caseRejects(['status' => 'resolved', 'resolved_at' => now(), 'resolved_by_user_id' => $fixture['partner_user_id']], 'resolved without body');
        $caseRejects(['status' => 'resolved', 'resolution_body' => 'res', 'resolved_at' => now()], 'resolved without resolver');
        $caseRejects(['status' => 'resolved', 'resolution_body' => 'res', 'resolved_by_user_id' => $fixture['partner_user_id']], 'resolved without timestamp');
        $caseRejects(['status' => 'resolved', 'resolution_body' => '   ', 'resolved_at' => now(), 'resolved_by_user_id' => $fixture['partner_user_id']], 'resolved blank body');
        $caseRejects(['status' => 'resolved', 'resolution_body' => str_repeat('y', 2001), 'resolved_at' => now(), 'resolved_by_user_id' => $fixture['partner_user_id']], 'resolved > 2000');
        $caseRejects(['assigned_to_user_id' => $fixture['partner_user_id']], 'assigned user without timestamp');
        $caseRejects(['assigned_at' => now()], 'assigned timestamp without user');
        $caseRejects(['idempotency_key' => '   '], 'idempotency key blank');
        $caseRejects(['payload_fingerprint' => 'short'], 'payload fingerprint length');
        $caseRejects(['version' => 0], 'version >= 1');

        // Self follow-up CHECK constraint (update existing row to reference itself)
        $this->assertSqlState('23514', fn () => DB::table('booking_support_requests')->where('id', $caseId)->update(['follow_up_of_request_id' => $caseId]), 'no self follow-up');

        // RESTRICT FKs refuse deleting referenced booking or partner
        $this->assertSqlState('23503', fn () => DB::table('bookings')->where('id', $fixture['booking_id'])->delete(), 'restrict booking delete');
        $this->assertTrue(DB::table('bookings')->where('id', $fixture['booking_id'])->exists());

        $this->assertSqlState('23503', fn () => DB::table('partners')->where('id', $fixture['partner_id'])->delete(), 'restrict partner delete');
        $this->assertTrue(DB::table('partners')->where('id', $fixture['partner_id'])->exists());

        // Cleanup check for observation row id usage
        $this->assertTrue(DB::table('partner_stripe_readiness_observations')->where('id', $observationId)->exists());
    }

    public function test_upgrade_from_b5_preserves_financial_and_booking_invariants(): void
    {
        $migrator = app('migrator');
        $migrationFiles = $migrator->getMigrationFiles([...$migrator->paths(), app()->databasePath('migrations')]);
        $b5Paths = array_values(array_filter(
            $migrationFiles,
            static fn (string $name): bool => strcmp($name, '2026_12_08_000002_create_pending_tour_sales_projections_table') <= 0,
            ARRAY_FILTER_USE_KEY,
        ));
        $b6Paths = array_map(
            static fn (string $name): string => $migrationFiles[$name],
            self::B6_MIGRATIONS,
        );

        // Land accepted B5 schema cleanly in Batch 1.
        $this->assertSame(0, Artisan::call('db:wipe', ['--force' => true]));
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true, '--realpath' => true, '--path' => $b5Paths]));

        $this->assertFalse(Schema::hasTable('partner_stripe_readiness_observations'));
        $this->assertFalse(Schema::hasTable('booking_support_requests'));
        $this->assertTrue(Schema::hasTable('pending_tour_sales_projections'));

        $now = now()->toDateTimeString();
        $partnerUserAId = DB::table('users')->insertGetId([
            'name' => 'Partner A Owner', 'email' => 'b5-a@example.test',
            'password' => bcrypt('Password123!'), 'role' => 'partner',
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $partnerUserBId = DB::table('users')->insertGetId([
            'name' => 'Partner B Owner', 'email' => 'b5-b@example.test',
            'password' => bcrypt('Password123!'), 'role' => 'partner',
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $travelerUserId = DB::table('users')->insertGetId([
            'name' => 'Traveler', 'email' => 'b5-traveler@example.test',
            'password' => bcrypt('Password123!'), 'role' => 'traveler',
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);

        $partnerAId = DB::table('partners')->insertGetId([
            'user_id' => $partnerUserAId, 'role' => 'partner', 'onboarding_status' => 'approved',
            'is_active' => true, 'stripe_account_id' => 'acct_1UpgradeA',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $partnerBId = DB::table('partners')->insertGetId([
            'user_id' => $partnerUserBId, 'role' => 'partner', 'onboarding_status' => 'complete',
            'is_active' => true, 'stripe_account_id' => 'acct_1UpgradeB',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $categoryId = DB::table('categories')->insertGetId([
            'slug' => 'upgrade-walking', 'name' => 'Upgrade Walking', 'is_active' => true,
            'display_order' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $tourAId = DB::table('tours')->insertGetId([
            'partner_id' => $partnerAId, 'category_id' => $categoryId, 'slug' => 'upgrade-tour-a',
            'location' => 'Rome', 'duration_minutes' => 120, 'duration_label' => '2 hours',
            'group_size_min' => 1, 'group_size_max' => 10, 'price_amount' => 10000,
            'status' => 'published', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $tourSuspendedId = DB::table('tours')->insertGetId([
            'partner_id' => $partnerAId, 'category_id' => $categoryId, 'slug' => 'upgrade-tour-suspended',
            'location' => 'Venice', 'duration_minutes' => 90, 'duration_label' => '1.5 hours',
            'group_size_min' => 1, 'group_size_max' => 8, 'price_amount' => 8000,
            'status' => 'published', 'sales_suspended_at' => $now,
            'sales_suspension_reason' => 'Seasonal review',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $bookingAId = DB::table('bookings')->insertGetId([
            'reference' => 'BKO-UPG01', 'traveler_id' => $travelerUserId, 'tour_id' => $tourAId,
            'accepted_partner_id' => $partnerAId, 'tour_date' => '2026-12-10',
            'participant_count' => 2, 'price_per_person' => 10000, 'total_price' => 20000,
            'currency' => 'EUR', 'status' => Booking::STATUS_CONFIRMED, 'locale' => 'en',
            'idempotency_key' => (string) Str::uuid(), 'created_at' => $now, 'updated_at' => $now,
        ]);
        $bookingLegacyId = DB::table('bookings')->insertGetId([
            'reference' => 'BKO-UPG02', 'traveler_id' => $travelerUserId, 'tour_id' => $tourSuspendedId,
            'accepted_partner_id' => null, 'tour_date' => '2026-12-11',
            'participant_count' => 1, 'price_per_person' => 8000, 'total_price' => 8000,
            'currency' => 'EUR', 'status' => Booking::STATUS_CONFIRMED, 'locale' => 'en',
            'idempotency_key' => (string) Str::uuid(), 'created_at' => $now, 'updated_at' => $now,
        ]);
        $bookingBId = DB::table('bookings')->insertGetId([
            'reference' => 'BKO-UPG03', 'traveler_id' => $travelerUserId, 'tour_id' => $tourAId,
            'accepted_partner_id' => $partnerBId, 'tour_date' => '2026-12-12',
            'participant_count' => 1, 'price_per_person' => 10000, 'total_price' => 10000,
            'currency' => 'USD', 'status' => Booking::STATUS_CONFIRMED, 'locale' => 'en',
            'idempotency_key' => (string) Str::uuid(), 'created_at' => $now, 'updated_at' => $now,
        ]);

        $paymentAId = DB::table('payments')->insertGetId([
            'booking_id' => $bookingAId, 'stripe_payment_intent_id' => 'pi_upgrade_a',
            'type' => 'charge', 'amount' => 20000, 'currency' => 'EUR', 'status' => 'succeeded',
            'metadata' => json_encode(['partner_id' => (string) $partnerAId]),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $paymentLegacyId = DB::table('payments')->insertGetId([
            'booking_id' => $bookingLegacyId, 'stripe_payment_intent_id' => 'pi_upgrade_legacy',
            'type' => 'charge', 'amount' => 8000, 'currency' => 'EUR', 'status' => 'succeeded',
            'metadata' => json_encode(['partner_id' => (string) $partnerAId]),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('payments')->insert([
            'booking_id' => $bookingBId, 'stripe_payment_intent_id' => 'pi_upgrade_b',
            'type' => 'charge', 'amount' => 10000, 'currency' => 'USD', 'status' => 'succeeded',
            'metadata' => json_encode(['partner_id' => (string) $partnerBId]),
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $ledgerAId = DB::table('financial_ledger_entries')->insertGetId([
            'booking_id' => $bookingAId, 'payment_id' => $paymentAId, 'entry_type' => 'charge',
            'amount' => 20000, 'currency' => 'EUR', 'actor' => 'system',
            'description' => 'Verified charge effect', 'created_at' => $now,
        ]);
        DB::table('provider_effects')->insert([
            'provider_account' => 'acct_1UpgradeA', 'livemode' => false, 'type' => 'charge',
            'provider_id' => 'ch_upgrade_a', 'booking_id' => $bookingAId,
            'payment_id' => $paymentAId, 'ledger_entry_id' => $ledgerAId,
            'amount' => 20000, 'currency' => 'EUR', 'created_at' => $now, 'updated_at' => $now,
        ]);

        $ledgerLegacyId = DB::table('financial_ledger_entries')->insertGetId([
            'booking_id' => $bookingLegacyId, 'payment_id' => $paymentLegacyId, 'entry_type' => 'charge',
            'amount' => 8000, 'currency' => 'EUR', 'actor' => 'system',
            'description' => 'Legacy charge ledger entry', 'created_at' => $now,
        ]);
        DB::table('provider_effects')->insert([
            'provider_account' => 'acct_1UpgradeA', 'livemode' => false, 'type' => 'charge',
            'provider_id' => 'ch_upgrade_legacy', 'booking_id' => $bookingLegacyId,
            'payment_id' => $paymentLegacyId, 'ledger_entry_id' => $ledgerLegacyId,
            'amount' => 8000, 'currency' => 'EUR', 'created_at' => $now, 'updated_at' => $now,
        ]);

        DB::table('refund_commands')->insert([
            'booking_id' => $bookingAId, 'command_key' => 'rc_upgrade_a', 'status' => 'pending',
            'requested_amount' => 5000, 'next_attempt_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);

        // Preserve the 8 unresolved historical financial recovery entries (D1/D7).
        for ($i = 0; $i < 8; $i++) {
            DB::table('stripe_webhook_events')->insert([
                'stripe_event_id' => 'evt_upgrade_unresolved_' . $i,
                'event_type' => 'charge.succeeded', 'processing_status' => 'received',
                'payload_hash' => hash('sha256', 'unresolved-' . $i),
                'reconcile_attempts' => 1, 'unresolved_reason' => 'legacy_gap',
                'created_at' => $now,
            ]);
        }

        // B4 messaging history.
        $conversationId = DB::table('booking_conversations')->insertGetId([
            'booking_id' => $bookingAId, 'traveler_user_id' => $travelerUserId,
            'supplier_user_id' => $partnerUserAId, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $messageId = DB::table('booking_messages')->insertGetId([
            'booking_conversation_id' => $conversationId, 'sender_type' => 'traveler',
            'sender_user_id' => $travelerUserId, 'client_request_id' => (string) Str::uuid(),
            'body' => 'Historical booking message evidence.', 'created_at' => $now,
        ]);
        DB::table('booking_message_reports')->insert([
            'message_id' => $messageId, 'reporter_type' => 'traveler', 'reporter_user_id' => $travelerUserId,
            'reason' => 'spam', 'status' => 'open', 'created_at' => $now, 'updated_at' => $now,
        ]);

        $capture = static function (): array {
            $tables = [
                'bookings', 'payments', 'financial_ledger_entries', 'provider_effects',
                'refund_commands', 'stripe_webhook_events', 'booking_conversations',
                'booking_messages', 'booking_message_reports', 'partners',
            ];
            $snapshot = [];
            foreach ($tables as $table) {
                $snapshot['counts'][$table] = DB::table($table)->count();
            }
            $snapshot['bookings'] = DB::table('bookings')->orderBy('id')
                ->get(['id', 'reference', 'status', 'accepted_partner_id', 'total_price', 'currency'])
                ->map(fn ($r) => (array) $r)->all();
            $snapshot['payments'] = DB::table('payments')->orderBy('id')
                ->get(['id', 'booking_id', 'amount', 'currency', 'type', 'status'])
                ->map(fn ($r) => (array) $r)->all();
            $snapshot['effects'] = DB::table('provider_effects')->orderBy('id')
                ->get(['id', 'booking_id', 'payment_id', 'ledger_entry_id', 'amount', 'currency', 'type'])
                ->map(fn ($r) => (array) $r)->all();
            $snapshot['ledger'] = DB::table('financial_ledger_entries')->orderBy('id')
                ->get(['id', 'booking_id', 'payment_id', 'amount', 'currency', 'entry_type'])
                ->map(fn ($r) => (array) $r)->all();
            $snapshot['unresolved_events'] = DB::table('stripe_webhook_events')->orderBy('id')
                ->get(['stripe_event_id', 'unresolved_reason', 'reconcile_attempts'])
                ->map(fn ($r) => (array) $r)->all();

            return $snapshot;
        };

        $before = $capture();

        // Apply B6 Batch 2 over populated B5 schema.
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true, '--realpath' => true, '--path' => $b6Paths]));
        $this->assertTrue(Schema::hasTable('partner_stripe_readiness_observations'));
        $this->assertTrue(Schema::hasTable('booking_support_requests'));
        $this->assertSame($before, $capture());
        $this->assertSame(0, DB::table('partner_stripe_readiness_observations')->count());
        $this->assertSame(0, DB::table('booking_support_requests')->count());

        // Empty full-batch rollback + reapply preserves B5 history.
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--force' => true]));
        $this->assertFalse(Schema::hasTable('partner_stripe_readiness_observations'));
        $this->assertFalse(Schema::hasTable('booking_support_requests'));
        $this->assertSame($before, $capture());

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true, '--realpath' => true, '--path' => $b6Paths]));
        $this->assertTrue(Schema::hasTable('partner_stripe_readiness_observations'));
        $this->assertTrue(Schema::hasTable('booking_support_requests'));
        $this->assertSame($before, $capture());
    }

    public function test_populated_rollback_refuses_and_preserves_evidence(): void
    {
        $fixture = $this->seedMinimalFixture();

        // Readiness observation blocks down().
        $observation = PartnerStripeReadinessObservation::create([
            'partner_id' => $fixture['partner_id'],
            'stripe_account_id' => 'acct_1Populated',
            'livemode' => false,
            'observed_at' => now(),
            'source' => PartnerStripeReadinessObservation::SOURCE_DETERMINISTIC_OBSERVATION,
            'charges_enabled' => true,
            'payouts_enabled' => true,
            'details_submitted' => true,
            'onboarding_completed' => true,
            'is_conflicting' => false,
        ]);

        $migration1 = require base_path('database/migrations/2026_12_23_000001_create_partner_stripe_readiness_observations_table.php');
        try {
            DB::transaction(fn () => $migration1->down());
            $this->fail('Expected readiness observation rollback guard to throw.');
        } catch (RuntimeException $e) {
            $this->assertSame('Retain persisted Stripe Connect readiness observations on rollback.', $e->getMessage());
        }
        $this->assertTrue(PartnerStripeReadinessObservation::query()->whereKey($observation->id)->exists());

        // Support request blocks down().
        $observation->delete();

        $supportRequest = BookingSupportRequest::create([
            'reference' => BookingSupportRequest::generateReference(),
            'booking_id' => $fixture['booking_id'],
            'accepted_partner_id' => $fixture['partner_id'],
            'created_by_user_id' => $fixture['partner_user_id'],
            'category' => BookingSupportRequest::CATEGORY_PAYMENT_OR_REFUND,
            'request_body' => 'Persisted support evidence.',
            'idempotency_key' => 'idem-populated-1',
            'payload_fingerprint' => hash('sha256', 'populated-fingerprint-1'),
        ]);

        $migration2 = require base_path('database/migrations/2026_12_23_000002_create_booking_support_requests_table.php');
        try {
            DB::transaction(fn () => $migration2->down());
            $this->fail('Expected support request rollback guard to throw.');
        } catch (RuntimeException $e) {
            $this->assertSame('Retain booking support request evidence on rollback.', $e->getMessage());
        }
        $this->assertTrue(BookingSupportRequest::query()->whereKey($supportRequest->id)->exists());
    }

    /** @return array{partner_user_id: int, partner_id: int, traveler_user_id: int, tour_id: int, booking_id: int} */
    private function seedMinimalFixture(): array
    {
        $now = now()->toDateTimeString();

        $partnerUserId = DB::table('users')->insertGetId([
            'name' => 'Fixture Partner', 'email' => 'fixture-partner-' . Str::random(6) . '@example.test',
            'password' => bcrypt('Password123!'), 'role' => 'partner',
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $partnerId = DB::table('partners')->insertGetId([
            'user_id' => $partnerUserId, 'role' => 'partner', 'onboarding_status' => 'approved',
            'is_active' => true, 'stripe_account_id' => 'acct_1Fixture' . Str::random(6),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $travelerUserId = DB::table('users')->insertGetId([
            'name' => 'Fixture Traveler', 'email' => 'fixture-traveler-' . Str::random(6) . '@example.test',
            'password' => bcrypt('Password123!'), 'role' => 'traveler',
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $categoryId = DB::table('categories')->insertGetId([
            'slug' => 'fixture-cat-' . Str::random(6), 'name' => 'Fixture Category',
            'is_active' => true, 'display_order' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $tourId = DB::table('tours')->insertGetId([
            'partner_id' => $partnerId, 'category_id' => $categoryId,
            'slug' => 'fixture-tour-' . Str::random(6), 'location' => 'Rome',
            'duration_minutes' => 60, 'duration_label' => '1 hour',
            'group_size_min' => 1, 'group_size_max' => 5, 'price_amount' => 5000,
            'status' => 'published', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $bookingId = DB::table('bookings')->insertGetId([
            'reference' => 'BKO-' . strtoupper(Str::random(6)), 'traveler_id' => $travelerUserId,
            'tour_id' => $tourId, 'accepted_partner_id' => $partnerId,
            'tour_date' => '2026-12-10', 'participant_count' => 1,
            'price_per_person' => 5000, 'total_price' => 5000, 'currency' => 'EUR',
            'status' => Booking::STATUS_CONFIRMED, 'locale' => 'en',
            'idempotency_key' => (string) Str::uuid(), 'created_at' => $now, 'updated_at' => $now,
        ]);

        return [
            'partner_user_id' => $partnerUserId,
            'partner_id' => $partnerId,
            'traveler_user_id' => $travelerUserId,
            'tour_id' => $tourId,
            'booking_id' => $bookingId,
        ];
    }

    private function assertConstraintExists(string $name, string $type): void
    {
        $constraint = DB::selectOne(
            'SELECT conname FROM pg_constraint WHERE conname = ? AND contype = ?',
            [$name, $type]
        );
        $this->assertNotNull($constraint, "Expected PostgreSQL constraint [{$name}] of type [{$type}].");
    }

    private function assertIndexExists(string $name): void
    {
        $index = DB::selectOne('SELECT indexname FROM pg_indexes WHERE indexname = ?', [$name]);
        $this->assertNotNull($index, "Expected PostgreSQL index [{$name}].");
    }

    private function assertSqlState(string $expectedState, callable $fn, string $label): void
    {
        try {
            $fn();
            $this->fail("Expected SQLSTATE [{$expectedState}] for [{$label}], but query succeeded.");
        } catch (QueryException $e) {
            $actualState = $e->errorInfo[0] ?? $e->getCode();
            $this->assertSame($expectedState, $actualState, "Unexpected SQLSTATE for [{$label}]: {$e->getMessage()}");
        }
    }
}
