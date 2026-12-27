<?php

use App\Domains\Admin\Models\GovernanceAuditLog;
use App\Domains\Admin\Services\AdminAuthorizationService;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingNotificationIntent;
use App\Domains\Partner\Models\Partner;
use App\Domains\Payment\Actions\ReconcileStripeFinancialEvents;
use App\Domains\Payment\Contracts\PaymentRecoveryGateway;
use App\Domains\Payment\DTOs\ChargeFacts;
use App\Domains\Payment\DTOs\PaymentIntentState;
use App\Domains\Payment\DTOs\RefundFacts;
use App\Domains\Payment\Models\FinancialEffect;
use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Models\StripeWebhookEvent;
use App\Domains\Payment\Services\PartnerFinanceProjectionService;
use App\Models\Category;
use App\Models\Tour;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function frqFakeGateway(?ChargeFacts $capture = null, array $refunds = []): PaymentRecoveryGateway
{
    return new class($capture, $refunds) implements PaymentRecoveryGateway
    {
        /** @param list<RefundFacts> $refunds */
        public function __construct(
            private readonly ?ChargeFacts $capture,
            private readonly array $refunds,
        ) {}

        public function retrieveCharge(string $chargeId, string $account, bool $livemode): ?ChargeFacts
        {
            return $this->capture;
        }

        public function retrieveCaptureForIntent(string $intentId, string $account, bool $livemode): ?ChargeFacts
        {
            return $this->capture;
        }

        public function retrieveCaptureForInvoice(string $invoiceId, string $account, bool $livemode): ?ChargeFacts
        {
            return $this->capture;
        }

        public function paymentIntentRequestId(string $intentId, string $account, bool $livemode): ?string
        {
            return null;
        }

        public function retrieveIntentState(string $intentId, int $amount, string $currency, string $account, bool $livemode): ?PaymentIntentState
        {
            return null;
        }

        public function refundsForCharge(string $chargeId, string $account, bool $livemode): array
        {
            return $this->refunds;
        }

        public function requestRefund(
            ChargeFacts $capture,
            string $key,
            ?int $amount,
            bool $reverse,
            bool $refundFee,
            bool $legacyIntentRequest = false,
        ): RefundFacts {
            throw new RuntimeException('Not used in quarantine tests.');
        }
    };
}

function frqSeedInboxEvent(array $overrides = []): StripeWebhookEvent
{
    $facts = $overrides['financial_facts'] ?? [
        'id' => 'pi_' . Str::random(12),
        'account' => 'platform',
        'livemode' => false,
    ];
    unset($overrides['financial_facts']);
    $json = json_encode($facts, JSON_THROW_ON_ERROR);

    return StripeWebhookEvent::create(array_merge([
        'stripe_event_id' => 'evt_' . Str::random(16),
        'event_type' => 'payment_intent.succeeded',
        'processing_status' => StripeWebhookEvent::STATUS_RECEIVED,
        'payload_hash' => hash('sha256', $json),
        'raw_payload' => $json,
        'financial_facts' => $facts,
        'reconcile_attempts' => 0,
        'created_at' => now(),
    ], $overrides));
}

function frqDriveToAttempt(ReconcileStripeFinancialEvents $reconciler, StripeWebhookEvent $event, int $attempts): StripeWebhookEvent
{
    for ($i = 0; $i < $attempts; $i++) {
        StripeWebhookEvent::query()->whereKey($event->id)->update(['reconcile_due_at' => now()->subSecond()]);
        $reconciler->process($event->id);
    }

    return $event->fresh();
}

function frqSeedPartnerAndTour(): array
{
    $owner = User::factory()->partner()->create(['status' => 'active']);
    $partner = Partner::create([
        'user_id' => $owner->id,
        'role' => 'partner',
        'onboarding_status' => 'approved',
        'is_active' => true,
    ]);
    $category = Category::firstOrCreate(
        ['slug' => 'frq-cat'],
        ['name' => 'FRQ Category', 'is_active' => true, 'display_order' => 1],
    );
    $tour = Tour::create([
        'partner_id' => $partner->id,
        'category_id' => $category->id,
        'slug' => 'frq-tour-' . Str::random(8),
        'location' => 'Rome',
        'duration_minutes' => 120,
        'duration_label' => '2 hours',
        'group_size_min' => 1,
        'group_size_max' => 10,
        'price_amount' => 10000,
        'status' => 'published',
    ]);

    return [$owner, $partner, $tour];
}

function frqAdminWithFlag(bool $granted = true, string $status = 'active'): User
{
    $admin = User::factory()->admin()->create(['status' => $status]);
    $admin->adminPermission()->create([
        'flags' => [AdminAuthorizationService::RELEASE_FINANCIAL_RECOVERY_QUARANTINE => $granted],
    ]);

    return $admin->fresh('adminPermission');
}

it('quarantines unresolved events according to failure-class retry bounds and stops retrying', function (): void {
    app()->instance(PaymentRecoveryGateway::class, frqFakeGateway(null));
    $reconciler = app(ReconcileStripeFinancialEvents::class);

    // 1) permanent_data (max 1): invalid provider scope.
    $permanent = frqSeedInboxEvent([
        'financial_facts' => ['id' => 'pi_bad_scope'],
    ]);
    $permanent = frqDriveToAttempt($reconciler, $permanent, 1);
    expect($permanent->processing_status)->toBe(StripeWebhookEvent::STATUS_QUARANTINED)
        ->and($permanent->reconcile_attempts)->toBe(1)
        ->and($permanent->quarantine_class)->toBe(ReconcileStripeFinancialEvents::CLASS_PERMANENT_DATA)
        ->and($permanent->quarantine_reason)->toBe('provider_scope_unresolved')
        ->and($permanent->reconcile_due_at)->toBeNull()
        ->and($permanent->quarantined_at)->not->toBeNull();
    expect(GovernanceAuditLog::where('action', 'financial_recovery.quarantined')
        ->where('target_type', 'stripe_webhook_event')
        ->where('target_id', $permanent->id)
        ->exists())->toBeTrue();

    // 2) provider_evidence (max 5): capture facts unavailable.
    $evidence = frqSeedInboxEvent();
    for ($attempt = 1; $attempt <= 4; $attempt++) {
        $evidence = frqDriveToAttempt($reconciler, $evidence, 1);
        expect($evidence->processing_status)->toBe(StripeWebhookEvent::STATUS_UNRESOLVED)
            ->and($evidence->reconcile_attempts)->toBe($attempt)
            ->and($evidence->quarantined_at)->toBeNull()
            ->and($evidence->reconcile_due_at)->not->toBeNull();
    }
    $evidence = frqDriveToAttempt($reconciler, $evidence, 1);
    expect($evidence->processing_status)->toBe(StripeWebhookEvent::STATUS_QUARANTINED)
        ->and($evidence->reconcile_attempts)->toBe(5)
        ->and($evidence->quarantine_class)->toBe(ReconcileStripeFinancialEvents::CLASS_PROVIDER_EVIDENCE)
        ->and($evidence->quarantine_reason)->toBe('capture_facts_unavailable')
        ->and($evidence->reconcile_due_at)->toBeNull();

    // Further recoverPending() and direct process() calls do not retry or increment attempts.
    expect($reconciler->recoverPending())->toBe(0);
    $reconciler->process($evidence->id);
    $reconciler->process($permanent->id);
    expect($evidence->fresh()->reconcile_attempts)->toBe(5)
        ->and($permanent->fresh()->reconcile_attempts)->toBe(1);

    // 3) association_mismatch (max 3): capture retrieved but no matching local Payment row.
    $unmatchedCapture = new ChargeFacts('ch_unmatched_1', 'pi_unmatched_1', 10000, 'EUR', 'platform', false);
    app()->instance(PaymentRecoveryGateway::class, frqFakeGateway($unmatchedCapture));
    $assocReconciler = app(ReconcileStripeFinancialEvents::class);
    $mismatch = frqSeedInboxEvent([
        'financial_facts' => ['id' => 'pi_unmatched_1', 'account' => 'platform', 'livemode' => false],
    ]);
    $mismatch = frqDriveToAttempt($assocReconciler, $mismatch, 2);
    expect($mismatch->processing_status)->toBe(StripeWebhookEvent::STATUS_UNRESOLVED)
        ->and($mismatch->reconcile_attempts)->toBe(2);
    $mismatch = frqDriveToAttempt($assocReconciler, $mismatch, 1);
    expect($mismatch->processing_status)->toBe(StripeWebhookEvent::STATUS_QUARANTINED)
        ->and($mismatch->reconcile_attempts)->toBe(3)
        ->and($mismatch->quarantine_class)->toBe(ReconcileStripeFinancialEvents::CLASS_ASSOCIATION_MISMATCH)
        ->and($mismatch->quarantine_reason)->toBe('capture_payment_unresolved');

    // 4) transient (max 12): refund still pending.
    $pendingRefund = new RefundFacts('re_pend_1', 'ch_pend_1', 'pi_pend_1', 5000, 'EUR', 'platform', false, 'pending');
    app()->instance(PaymentRecoveryGateway::class, frqFakeGateway(null, [$pendingRefund]));
    $transientReconciler = app(ReconcileStripeFinancialEvents::class);
    $transient = frqSeedInboxEvent([
        'event_type' => 'charge.refunded',
        'financial_facts' => ['id' => 'ch_pend_1', 'account' => 'platform', 'livemode' => false],
    ]);
    $transient = frqDriveToAttempt($transientReconciler, $transient, 11);
    expect($transient->processing_status)->toBe(StripeWebhookEvent::STATUS_UNRESOLVED)
        ->and($transient->reconcile_attempts)->toBe(11);
    $transient = frqDriveToAttempt($transientReconciler, $transient, 1);
    expect($transient->processing_status)->toBe(StripeWebhookEvent::STATUS_QUARANTINED)
        ->and($transient->reconcile_attempts)->toBe(12)
        ->and($transient->quarantine_class)->toBe(ReconcileStripeFinancialEvents::CLASS_TRANSIENT)
        ->and($transient->quarantine_reason)->toBe('refund_pending');

    // Unknown failure reason fails closed into association_mismatch (3 attempts).
    expect(ReconcileStripeFinancialEvents::retryPolicyFor('unexpected_reason_code'))->toBe([
        'class' => ReconcileStripeFinancialEvents::CLASS_ASSOCIATION_MISMATCH,
        'max_attempts' => 3,
    ]);
});

it('preserves eight historical charge gaps, quarantines them, and excludes them from verified totals under B6 D1/D7', function (): void {
    [, $partner, $tour] = frqSeedPartnerAndTour();
    $traveler = User::factory()->traveler()->create(['status' => 'active']);
    $recordedAt = '2026-12-15 10:00:00';
    $paymentIds = [];
    $bookings = [];

    for ($i = 0; $i < 8; $i++) {
        $booking = Booking::create([
            'reference' => Booking::generateReference(),
            'traveler_id' => $traveler->id,
            'tour_id' => $tour->id,
            'accepted_partner_id' => $partner->id,
            'tour_date' => '2026-12-28',
            'participant_count' => 1,
            'price_per_person' => 10000,
            'total_price' => 10000,
            'currency' => 'EUR',
            'status' => Booking::STATUS_CONFIRMED,
            'locale' => 'en',
        ]);
        $payment = Payment::create([
            'booking_id' => $booking->id,
            'stripe_payment_intent_id' => 'pi_hist_gap_' . $i,
            'type' => 'charge',
            'amount' => 10000,
            'currency' => 'EUR',
            'status' => 'succeeded',
            'metadata' => ['provider_account' => 'platform', 'livemode' => false],
            'created_at' => $recordedAt,
            'updated_at' => $recordedAt,
        ]);
        DB::table('financial_ledger_entries')->insert([
            'booking_id' => $booking->id,
            'payment_id' => $payment->id,
            'entry_type' => 'debit',
            'amount' => 10000,
            'currency' => 'EUR',
            'actor' => 'system',
            'description' => 'Corroborated legacy charge',
            'created_at' => $recordedAt,
        ]);
        $paymentIds[] = $payment->id;
        $bookings[] = $booking;
    }

    app()->instance(PaymentRecoveryGateway::class, frqFakeGateway(null));
    $reconciler = app(ReconcileStripeFinancialEvents::class);

    // Run 5 bounded attempts across the 8 discovered orphan local-capture events.
    for ($attempt = 1; $attempt <= 5; $attempt++) {
        StripeWebhookEvent::query()->update(['reconcile_due_at' => now()->subSecond()]);
        expect($reconciler->recoverPending())->toBe(8);
    }

    // Subsequent runs discover zero duplicates and process zero quarantined rows.
    expect($reconciler->recoverPending())->toBe(0);
    expect(StripeWebhookEvent::query()->count())->toBe(8);
    expect(StripeWebhookEvent::query()
        ->where('processing_status', StripeWebhookEvent::STATUS_QUARANTINED)
        ->whereNotNull('quarantined_at')
        ->where('reconcile_attempts', 5)
        ->where('unresolved_reason', 'capture_facts_unavailable')
        ->whereNotNull('financial_facts')
        ->count())->toBe(8);
    expect(FinancialEffect::query()->count())->toBe(0);
    expect(Payment::query()->whereIn('id', $paymentIds)->count())->toBe(8);
    expect(DB::table('financial_ledger_entries')->whereIn('payment_id', $paymentIds)->count())->toBe(8);
    expect(BookingNotificationIntent::query()
        ->where('purpose', BookingNotificationIntent::ADMINISTRATOR_ALERT)
        ->where('alert_reason', 'capture_facts_unavailable')
        ->whereNull('sent_at')
        ->count())->toBe(8);
    expect(BookingNotificationIntent::query()
        ->where('purpose', BookingNotificationIntent::ADMINISTRATOR_ALERT)
        ->where('alert_reason', 'recovery_quarantined')
        ->whereNull('sent_at')
        ->count())->toBe(8);

    // B6 D1/D7 projection excludes quarantined evidence from verified totals and marks incomplete.
    $projection = app(PartnerFinanceProjectionService::class);
    $summary = $projection->summary(
        $partner,
        CarbonImmutable::parse('2026-12-01T00:00:00Z'),
        CarbonImmutable::parse('2027-01-01T00:00:00Z'),
    );
    expect($summary['data']['coverage'])->toBe('incomplete')
        ->and($summary['data']['coverage_reasons'])->toContain('unresolved_recovery_event')
        ->and($summary['data']['currencies'])->toHaveCount(1)
        ->and($summary['data']['currencies'][0]['currency'])->toBe('EUR')
        ->and($summary['data']['currencies'][0]['customer_payments']['verified_minor'])->toBe('0')
        ->and($summary['data']['currencies'][0]['customer_payments']['legacy_recorded_minor'])->toBe('80000')
        ->and($summary['data']['currencies'][0]['completed_refunds']['verified_minor'])->toBe('0')
        ->and($summary['data']['currencies'][0]['completed_refunds']['legacy_recorded_minor'])->toBe('0');

    $detail = $projection->bookingFinance($partner, $bookings[0]->reference);
    expect($detail)->not->toBeNull()
        ->and($detail['data']['coverage'])->toBe('incomplete')
        ->and($detail['data']['coverage_reasons'])->toContain('unresolved_recovery_event')
        ->and($detail['data']['currencies'][0]['customer_payments']['verified_minor'])->toBe('0')
        ->and($detail['data']['currencies'][0]['completed_refunds']['verified_minor'])->toBe('0');
});

it('excludes quarantined refund events from completed verified refund totals', function (): void {
    [, $partner, $tour] = frqSeedPartnerAndTour();
    $traveler = User::factory()->traveler()->create(['status' => 'active']);
    $booking = Booking::create([
        'reference' => Booking::generateReference(),
        'traveler_id' => $traveler->id,
        'tour_id' => $tour->id,
        'accepted_partner_id' => $partner->id,
        'tour_date' => '2026-12-28',
        'participant_count' => 1,
        'price_per_person' => 10000,
        'total_price' => 10000,
        'currency' => 'EUR',
        'status' => Booking::STATUS_CONFIRMED,
        'locale' => 'en',
    ]);
    $chargePayment = Payment::create([
        'booking_id' => $booking->id,
        'stripe_payment_intent_id' => 'pi_ref_q_1',
        'type' => 'charge',
        'amount' => 10000,
        'currency' => 'EUR',
        'status' => 'succeeded',
        'metadata' => ['provider_account' => 'platform', 'livemode' => false],
    ]);
    $ledgerId = DB::table('financial_ledger_entries')->insertGetId([
        'booking_id' => $booking->id,
        'payment_id' => $chargePayment->id,
        'entry_type' => 'debit',
        'amount' => 10000,
        'currency' => 'EUR',
        'actor' => 'system',
        'description' => 'Verified charge',
        'created_at' => '2026-12-15 10:00:00',
    ]);
    FinancialEffect::create([
        'provider_account' => 'platform',
        'livemode' => false,
        'type' => FinancialEffect::TYPE_CHARGE,
        'provider_id' => 'ch_ref_q_1',
        'payment_intent_id' => 'pi_ref_q_1',
        'booking_id' => $booking->id,
        'payment_id' => $chargePayment->id,
        'ledger_entry_id' => $ledgerId,
        'amount' => 10000,
        'currency' => 'EUR',
        'recorded_at' => '2026-12-15 10:00:00',
    ]);

    app()->instance(PaymentRecoveryGateway::class, frqFakeGateway(null, []));
    $refundEvent = frqSeedInboxEvent([
        'event_type' => 'charge.refunded',
        'financial_facts' => ['id' => 'ch_ref_q_1', 'account' => 'platform', 'livemode' => false],
    ]);
    $refundEvent = frqDriveToAttempt(app(ReconcileStripeFinancialEvents::class), $refundEvent, 5);
    expect($refundEvent->processing_status)->toBe(StripeWebhookEvent::STATUS_QUARANTINED)
        ->and($refundEvent->quarantine_reason)->toBe('refund_facts_unavailable');
    expect(FinancialEffect::query()->where('type', FinancialEffect::TYPE_REFUND)->count())->toBe(0);

    $detail = app(PartnerFinanceProjectionService::class)->bookingFinance($partner, $booking->reference);
    expect($detail['data']['coverage'])->toBe('incomplete')
        ->and($detail['data']['coverage_reasons'])->toContain('unresolved_recovery_event')
        ->and($detail['data']['currencies'][0]['customer_payments']['verified_minor'])->toBe('10000')
        ->and($detail['data']['currencies'][0]['completed_refunds']['verified_minor'])->toBe('0');
});

it('enforces explicit authorization, atomic audit, and safe release lifecycle', function (): void {
    app()->instance(PaymentRecoveryGateway::class, frqFakeGateway(null));
    $reconciler = app(ReconcileStripeFinancialEvents::class);

    $event = frqSeedInboxEvent([
        'financial_facts' => ['id' => 'pi_rel_1', 'account' => 'platform', 'livemode' => false],
        'raw_payload' => '{"id":"evt_secret","secret":"do-not-expose"}',
    ]);
    $event = frqDriveToAttempt($reconciler, $event, 5);
    expect($event->processing_status)->toBe(StripeWebhookEvent::STATUS_QUARANTINED);

    // Unauthenticated -> 401.
    $this->getJson('/api/admin/financial-recovery/quarantine')->assertUnauthorized();
    $this->postJson("/api/admin/financial-recovery/quarantine/{$event->id}/release", [
        'reason' => 'Provider evidence restored after outage',
    ])->assertUnauthorized();

    // Traveler, partner, ordinary admin, and suspended admin -> 403.
    $traveler = User::factory()->traveler()->create(['status' => 'active']);
    $partner = User::factory()->partner()->create(['status' => 'active']);
    $ordinaryAdmin = frqAdminWithFlag(false);
    $suspendedAdmin = frqAdminWithFlag(true, 'suspended');
    foreach ([$traveler, $partner, $ordinaryAdmin, $suspendedAdmin] as $denied) {
        $this->actingAs($denied, 'sanctum')
            ->getJson('/api/admin/financial-recovery/quarantine')
            ->assertForbidden();
        $this->actingAs($denied, 'sanctum')
            ->postJson("/api/admin/financial-recovery/quarantine/{$event->id}/release", [
                'reason' => 'Provider evidence restored after outage',
            ])
            ->assertForbidden();
    }

    $authorizedAdmin = frqAdminWithFlag(true);

    // List returns safe metadata only with private, no-store header.
    $listRes = $this->actingAs($authorizedAdmin, 'sanctum')
        ->getJson('/api/admin/financial-recovery/quarantine')
        ->assertOk();
    expect($listRes->headers->get('Cache-Control'))->toContain('no-store', 'private');
    expect($listRes->getContent())->not->toContain('do-not-expose', 'raw_payload', 'financial_facts');
    expect($listRes->json('data.0.id'))->toBe($event->id);

    // Validation failure -> 422.
    $this->actingAs($authorizedAdmin, 'sanctum')
        ->postJson("/api/admin/financial-recovery/quarantine/{$event->id}/release", ['reason' => 'short'])
        ->assertStatus(422);

    // Audit veto (creating returning false) rolls back the release atomically.
    $creatingEvent = 'eloquent.creating: ' . GovernanceAuditLog::class;
    GovernanceAuditLog::creating(static fn (): bool => false);
    try {
        $this->actingAs($authorizedAdmin, 'sanctum')
            ->postJson("/api/admin/financial-recovery/quarantine/{$event->id}/release", [
                'reason' => 'Retrying after verifying provider incident resolution',
            ])
            ->assertStatus(500);
    } finally {
        GovernanceAuditLog::getEventDispatcher()->forget($creatingEvent);
    }
    expect($event->fresh()->isQuarantined())->toBeTrue()
        ->and($event->fresh()->quarantine_release_count)->toBe(0);

    // Audit exception also rolls back the release atomically.
    GovernanceAuditLog::creating(static function (): void {
        throw new RuntimeException('Audit sink unavailable');
    });
    try {
        $this->actingAs($authorizedAdmin, 'sanctum')
            ->postJson("/api/admin/financial-recovery/quarantine/{$event->id}/release", [
                'reason' => 'Retrying after verifying provider incident resolution',
            ])
            ->assertStatus(500);
    } finally {
        GovernanceAuditLog::getEventDispatcher()->forget($creatingEvent);
    }
    expect($event->fresh()->isQuarantined())->toBeTrue()
        ->and($event->fresh()->quarantine_release_count)->toBe(0);

    // Legitimate release succeeds, audits, and resets only the retry budget floor.
    $releaseReason = 'Provider outage cleared; authorizing bounded retry window';
    $releaseRes = $this->actingAs($authorizedAdmin, 'sanctum')
        ->postJson("/api/admin/financial-recovery/quarantine/{$event->id}/release", [
            'reason' => $releaseReason,
        ])
        ->assertOk();
    expect($releaseRes->headers->get('Cache-Control'))->toContain('no-store', 'private');
    $released = $event->fresh();
    expect($released->processing_status)->toBe(StripeWebhookEvent::STATUS_UNRESOLVED)
        ->and($released->quarantined_at)->toBeNull()
        ->and($released->quarantine_released_by_user_id)->toBe($authorizedAdmin->id)
        ->and($released->quarantine_release_count)->toBe(1)
        ->and($released->quarantine_attempt_floor)->toBe(5)
        ->and($released->reconcile_attempts)->toBe(5)
        ->and($released->unresolved_reason)->toBe('capture_facts_unavailable')
        ->and($released->raw_payload)->toBe('{"id":"evt_secret","secret":"do-not-expose"}');

    $auditLog = GovernanceAuditLog::query()
        ->where('action', 'financial_recovery.quarantine_released')
        ->where('target_type', 'stripe_webhook_event')
        ->where('target_id', $event->id)
        ->first();
    expect($auditLog)->not->toBeNull()
        ->and($auditLog->actor_id)->toBe($authorizedAdmin->id)
        ->and($auditLog->metadata['reason'])->toBe($releaseReason);

    // Releasing a non-quarantined event -> 409.
    $this->actingAs($authorizedAdmin, 'sanctum')
        ->postJson("/api/admin/financial-recovery/quarantine/{$event->id}/release", [
            'reason' => 'Duplicate release attempt should conflict',
        ])
        ->assertStatus(409);

    // If provider evidence stays missing, it gets a fresh 5-attempt budget then re-quarantines at 10.
    $released = frqDriveToAttempt($reconciler, $released, 4);
    expect($released->processing_status)->toBe(StripeWebhookEvent::STATUS_UNRESOLVED)
        ->and($released->reconcile_attempts)->toBe(9);
    $released = frqDriveToAttempt($reconciler, $released, 1);
    expect($released->processing_status)->toBe(StripeWebhookEvent::STATUS_QUARANTINED)
        ->and($released->reconcile_attempts)->toBe(10);

    // Second release followed by available evidence reconciles cleanly to processed.
    [, $partner, $tour] = frqSeedPartnerAndTour();
    $traveler2 = User::factory()->traveler()->create(['status' => 'active']);
    $booking = Booking::create([
        'reference' => Booking::generateReference(),
        'traveler_id' => $traveler2->id,
        'tour_id' => $tour->id,
        'accepted_partner_id' => $partner->id,
        'tour_date' => '2026-12-29',
        'participant_count' => 1,
        'price_per_person' => 10000,
        'total_price' => 10000,
        'currency' => 'EUR',
        'status' => Booking::STATUS_PENDING_PAYMENT,
        'pending_expires_at' => now()->addHour(),
        'locale' => 'en',
    ]);
    Payment::create([
        'booking_id' => $booking->id,
        'stripe_payment_intent_id' => 'pi_rel_1',
        'type' => 'charge',
        'amount' => 10000,
        'currency' => 'EUR',
        'status' => 'pending',
        'metadata' => ['provider_account' => 'platform', 'livemode' => false],
    ]);

    $this->actingAs($authorizedAdmin, 'sanctum')
        ->postJson("/api/admin/financial-recovery/quarantine/{$released->id}/release", [
            'reason' => 'Confirmed provider charge now available for reconciliation',
        ])
        ->assertOk();

    app()->instance(PaymentRecoveryGateway::class, frqFakeGateway(
        new ChargeFacts('ch_rel_1', 'pi_rel_1', 10000, 'EUR', 'platform', false),
    ));
    $resolved = frqDriveToAttempt(app(ReconcileStripeFinancialEvents::class), $released->fresh(), 1);
    expect($resolved->processing_status)->toBe(StripeWebhookEvent::STATUS_PROCESSED)
        ->and($resolved->reconciled_at)->not->toBeNull()
        ->and($resolved->quarantined_at)->toBeNull()
        ->and($resolved->quarantine_release_count)->toBe(2)
        ->and($resolved->reconcile_attempts)->toBe(11);
});

it('refuses to roll back quarantine migration when quarantined evidence exists', function (): void {
    $migration = require database_path('migrations/2026_12_27_000001_add_stripe_financial_inbox_quarantine.php');

    frqSeedInboxEvent([
        'processing_status' => StripeWebhookEvent::STATUS_QUARANTINED,
        'quarantined_at' => now(),
        'quarantine_reason' => 'capture_facts_unavailable',
        'quarantine_class' => ReconcileStripeFinancialEvents::CLASS_PROVIDER_EVIDENCE,
    ]);

    expect(fn () => $migration->down())->toThrow(RuntimeException::class);
    expect(DB::getSchemaBuilder()->hasColumn('stripe_webhook_events', 'quarantined_at'))->toBeTrue();
});
