<?php

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingAuditLog;
use App\Domains\Payment\Models\Payment;
use App\Models\Category;
use App\Models\Tour;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->category = Category::firstOrCreate(['slug' => 'wine-food'], ['name' => 'Wine & Food']);
    $this->admin = User::factory()->admin()->create();
    $this->admin->adminPermission()->create(['flags' => ['view_audit_log' => true]]);
    $this->traveler = User::factory()->traveler()->create();
    $this->partner = makePartner();

    $this->tour = Tour::create([
        'partner_id' => $this->partner->id,
        'category_id' => $this->category->id,
        'slug' => 'audit-test-tour-' . uniqid(),
        'location' => 'Florence, Italy',
        'duration_minutes' => 300,
        'duration_label' => '5 hours',
        'group_size_min' => 1,
        'group_size_max' => 10,
        'price_amount' => 8900,
        'status' => 'published',
        'cover_image_url' => 'https://cdn.bookly.com/tours/42/cover.jpg',
    ]);

    $this->idempotencyKey = Str::uuid()->toString();

    $this->booking = Booking::create([
        'reference' => Booking::generateReference(),
        'traveler_id' => $this->traveler->id,
        'tour_id' => $this->tour->id,
        'tour_date' => now()->toDateString(),
        'participant_count' => 2,
        'price_per_person' => 8900,
        'total_price' => 17800,
        'currency' => 'EUR',
        'status' => 'confirmed',
        'idempotency_key' => $this->idempotencyKey,
        'locale' => 'en',
    ]);

    BookingAuditLog::create([
        'booking_id' => $this->booking->id,
        'actor_type' => 'system',
        'actor_id' => null,
        'action' => 'created',
        'before_state' => null,
        'after_state' => 'confirmed',
        'metadata' => ['idempotency_key' => $this->idempotencyKey],
    ]);

    BookingAuditLog::create([
        'booking_id' => $this->booking->id,
        'actor_type' => 'partner',
        'actor_id' => $this->partner->id,
        'action' => 'completed',
        'before_state' => 'confirmed',
        'after_state' => 'completed',
    ]);

    $this->token = $this->admin->createToken('test')->plainTextToken;
});

it('returns historical attendance evidence unchanged through the admin audit API', function () {
    $this->booking->update(['status' => Booking::STATUS_NO_SHOW]);
    $historical = $this->booking->auditLogs()->create([
        'actor_type' => 'partner',
        'actor_id' => $this->partner->id,
        'action' => 'no_show',
        'before_state' => Booking::STATUS_CONFIRMED,
        'after_state' => Booking::STATUS_NO_SHOW,
        'metadata' => ['source' => 'historical attendance record'],
    ])->refresh();

    getJson('/api/admin/audit/bookings/' . $this->booking->reference, [
        'Authorization' => 'Bearer ' . $this->token,
    ])->assertOk()
        ->assertJsonFragment([
            'id' => $historical->id,
            'action' => 'no_show',
            'before_state' => Booking::STATUS_CONFIRMED,
            'after_state' => Booking::STATUS_NO_SHOW,
            'metadata' => ['source' => 'historical attendance record'],
        ]);

    expect($historical->fresh()->getAttributes())->toBe($historical->getAttributes())
        ->and($this->booking->fresh()->status)->toBe(Booking::STATUS_NO_SHOW);
});

it('returns full chronological audit trail for a booking', function () {
    $response = getJson('/api/admin/audit/bookings/' . $this->booking->reference, [
        'Authorization' => 'Bearer ' . $this->token,
    ]);

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data' => [
                'booking_reference',
                'entries',
                'linked_financial_events',
            ],
        ])
        ->assertJsonCount(2, 'data.entries');

    expect($response->json('data.entries')[0]['action'])->toBe('created');
    expect($response->json('data.entries')[1]['action'])->toBe('completed');
});

it('filters audit entries by actor type', function () {
    $response = getJson('/api/admin/audit/bookings?actor_type=partner', [
        'Authorization' => 'Bearer ' . $this->token,
    ]);

    $response->assertStatus(200);
    $entries = $response->json('data');
    expect(count($entries))->toBeGreaterThanOrEqual(1);

    foreach ($entries as $entry) {
        expect($entry['actor_type'])->toBe('partner');
    }
});

it('filters audit entries by action', function () {
    $response = getJson('/api/admin/audit/bookings?action=created', [
        'Authorization' => 'Bearer ' . $this->token,
    ]);

    $response->assertStatus(200);
    $entries = $response->json('data');
    foreach ($entries as $entry) {
        expect($entry['action'])->toBe('created');
    }
});

it('returns 403 for non-admin access', function () {
    $travelerToken = $this->traveler->createToken('test')->plainTextToken;

    $response = getJson('/api/admin/audit/bookings/' . $this->booking->reference, [
        'Authorization' => 'Bearer ' . $travelerToken,
    ]);

    $response->assertStatus(403);
});

it('returns 404 for nonexistent booking reference', function () {
    $response = getJson('/api/admin/audit/bookings/BKO-NONEXIST', [
        'Authorization' => 'Bearer ' . $this->token,
    ]);

    $response->assertStatus(404);
});

// L5: linked_financial_events are sourced from real Payment rows (charge +
// refund) via the Booking::payments() HasMany — not a runtime schema probe.
it('exposes charge and refund payments as linked financial events', function () {
    Payment::create([
        'booking_id' => $this->booking->id,
        'stripe_payment_intent_id' => 'pi_test_charge_' . uniqid(),
        'type' => 'charge',
        'amount' => 17800,
        'currency' => 'EUR',
        'status' => 'succeeded',
    ]);

    Payment::create([
        'booking_id' => $this->booking->id,
        'stripe_payment_intent_id' => 'pi_test_charge_' . uniqid(),
        'stripe_refund_id' => 're_test_refund_' . uniqid(),
        'type' => 'refund',
        'amount' => 17800,
        'currency' => 'EUR',
        'status' => 'succeeded',
    ]);

    $response = getJson('/api/admin/audit/bookings/' . $this->booking->reference, [
        'Authorization' => 'Bearer ' . $this->token,
    ]);

    $response->assertStatus(200)
        ->assertJsonCount(2, 'data.linked_financial_events');

    $events = $response->json('data.linked_financial_events');
    $types = array_column($events, 'type');
    sort($types);
    expect($types)->toBe(['charge', 'refund']);

    foreach ($events as $event) {
        expect($event['payment_id'])->not->toBeNull();
        expect($event['amount']['amount'])->toBe(17800);
        expect($event['amount']['currency'])->toBe('EUR');
        expect($event['amount']['formatted'])->toBeString();
        expect($event['created_at'])->not->toBeNull();
    }
});

it('returns an empty linked_financial_events list when no payments exist', function () {
    $response = getJson('/api/admin/audit/bookings/' . $this->booking->reference, [
        'Authorization' => 'Bearer ' . $this->token,
    ]);

    $response->assertStatus(200)
        ->assertJsonCount(0, 'data.linked_financial_events');
});
