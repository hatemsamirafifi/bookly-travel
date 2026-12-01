<?php

use App\Domains\Booking\Controllers\Public\VoucherRetirementController;
use App\Domains\Booking\Jobs\SendBookingConfirmationEmail;
use App\Domains\Booking\Models\Booking;
use App\Models\Category;
use App\Models\Tour;
use App\Models\TourTranslation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

use function Pest\Laravel\getJson;

use Tests\TestCase;

/*
 * Phase A6 — Legacy ticket retirement (D05/U4): GET|HEAD
 * /api/public/traveler/bookings/{reference}/voucher is a retired tombstone,
 * re-registered OUTSIDE the authenticated traveler group. Every caller —
 * anonymous (previously 401), owner, authenticated non-owner, unknown
 * references, expired/garbage tokens — receives the same byte-identical
 * HTTP 410 Gone: no auth check, no booking lookup, no ownership check, no
 * file read/write/delete under storage/app/vouchers/, no metadata write.
 * The ordinary protected booking routes (traveler bookings index/detail/
 * summary/cancel) are unregressed and remain authenticated exactly as
 * before; historical vouchers are never regenerated or served (D05/U5).
 *
 * A route segment is a plain string parameter to the handler: existing and
 * unknown references, lowercase/mixed/hyphen/symbol segments, dotted
 * segments and 255-character segments are all byte-identical per locale.
 */

uses(RefreshDatabase::class);

const RETIRED_DOWNLOAD_ES = 'Los vouchers se han retirado. Inicia sesión en tu cuenta de Bookly para ver tus reservas o contacta con atención al cliente.';

beforeEach(function () {
    Carbon::setTestNow('2026-07-04 00:00:00');
    Cache::flush();
    $this->category = Category::firstOrCreate(['slug' => 'adventure'], ['name' => 'Adventure', 'is_active' => true, 'display_order' => 1]);
    $this->traveler = User::factory()->traveler()->create();
    $this->otherTraveler = User::factory()->traveler()->create();
    $this->tour = Tour::create([
        'partner_id' => makePartner()->id,
        'category_id' => $this->category->id,
        'slug' => 'download-tour-' . uniqid(),
        'location' => 'Rome, Italy',
        'duration_minutes' => 240,
        'duration_label' => '4 hours',
        'group_size_min' => 1,
        'group_size_max' => 10,
        'price_amount' => 5000,
        'status' => 'published',
    ]);
    TourTranslation::create([
        'tour_id' => $this->tour->id,
        'locale' => 'en',
        'title' => 'Download Test Tour',
        'description' => 'Desc',
        'highlights' => ['h'],
        'inclusions' => ['i'],
        'exclusions' => ['e'],
        'meeting_point' => 'Central station',
        'cancellation_policy' => 'Free 24h before',
    ]);
});

afterEach(function () {
    Carbon::setTestNow();
});

function makeDownloadBooking(TestCase $scope, string $status = 'confirmed'): Booking
{
    return Booking::create([
        'reference' => Booking::generateReference(),
        'traveler_id' => $scope->traveler->id,
        'tour_id' => $scope->tour->id,
        'tour_date' => '2026-08-15',
        'participant_count' => 2,
        'price_per_person' => 5000,
        'total_price' => 10000,
        'currency' => 'EUR',
        'status' => $status,
        'idempotency_key' => Str::uuid()->toString(),
        'cancellation_policy' => 'Free 24h before',
        'cancellation_window_hours' => 24,
        'locale' => 'en',
        'stripe_payment_intent_id' => 'pi_a6_tomb_' . Str::uuid()->toString(),
        'payment_confirmed_at' => now(),
    ]);
}

function downloadVoucherPath(Booking $booking): string
{
    return storage_path("app/vouchers/voucher-{$booking->reference}.pdf");
}

it('answers 410 to every caller — anonymous, owner, non-owner, garbage token', function () {
    $booking = makeDownloadBooking($this, 'confirmed');
    $token = $this->traveler->createToken('test')->plainTextToken;
    $wrongToken = $this->otherTraveler->createToken('test')->plainTextToken;
    $uri = "/api/public/traveler/bookings/{$booking->reference}/voucher";

    $anonymous = getJson($uri);
    $owner = getJson($uri, ['Authorization' => 'Bearer ' . $token]);
    $nonOwner = getJson($uri, ['Authorization' => 'Bearer ' . $wrongToken]);
    $garbage = getJson($uri, ['Authorization' => 'Bearer not-a-real-token']);

    // No 401 anywhere: a constant 410 discloses nothing about tokens,
    // ownership or existence — it strictly strengthens the old probe surface.
    foreach ([$anonymous, $owner, $nonOwner, $garbage] as $response) {
        $response->assertStatus(410)
            ->assertJsonPath('code', VoucherRetirementController::CODE);
    }

    expect($anonymous->getContent())->toBe($owner->getContent())
        ->and($owner->getContent())->toBe($nonOwner->getContent())
        ->and($nonOwner->getContent())->toBe($garbage->getContent());
});

it('returns the identical 410 for every segment shape (no existence signal)', function () {
    $existing = makeDownloadBooking($this, 'confirmed');

    $shapes = [
        $existing->reference,           // existing, valid shape
        'BKO-ZZ99ZZ',                   // unknown, valid shape
        'foo-bar_1',                    // arbitrary legal segment
        'bko-ab23xy',                   // lowercase
        'a.b',                          // dotted asset-like segment
        str_repeat('x', 255),           // longest permitted segment
    ];

    $bodies = [];
    foreach ($shapes as $segment) {
        $response = getJson("/api/public/traveler/bookings/{$segment}/voucher");
        $response->assertStatus(410);
        $bodies[] = $response->getContent();
        expect($response->getContent())->not->toContain($segment); // no echo
    }

    expect(count(array_unique($bodies)))->toBe(1)
        ->and(str_contains($bodies[0], 'BKO-'))->toBeFalse();
});

it('answers HEAD with the same 410 and an empty HTTP body (no PDF bytes, ever)', function () {
    $booking = makeDownloadBooking($this, 'confirmed');
    $uri = "/api/public/traveler/bookings/{$booking->reference}/voucher";

    $head = $this->call('HEAD', $uri);
    $get = getJson($uri);

    $head->assertStatus(410);
    $get->assertStatus(410)
        ->assertHeader('Content-Type', 'application/json');

    expect($head->getContent())->toBe('')
        ->and($get->getContent())->not->toContain('%PDF-');
});

it('sends the retirement localization and cache/robot headers', function () {
    $booking = makeDownloadBooking($this, 'confirmed');

    $response = getJson("/api/public/traveler/bookings/{$booking->reference}/voucher", [
        'Accept-Language' => 'es',
    ]);

    $response->assertStatus(410)
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('Vary', 'Accept-Language')
        ->assertJsonPath('message', RETIRED_DOWNLOAD_ES);

    // Symfony normalizes Cache-Control (renders it as `no-store, private`):
    // assert the semantic cache directives, not the exact header string.
    expect($response->baseResponse->headers->getCacheControlDirective('no-store'))->toBeTrue()
        ->and($response->baseResponse->headers->getCacheControlDirective('private'))->toBeTrue()
        ->and($response->baseResponse->headers->getCacheControlDirective('public'))->toBeFalsy();
});

it('performs zero queries and writes no voucher file or metadata', function () {
    $booking = makeDownloadBooking($this, 'confirmed');
    $generatedAtBefore = $booking->voucher_generated_at;
    $hashBefore = $booking->voucher_content_hash;
    $updatedAtBefore = $booking->updated_at;
    $filesBefore = glob(storage_path('app/vouchers/*.pdf')) ?: [];

    DB::enableQueryLog();

    getJson("/api/public/traveler/bookings/{$booking->reference}/voucher")->assertStatus(410);
    getJson('/api/public/traveler/bookings/BKO-ZZ99ZZ/voucher')->assertStatus(410);

    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($queries)->toBeEmpty()
        ->and(glob(storage_path('app/vouchers/*.pdf')) ?: [])->toEqual($filesBefore)
        ->and(file_exists(downloadVoucherPath($booking)))->toBeFalse();

    $booking->refresh();
    expect($booking->voucher_generated_at)->toBe($generatedAtBefore)
        ->and($booking->voucher_content_hash)->toBe($hashBefore)
        ->and($booking->updated_at->timestamp)->toEqual($updatedAtBefore->timestamp);
});

it('preserves a historical artifact + metadata byte-for-byte through every retired surface (D05/U5)', function () {
    Mail::fake();

    // Pre-retirement state: a genuine historical voucher artifact with
    // deterministic bytes and legacy freshness metadata on the booking,
    // marked for the confirmation-job replay (early return).
    $booking = makeDownloadBooking($this, 'confirmed');
    @mkdir(storage_path('app/vouchers'), 0755, true);
    $artifact = downloadVoucherPath($booking);
    $legacyBytes = "%PDF-1.4\n%bookly historical voucher — retained in place\n%ref: {$booking->reference}\n";
    file_put_contents($artifact, $legacyBytes);

    $booking->forceFill([
        'voucher_generated_at' => Carbon::parse('2026-03-01 10:00:00'),
        'voucher_content_hash' => hash('sha256', $legacyBytes),
        'confirmation_email_sent_at' => now(),
    ])->save();

    $checksumBefore = hash_file('sha256', $artifact);
    $sizeBefore = filesize($artifact);
    $dirListingBefore = glob(storage_path('app/vouchers/*'));
    $updatedAtBefore = $booking->fresh()->updated_at;
    $createdAtBefore = $booking->fresh()->created_at;

    // Retired verification tombstone → 410, no storage access.
    $verification = getJson("/api/public/v/{$booking->reference}");
    $verification->assertStatus(410)
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    // Symfony normalizes Cache-Control: assert the semantic directives.
    expect($verification->baseResponse->headers->getCacheControlDirective('no-store'))->toBeTrue()
        ->and($verification->baseResponse->headers->getCacheControlDirective('private'))->toBeTrue()
        ->and($verification->baseResponse->headers->getCacheControlDirective('public'))->toBeFalsy();

    // Retired download tombstone → 410 even for the owner; never a PDF.
    $token = $this->traveler->createToken('test')->plainTextToken;
    $download = getJson("/api/public/traveler/bookings/{$booking->reference}/voucher", [
        'Authorization' => 'Bearer ' . $token,
    ]);
    $download->assertStatus(410)
        ->assertHeader('Content-Type', 'application/json')
        ->assertJsonPath('code', VoucherRetirementController::CODE);
    // Symfony normalizes Cache-Control: assert the semantic directives.
    expect($download->baseResponse->headers->getCacheControlDirective('no-store'))->toBeTrue()
        ->and($download->baseResponse->headers->getCacheControlDirective('private'))->toBeTrue()
        ->and($download->baseResponse->headers->getCacheControlDirective('public'))->toBeFalsy();

    // An old (marked) ordinary confirmation job replays → early return; the
    // removed voucher step cannot touch the historical artifact.
    dispatch(new SendBookingConfirmationEmail($booking));

    // Checksum, size, content, metadata columns, timestamps — nothing new,
    // nothing deleted, nothing rewritten.
    expect(hash_file('sha256', $artifact))->toBe($checksumBefore)
        ->and(filesize($artifact))->toBe($sizeBefore)
        ->and(file_get_contents($artifact))->toBe($legacyBytes)
        ->and((string) $booking->fresh()->voucher_generated_at)->toBe('2026-03-01 10:00:00')
        ->and($booking->fresh()->voucher_content_hash)->toBe($checksumBefore)
        ->and($booking->fresh()->updated_at->toISOString())->toBe($updatedAtBefore->toISOString())
        ->and($booking->fresh()->created_at->toISOString())->toBe($createdAtBefore->toISOString())
        ->and(glob(storage_path('app/vouchers/*')))->toEqual($dirListingBefore);

    // The marked replay took the early return: no mail was sent at all.
    Mail::assertNothingSent();

    @unlink($artifact);
});

it('leaves the historical voucher artifact exactly as stored on the booking', function () {
    // A genuine pre-retirement artifact + metadata survives the tombstone
    // untouched: never regenerated, rewritten, read out, or deleted (D05/U5).
    $booking = makeDownloadBooking($this, 'confirmed');
    @mkdir(storage_path('app/vouchers'), 0755, true);
    $artifact = downloadVoucherPath($booking);
    file_put_contents($artifact, "%PDF-1.4\n%historical-retention-artifact for {$booking->reference}\n");

    getJson("/api/public/traveler/bookings/{$booking->reference}/voucher")->assertStatus(410);

    expect(file_exists($artifact))->toBeTrue()
        ->and(file_get_contents($artifact))->toContain('%historical-retention-artifact');

    @unlink($artifact);
});

it('keeps the ordinary protected booking routes authenticated and working', function () {
    // Retirement touches ONLY the two retired paths; the rest of the
    // authenticated traveler surface is unregressed.
    $booking = makeDownloadBooking($this, 'confirmed');

    // Anonymous request first: assert 401 before any bearer-auth request in
    // the same test — once authenticated, the saved guard context persists.
    getJson('/api/public/traveler/bookings/' . $booking->reference)
        ->assertStatus(401); // ordinary protected routes still require auth

    $token = $this->traveler->createToken('test')->plainTextToken;

    $headers = ['Authorization' => 'Bearer ' . $token];

    getJson('/api/public/traveler/bookings', $headers)
        ->assertStatus(200);

    getJson('/api/public/traveler/bookings/' . $booking->reference, $headers)
        ->assertStatus(200);

    getJson('/api/public/traveler/bookings/summary', $headers)
        ->assertStatus(200);
});
