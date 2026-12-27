<?php

use App\Domains\Booking\Models\Booking;
use App\Domains\Payment\DTOs\ChargeFacts;
use App\Domains\Payment\DTOs\RefundFacts;
use App\Domains\Payment\Exceptions\UnresolvedFinancialEffect;
use App\Domains\Payment\Models\FinancialEffect;
use App\Domains\Payment\Models\FinancialLedgerEntry;
use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Models\RefundCommand;
use App\Domains\Payment\Services\LedgerService;
use App\Models\Category;
use App\Models\Tour;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Spec019TranslationProcess;

uses(RefreshDatabase::class);

function verifiedEffectPayment(Tour $tour): Payment
{
    $booking = Booking::create([
        'reference' => Booking::generateReference(),
        'traveler_id' => User::factory()->traveler()->create()->id,
        'tour_id' => $tour->id,
        'accepted_partner_id' => $tour->partner_id,
        'tour_date' => now()->addDays(7)->toDateString(),
        'participant_count' => 2,
        'price_per_person' => 5000,
        'total_price' => 10000,
        'currency' => 'EUR',
        'status' => Booking::STATUS_PENDING_PAYMENT,
        'idempotency_key' => (string) Str::uuid(),
        'locale' => 'en',
    ]);

    return Payment::create([
        'booking_id' => $booking->id,
        'stripe_payment_intent_id' => 'pi_verified_' . uniqid(),
        'type' => 'charge',
        'amount' => 10000,
        'currency' => 'EUR',
        'status' => 'pending',
    ]);
}

function verifiedEffectTour(): Tour
{
    $category = Category::create(['slug' => 'verified-finance-' . uniqid(), 'name' => 'Verified finance']);

    return Tour::create([
        'partner_id' => makePartner()->id,
        'category_id' => $category->id,
        'slug' => 'verified-finance-tour-' . uniqid(),
        'location' => 'Rome, Italy',
        'duration_minutes' => 120,
        'duration_label' => '2 hours',
        'group_size_min' => 1,
        'group_size_max' => 10,
        'price_amount' => 5000,
        'status' => 'published',
    ]);
}

it('records the actual scoped charge once without rewriting the quoted payment', function () {
    $ledger = app(LedgerService::class);
    $payment = verifiedEffectPayment(verifiedEffectTour());
    $capture = new ChargeFacts('ch_verified_actual', $payment->stripe_payment_intent_id, 9500, 'eur', 'platform', false);

    $effect = $ledger->recordVerifiedCharge($payment, $capture);
    expect($ledger->recordVerifiedCharge($payment, $capture)->id)->toBe($effect->id)
        ->and($effect->ledgerEntry->amount)->toBe(9500)
        ->and($effect->ledgerEntry->currency)->toBe('EUR')
        ->and($payment->fresh()->amount)->toBe(10000);

    expect(fn () => $ledger->recordVerifiedCharge($payment, new ChargeFacts(
        $capture->id, $capture->paymentIntentId, 9600, 'EUR', 'platform', false,
    )))->toThrow(UnresolvedFinancialEffect::class, 'provider_effect_conflict');
    expect(fn () => $ledger->recordVerifiedCharge($payment, new ChargeFacts(
        'ch_conflicting_intent', $capture->paymentIntentId, 9500, 'EUR', 'platform', false,
    )))->toThrow(UnresolvedFinancialEffect::class, 'provider_effect_conflict');
    expect(FinancialLedgerEntry::where('booking_id', $payment->booking_id)->count())->toBe(1);
});

it('keeps each successful partial separate and requires a matching captured debit', function () {
    $ledger = app(LedgerService::class);
    $tour = verifiedEffectTour();
    $payment = verifiedEffectPayment($tour);
    $firstRefund = new RefundFacts('re_verified_one', 'ch_verified_parts', $payment->stripe_payment_intent_id, 2000, 'EUR', 'platform', false, 'succeeded');
    $pendingRefund = new RefundFacts('re_pending', 'ch_verified_parts', $payment->stripe_payment_intent_id, 1000, 'EUR', 'platform', false, 'pending');

    expect(fn () => $ledger->recordVerifiedRefund($payment, $firstRefund))->toThrow(UnresolvedFinancialEffect::class, 'refund_requires_matching_verified_charge');
    expect(fn () => $ledger->recordVerifiedRefund($payment, $pendingRefund))->toThrow(UnresolvedFinancialEffect::class, 'refund_not_succeeded');

    $capture = new ChargeFacts('ch_verified_parts', $payment->stripe_payment_intent_id, 9500, 'EUR', 'platform', false);
    $charge = $ledger->recordVerifiedCharge($payment, $capture);
    $first = $ledger->recordVerifiedRefund($payment, $firstRefund);
    $second = $ledger->recordVerifiedRefund($payment, new RefundFacts(
        're_verified_two', $capture->id, $capture->paymentIntentId, 3000, 'EUR', 'platform', false, 'succeeded',
    ));

    expect($ledger->recordVerifiedRefund($payment, $firstRefund)->id)->toBe($first->id)
        ->and($first->charge_effect_id)->toBe($charge->id)
        ->and($second->charge_effect_id)->toBe($charge->id)
        ->and($second->payment_id)->not->toBe($first->payment_id)
        ->and($first->ledgerEntry->amount)->toBe(2000)
        ->and($second->ledgerEntry->amount)->toBe(3000)
        ->and(FinancialLedgerEntry::where('booking_id', $payment->booking_id)->count())->toBe(3);

    expect(fn () => $ledger->recordVerifiedRefund($payment, new RefundFacts(
        're_over_capture', $capture->id, $capture->paymentIntentId, 4501, 'EUR', 'platform', false, 'succeeded',
    )))->toThrow(UnresolvedFinancialEffect::class, 'refund_exceeds_verified_charge');

    $payment->update(['status' => 'disputed']);
    $this->actingAs($tour->partnerRecord->user)->getJson('/api/partner/financial-summary?tour_slug=' . $tour->slug)
        ->assertOk()
        ->assertJsonPath('data.total_revenue.amount', 9500)
        ->assertJsonPath('data.total_refunds.amount', 5000)
        ->assertJsonPath('data.net_revenue.amount', 4500)
        ->assertJsonPath('data.booking_count', 1)
        ->assertJsonPath('data.refund_count', 2);
});

it('adopts exact historical effects without changing their original append-only entries', function () {
    $ledger = app(LedgerService::class);
    $payment = verifiedEffectPayment(verifiedEffectTour());
    $ledger->recordCharge($payment);
    $refund = Payment::create([
        'booking_id' => $payment->booking_id,
        'stripe_payment_intent_id' => $payment->stripe_payment_intent_id . '_refund',
        'stripe_refund_id' => 're_verified_historical',
        'type' => 'refund',
        'amount' => 2500,
        'currency' => 'EUR',
        'status' => 'refunded',
    ]);
    $ledger->recordRefund($refund);
    $before = FinancialLedgerEntry::where('booking_id', $payment->booking_id)->orderBy('id')->get()->map->getRawOriginal()->all();
    $capture = new ChargeFacts('ch_verified_historical', $payment->stripe_payment_intent_id, 10000, 'EUR', 'platform', false);

    expect(fn () => $ledger->recordVerifiedCharge($payment, new ChargeFacts(
        $capture->id, $capture->paymentIntentId, 9000, 'EUR', 'platform', false,
    )))->toThrow(UnresolvedFinancialEffect::class, 'historical_ledger_association_conflict');

    expect($ledger->recordVerifiedCharge($payment, $capture)->ledger_entry_id)->toBe($before[0]['id']);
    $effect = $ledger->recordVerifiedRefund($payment, new RefundFacts(
        $refund->stripe_refund_id, $capture->id, $capture->paymentIntentId, 2500, 'EUR', 'platform', false, 'succeeded',
    ));
    expect($effect->ledger_entry_id)->toBe($before[1]['id'])
        ->and(FinancialLedgerEntry::where('booking_id', $payment->booking_id)->orderBy('id')->get()->map->getRawOriginal()->all())->toBe($before);
});

it('scopes provider financial identities by both account and mode', function () {
    $ledger = app(LedgerService::class);
    $tour = verifiedEffectTour();
    foreach ([['platform', false], ['platform', true], ['acct_secondary', false]] as [$account, $livemode]) {
        $payment = verifiedEffectPayment($tour);
        $capture = new ChargeFacts('ch_scoped_shared', $payment->stripe_payment_intent_id, 10000, 'EUR', $account, $livemode);
        $ledger->recordVerifiedCharge($payment, $capture);
        $ledger->recordVerifiedRefund($payment, new RefundFacts(
            're_scoped_shared', $capture->id, $capture->paymentIntentId, 1000, 'EUR', $account, $livemode, 'succeeded',
        ));
    }

    expect(FinancialEffect::where('provider_id', 'ch_scoped_shared')->count())->toBe(3)
        ->and(FinancialEffect::where('provider_id', 're_scoped_shared')->count())->toBe(3);
});

it('serializes competing PostgreSQL financial workers under the booking lock', function (string $scenario) {
    $previousConnection = DB::getDefaultConnection();
    config()->set('database.connections.verified_effect_race', config('database.connections.pgsql'));
    DB::setDefaultConnection('verified_effect_race');
    $directory = sys_get_temp_dir() . '/verified-effect-race-' . uniqid();
    mkdir($directory, 0700);
    $providerId = 'ch_race_' . uniqid();
    $label = 'verified-' . uniqid();
    $tour = null;
    $payments = $workers = [];

    try {
        $identity = DB::selectOne('select current_database() as db, current_user as usr');
        expect($identity->db)->toBe('bookly_test')->and($identity->usr)->toBe('bookly_test');

        $tour = verifiedEffectTour();
        $payments[] = verifiedEffectPayment($tour);
        $payments[] = $scenario === 'other-booking' ? verifiedEffectPayment($tour) : $payments[0];
        $bookingIds = array_unique(array_map(fn (Payment $payment): int => $payment->booking_id, $payments));
        $deadline = now()->addMinutes(15)->startOfSecond();
        if ($scenario === 'deadline') {
            Booking::whereKey($bookingIds)->update(['pending_expires_at' => $deadline]);
        } elseif ($scenario === 'refund') {
            $payment = $payments[0];
            app(LedgerService::class)->recordVerifiedCharge($payment, new ChargeFacts(
                $providerId, $payment->stripe_payment_intent_id, $payment->amount, $payment->currency, 'platform', false,
            ));
        }

        DB::beginTransaction();
        Booking::whereIn('id', $bookingIds)->orderBy('id')->lockForUpdate()->get();
        foreach ($payments as $index => $payment) {
            $operation = match ($scenario) {
                'refund' => 'refund',
                'deadline' => $index === 0 ? 'confirm' : 'expire',
                default => 'charge',
            };
            $workers[] = Spec019TranslationProcess::spawn(
                base_path('tests/Support/FinancialEffectWorker.php'),
                [(string) $payment->id, $providerId, $label, $operation, $deadline->toIso8601String()],
                "$directory/out-$index", "$directory/err-$index", "Verified effect worker $index",
            );
        }
        for ($attempt = 0; $attempt < 200; $attempt++) {
            DB::selectOne('select pg_stat_clear_snapshot()');
            $blocked = (int) DB::selectOne(
                'select count(*) as count from pg_stat_activity where application_name = ? and cardinality(pg_blocking_pids(pid)) > 0',
                [$label],
            )->count;
            if ($blocked === count($workers)) {
                break;
            }
            usleep(50_000);
        }
        expect($blocked)->toBe(count($workers), implode("\n", array_map(
            fn (int $index): string => (string) file_get_contents("$directory/err-$index"), array_keys($workers),
        )));
        DB::commit();

        $outputs = [];
        foreach ($workers as $index => $worker) {
            expect($worker->waitExit(30))->toBe(0, (string) file_get_contents("$directory/err-$index"));
            $outputs[] = trim((string) file_get_contents("$directory/out-$index"));
        }
        $effect = FinancialEffect::where('provider_id', $scenario === 'refund' ? 're_' . $providerId : $providerId)->sole();
        if ($scenario === 'deadline') {
            $booking = Booking::findOrFail($payments[0]->booking_id);
            expect($outputs)->toBe(['capture-disposed', 'expiry-completed'])
                ->and($booking->status)->toBe(Booking::STATUS_EXPIRED)
                ->and($booking->pending_expires_at->equalTo($deadline))->toBeTrue()
                ->and($booking->confirmed_charge_effect_id)->toBeNull()
                ->and(RefundCommand::where('booking_id', $booking->id)->count())->toBe(1);
        } elseif ($scenario === 'other-booking') {
            expect($outputs)->toContain('effect:' . $effect->id);
            expect($outputs)->toContain('unresolved:provider_effect_conflict');
        } else {
            expect($outputs)->toBe(array_fill(0, 2, 'effect:' . $effect->id));
        }
        expect(FinancialLedgerEntry::whereIn('booking_id', $bookingIds)->count())->toBe($scenario === 'refund' ? 2 : 1);
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        foreach ($workers as $worker) {
            $worker->close();
        }
        if ($tour !== null) {
            $bookings = Booking::where('tour_id', $tour->id)->get();
            $ids = $bookings->modelKeys();
            DB::table('booking_notification_intents')->whereIn('booking_id', $ids)->delete();
            DB::table('booking_audit_logs')->whereIn('booking_id', $ids)->delete();
            DB::table('refund_commands')->whereIn('booking_id', $ids)->delete();
            DB::table('provider_effects')->whereIn('booking_id', $ids)->where('type', 'refund')->delete();
            DB::table('provider_effects')->whereIn('booking_id', $ids)->delete();
            DB::table('financial_ledger_entries')->whereIn('booking_id', $ids)->delete();
            DB::table('payments')->whereIn('booking_id', $ids)->delete();
            DB::table('bookings')->whereIn('id', $ids)->delete();
            $partner = $tour->partnerRecord;
            $category = $tour->category;
            $tour->delete();
            $partner->delete();
            $category->delete();
            User::whereIn('id', $bookings->pluck('traveler_id')->push($partner->user_id))->delete();
        }
        foreach (glob("$directory/*") as $file) {
            unlink($file);
        }
        rmdir($directory);
        DB::setDefaultConnection($previousConnection);
        DB::purge('verified_effect_race');
    }
})->with([
    'same capture binding' => 'same-booking',
    'other booking competing for the capture identity' => 'other-booking',
    'same actual partial refund' => 'refund',
    'confirmation and expiry at the original deadline' => 'deadline',
]);
