<?php

use App\Domains\Booking\Controllers\Public\VoucherRetirementController;
use App\Domains\Booking\Models\Booking;
use App\Models\Category;
use App\Models\Tour;
use App\Models\TourTranslation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

use function Pest\Laravel\getJson;

use Tests\TestCase;

/*
 * Phase A6 — Legacy ticket retirement (D05/U4): GET|HEAD
 * /api/public/v/{reference} is a retired tombstone. EVERY caller — anonymous
 * included, on an existing or unknown or arbitrary segment — receives the
 * same uniform HTTP 410 Gone: stable localized JSON (`code:
 * VOUCHER_RETIRED`), no booking lookup (zero queries), no reference echo,
 * no-store/noindex headers, Vary Accept-Language, HEAD served with an empty
 * body. Historical voucher files and metadata are never touched.
 *
 * A route segment is a plain string parameter to the handler: existing and
 * unknown references, lowercase/mixed/hyphen/symbol segments, dotted
 * segments and 255-character segments are all byte-identical per locale.
 */

uses(RefreshDatabase::class);

const RETIRED_ES = 'Los vouchers se han retirado. Inicia sesión en tu cuenta de Bookly para ver tus reservas o contacta con atención al cliente.';
const RETIRED_IT = "I voucher non sono più disponibili. Accedi al tuo account Bookly per visualizzare le tue prenotazioni o contatta l'assistenza clienti.";
const RETIRED_EN = 'Vouchers have been retired. Sign in to your Bookly account to view your bookings, or contact customer support.';

beforeEach(function () {
    Carbon::setTestNow('2026-07-04 00:00:00');
    // Isolate from cross-test cache pollution (rate limiter buckets, etc.)
    // — same pattern as the Auth suite (per project memory).
    Cache::flush();
    $this->category = Category::firstOrCreate(['slug' => 'wine-food'], ['name' => 'Wine & Food']);
    $this->traveler = User::factory()->traveler()->create();
    $this->tour = Tour::create([
        'partner_id' => makePartner()->id,
        'category_id' => $this->category->id,
        'slug' => 'verify-test-tour-' . uniqid(),
        'location' => 'Rome, Italy',
        'duration_minutes' => 300,
        'duration_label' => '5 hours',
        'group_size_min' => 1,
        'group_size_max' => 10,
        'price_amount' => 8900,
        'status' => 'published',
        'cover_image_url' => 'https://cdn.bookly.com/tours/42/cover.jpg',
    ]);
    TourTranslation::create([
        'tour_id' => $this->tour->id,
        'locale' => 'en',
        'title' => 'Majestic Roman Colosseum Tour',
        'description' => 'Desc',
        'highlights' => ['h'],
        'inclusions' => ['i'],
        'exclusions' => ['e'],
        'meeting_point' => 'Colosseum main entrance',
        'cancellation_policy' => 'Free 24h before',
    ]);
});

afterEach(function () {
    Carbon::setTestNow();
});

function makeVerificationBooking(TestCase $scope, string $status = 'confirmed'): Booking
{
    return Booking::create([
        'reference' => Booking::generateReference(),
        'traveler_id' => $scope->traveler->id,
        'tour_id' => $scope->tour->id,
        'tour_date' => '2026-08-15',
        'participant_count' => 2,
        'price_per_person' => 8900,
        'total_price' => 17800,
        'currency' => 'EUR',
        'status' => $status,
        'idempotency_key' => Str::uuid()->toString(),
        'cancellation_policy' => 'Free 24h before',
        'cancellation_window_hours' => 24,
        'locale' => 'en',
    ]);
}

it('returns a uniform 410 for an existing booking reference, anonymous included', function () {
    $booking = makeVerificationBooking($this);

    $response = getJson("/api/public/v/{$booking->reference}");

    $response->assertStatus(410)
        ->assertJsonPath('code', VoucherRetirementController::CODE)
        ->assertHeader('Content-Type', 'application/json');

    expect($response->json('message'))->toBe(RETIRED_EN);
});

it('returns the identical 410 for every segment shape (no existence signal)', function () {
    $existing = makeVerificationBooking($this);

    $shapes = [
        $existing->reference,             // existing, valid shape
        'BKO-ZZ99ZZ',                     // unknown, valid shape
        'foo-bar_1',                      // arbitrary legal segment
        'bko-ab23xy',                     // lowercase (previously malformed)
        'a.b.c',                          // dotted segment
        str_repeat('x', 255),             // longest permitted segment
    ];

    $bodies = [];
    foreach ($shapes as $segment) {
        $response = getJson("/api/public/v/{$segment}");
        $response->assertStatus(410);
        $bodies[] = $response->getContent();
        expect($response->getContent())->not->toContain($segment); // no echo
    }

    // Byte-identical body per locale for every reference value: no
    // reference-existence, shape or PII signal anywhere in the response.
    expect(count(array_unique($bodies)))->toBe(1);
    foreach ($bodies as $body) {
        expect($body)->toBe($bodies[0])
            ->and(str_contains($body, 'BKO-'))->toBeFalse();
    }
});

it('answers HEAD with the same 410 statuses, headers, and an empty body', function () {
    $existing = makeVerificationBooking($this);
    $get = getJson("/api/public/v/{$existing->reference}");
    $head = $this->call('HEAD', "/api/public/v/{$existing->reference}");

    $get->assertStatus(410);
    $head->assertStatus(410)
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('Vary', 'Accept-Language');

    // Symfony normalizes Cache-Control (renders it as `no-store, private`):
    // assert the semantic cache directives, not the exact header string.
    expect($head->baseResponse->headers->getCacheControlDirective('no-store'))->toBeTrue()
        ->and($head->baseResponse->headers->getCacheControlDirective('private'))->toBeTrue()
        ->and($head->baseResponse->headers->getCacheControlDirective('public'))->toBeFalsy();

    expect($head->getContent())->toBe('');
});

it('sends the retirement cache/robot headers exactly', function () {
    $booking = makeVerificationBooking($this);

    $response = getJson("/api/public/v/{$booking->reference}");

    $response->assertStatus(410)
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('Vary', 'Accept-Language');

    // Symfony normalizes Cache-Control (renders it as `no-store, private`):
    // assert the semantic cache directives, not the exact header string.
    expect($response->baseResponse->headers->getCacheControlDirective('no-store'))->toBeTrue()
        ->and($response->baseResponse->headers->getCacheControlDirective('private'))->toBeTrue()
        ->and($response->baseResponse->headers->getCacheControlDirective('public'))->toBeFalsy();
});

it('negotiates the copy with q-weighted Accept-Language', function () {
    $booking = makeVerificationBooking($this);
    $uri = "/api/public/v/{$booking->reference}";

    $cases = [
        ['header' => 'es', 'message' => RETIRED_ES],
        ['header' => 'it', 'message' => RETIRED_IT],
        ['header' => 'fr', 'message' => RETIRED_EN],                         // unsupported → EN
        ['header' => 'es-ES,es;q=0.9,en;q=0.5', 'message' => RETIRED_ES],
        ['header' => 'en;q=0.5,es;q=0.5', 'message' => RETIRED_EN],          // tie: input order
        ['header' => 'en;q=0.5,es;q=0.9,it;q=0.1', 'message' => RETIRED_ES],
        ['header' => 'it;q=1.0,es;q=0', 'message' => RETIRED_IT],            // zero excluded
        ['header' => 'es;q=garbage', 'message' => RETIRED_ES],               // malformed q → 1.0
        ['header' => ' zh , es ; q=0.8 , en ; q=0.2 ', 'message' => RETIRED_ES], // spacing around `,`/`;`
        ['header' => 'es;Q=0.2,en;q=0.8', 'message' => RETIRED_EN],          // uppercase Q= read (not 1.0)
        ['header' => 'es;q=0.50bad,en;q=0.8', 'message' => RETIRED_ES],      // non-RFC q → per-entry 1.0
        ['header' => 'en;q=0.5000,es;q=0.8', 'message' => RETIRED_EN],       // >3 fractional digits → 1.0
        ['header' => 'en;q=1,es;q=1.001', 'message' => RETIRED_EN],
        ['header' => 'en;q=0.2;q=0.9,es;q=0.5', 'message' => RETIRED_ES],    // repeated q: first wins
    ];

    foreach ($cases as $case) {
        $response = getJson($uri, ['Accept-Language' => $case['header']]);

        $response->assertStatus(410)
            ->assertJsonPath('code', VoucherRetirementController::CODE)
            ->assertJsonPath('message', $case['message']);
    }

    // Missing header → EN fallback.
    getJson($uri)
        ->assertStatus(410)
        ->assertJsonPath('message', RETIRED_EN);
});

it('performs zero database queries on the tombstone route', function () {
    // A real booking exists behind the URL and must not even be read.
    $booking = makeVerificationBooking($this);

    DB::enableQueryLog();

    getJson("/api/public/v/{$booking->reference}")->assertStatus(410);

    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($queries)->toBeEmpty();
});

it('writes nothing to storage or the booking row on the tombstone (FR-025)', function () {
    $booking = makeVerificationBooking($this);
    $generatedAtBefore = $booking->voucher_generated_at;
    $updatedAtBefore = $booking->updated_at;
    $filesBefore = glob(storage_path('app/vouchers/*.pdf')) ?: [];

    getJson("/api/public/v/{$booking->reference}")->assertStatus(410);

    $booking->refresh();
    expect($booking->voucher_generated_at)->toBe($generatedAtBefore)
        ->and($booking->updated_at->timestamp)->toEqual($updatedAtBefore->timestamp)
        ->and(glob(storage_path('app/vouchers/*.pdf')) ?: [])->toEqual($filesBefore)
        ->and(file_exists(storage_path("app/vouchers/voucher-{$booking->reference}.pdf")))->toBeFalse();
});
