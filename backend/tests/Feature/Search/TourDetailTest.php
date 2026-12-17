<?php

use App\Domains\Booking\Models\Booking;
use App\Domains\Partner\Models\AvailabilityRule;
use App\Domains\Partner\Models\Partner;
use App\Domains\Partner\Models\PricingTier;
use App\Domains\Partner\Models\TourMedia;
use App\Domains\Partner\Services\TourTranslationService;
use App\Domains\Reviews\Events\ReviewSubmitted;
use App\Domains\Reviews\Listeners\UpdateTourAggregateRating;
use App\Domains\Reviews\Models\Review;
use App\Models\Category;
use App\Models\Tour;
use App\Models\TourOption;
use App\Models\TourTranslation;
use App\Models\TourTranslationState;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\Fluent\AssertableJson;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

use Tests\Support\TourContentFixtures;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->category = Category::create([
        'name' => 'Test Category',
        'slug' => 'test-category',
        'is_active' => true,
        'display_order' => 1,
    ]);
});

function markDerivedTourTranslationReady(Tour $tour, string $locale): void
{
    $english = $tour->translations()->where('locale', 'en')->firstOrFail();
    $hash = app(TourTranslationService::class)->sourceHash($english);
    TourTranslationState::create([
        'tour_id' => $tour->id,
        'locale' => $locale,
        'source_hash' => $hash,
        'translated_hash' => $hash,
        'status' => 'ready',
    ]);
}

it('returns tour detail for a valid slug and locale', function () {
    $category = Category::create([
        'name' => 'Adventure',
        'slug' => 'adventure',
        'is_active' => true,
        'display_order' => 1,
    ]);

    $tour = Tour::create([
        'category_id' => $category->id,
        'partner_id' => makePartner()->id,
        'price_amount' => 5000,
        'slug' => 'test-adventure',
        'location' => 'Paris, France',
        'location_slug' => 'paris',
        'duration_minutes' => 240,
        'duration_label' => '4 hours',
        'group_size_min' => 2,
        'group_size_max' => 10,
        'status' => 'published',
    ]);

    TourTranslation::create([
        'tour_id' => $tour->id,
        'locale' => 'en',
        'title' => 'Test Adventure Tour',
        'description' => 'An amazing adventure in Paris',
        'highlights' => ['Eiffel Tower', 'Louvre'],
        'inclusions' => ['Guide', 'Transport'],
        'exclusions' => ['Meals'],
        'meeting_point' => 'Eiffel Tower entrance',
        'cancellation_policy' => 'Free cancellation 24h before',
    ]);

    getJson('/api/public/tours/test-adventure?locale=en')
        ->assertOk()
        ->assertJsonStructure(['data' => [
            'slug', 'title', 'description', 'content_locale', 'translation_status',
            'itinerary', 'itinerary_locale', 'languages', 'guide_languages',
            'highlights', 'inclusions', 'exclusions', 'important_information',
            'images', 'pricing', 'availability', 'rating', 'reviews', 'seo',
        ]])
        ->assertJsonPath('data.content_locale', 'en')
        ->assertJsonPath('data.translation_status', 'source')
        ->assertJsonMissingPath('data.source_hash')
        ->assertJsonMissingPath('data.last_error_code')
        ->assertJson(fn (AssertableJson $json) => $json->has('data', fn (AssertableJson $data) => $data->where('slug', 'test-adventure')
            ->where('title', 'Test Adventure Tour')
            ->where('location', 'Paris, France')
            ->has('category')
            ->has('duration')
            ->has('pricing')
            ->has('availability')
            ->has('reviews')
            ->has('seo')
            ->etc()
        )
        );
});

it('returns the selected cover before ordered gallery media and exposes genuine difficulty', function () {
    $tour = Tour::create([
        'category_id' => $this->category->id,
        'partner_id' => makePartner()->id,
        'price_amount' => 5000,
        'slug' => 'ordered-gallery',
        'location' => 'Rome, Italy',
        'location_slug' => 'rome',
        'duration_minutes' => 180,
        'duration_label' => '3 hours',
        'group_size_min' => 1,
        'group_size_max' => 8,
        'status' => 'published',
        'cover_image_url' => 'https://images.example.com/cover.jpg',
        'difficulty_level' => 'moderate',
    ]);
    TourTranslation::create([
        'tour_id' => $tour->id,
        'locale' => 'en',
        'title' => 'Ordered Gallery',
        'description' => 'A guided walk through Rome.',
    ]);
    TourMedia::create(['tour_id' => $tour->id, 'type' => 'image', 'url' => 'https://images.example.com/side-b.jpg', 'sort_order' => 2]);
    TourMedia::create(['tour_id' => $tour->id, 'type' => 'image', 'url' => 'https://images.example.com/side-a.jpg', 'sort_order' => 1]);
    TourMedia::create(['tour_id' => $tour->id, 'type' => 'image', 'url' => 'https://images.example.com/cover.jpg', 'sort_order' => 3]);

    getJson('/api/public/tours/ordered-gallery?locale=en')->assertOk()
        ->assertJsonPath('data.difficulty_level', 'moderate')
        ->assertJsonPath('data.images.0.url', 'https://images.example.com/cover.jpg')
        ->assertJsonPath('data.images.0.is_cover', true)
        ->assertJsonPath('data.images.1.url', 'https://images.example.com/side-a.jpg')
        ->assertJsonPath('data.images.2.url', 'https://images.example.com/side-b.jpg');
});

it('keeps the legacy cover as the only image when no gallery media exists', function () {
    $tour = Tour::create([
        'category_id' => $this->category->id,
        'partner_id' => makePartner()->id,
        'price_amount' => 5000,
        'slug' => 'legacy-cover',
        'location' => 'Rome, Italy',
        'location_slug' => 'rome',
        'duration_minutes' => 180,
        'duration_label' => '3 hours',
        'group_size_min' => 1,
        'group_size_max' => 8,
        'status' => 'published',
        'cover_image_url' => 'https://images.example.com/legacy.jpg',
    ]);
    TourTranslation::create(['tour_id' => $tour->id, 'locale' => 'en', 'title' => 'Legacy Cover', 'description' => 'A classic visit.']);

    getJson('/api/public/tours/legacy-cover?locale=en')->assertOk()
        ->assertJsonCount(1, 'data.images')
        ->assertJsonPath('data.images.0.url', 'https://images.example.com/legacy.jpg')
        ->assertJsonPath('data.images.0.is_cover', true)
        ->assertJsonPath('data.difficulty_level', null);
});

it('returns only approved public operator fields and visible-review aggregates', function () {
    $partner = makePartner();
    $partner->profile()->create([
        'company_name' => 'Rome Walks',
        'business_description' => 'Locally operated walks.',
        'logo_url' => 'https://images.example.com/operator.jpg',
        'contact_email' => 'private@example.com',
        'contact_phone' => '+390000000',
        'tax_id' => 'SECRET-TAX',
        'payout_iban' => 'IT60X0542811101000000123456',
    ]);
    $tour = Tour::forceCreate([
        'category_id' => $this->category->id,
        'partner_id' => $partner->id,
        'price_amount' => 5000,
        'slug' => 'operator-tour',
        'location' => 'Rome, Italy',
        'location_slug' => 'rome',
        'duration_minutes' => 180,
        'duration_label' => '3 hours',
        'group_size_min' => 1,
        'group_size_max' => 8,
        'status' => 'published',
        'availability_enabled' => true,
    ]);
    TourTranslation::create(['tour_id' => $tour->id, 'locale' => 'en', 'title' => 'Operator Tour', 'description' => 'A guided visit.']);
    AvailabilityRule::create([
        'timezone' => 'UTC',
        'start_time' => '09:00:00',
        'tour_id' => $tour->id, 'rule_type' => 'specific_date',
        'start_date' => now()->addWeek()->toDateString(), 'capacity' => 8,
    ]);
    $traveler = User::factory()->traveler()->create();
    foreach (['visible' => 5, 'hidden' => 1] as $status => $rating) {
        $booking = Booking::create([
            'reference' => Booking::generateReference(), 'traveler_id' => $traveler->id,
            'tour_id' => $tour->id, 'tour_date' => now()->subDay(),
            'participant_count' => 1, 'price_per_person' => 5000,
            'total_price' => 5000, 'currency' => 'EUR', 'status' => 'completed',
        ]);
        $review = Review::create([
            'booking_id' => $booking->id, 'tour_id' => $tour->id,
            'traveler_id' => $traveler->id, 'rating' => $rating,
            'status' => $status, 'locale' => 'en',
        ]);
        app(UpdateTourAggregateRating::class)->handle(new ReviewSubmitted($review));
    }

    $response = getJson('/api/public/tours/operator-tour?locale=en')->assertOk()
        ->assertJsonPath('data.operator.name', 'Rome Walks')
        ->assertJsonPath('data.operator.description', 'Locally operated walks.')
        ->assertJsonPath('data.operator.tour_count', 1)
        ->assertJsonPath('data.operator.review_count', 1)
        ->assertJsonPath('data.operator.average_rating', 5);
    $operator = $response->json('data.operator');
    expect(array_keys($operator))->toBe(['name', 'description', 'logo_url', 'verified', 'tour_count', 'review_count', 'average_rating']);
    expect(json_encode($operator))->not->toContain('private@example.com', 'SECRET-TAX', 'IT60');
});

it('denies the whole public tour when its partner is not approved', function () {
    $partner = makePartner('pending');
    $partner->profile()->create(['company_name' => 'Unapproved Operator', 'contact_email' => 'private@example.com']);
    $tour = Tour::create([
        'category_id' => $this->category->id,
        'partner_id' => $partner->id,
        'price_amount' => 5000,
        'slug' => 'unapproved-operator-tour',
        'location' => 'Rome, Italy',
        'location_slug' => 'rome',
        'duration_minutes' => 180,
        'duration_label' => '3 hours',
        'group_size_min' => 1,
        'group_size_max' => 8,
        'status' => 'published',
    ]);
    TourTranslation::create(['tour_id' => $tour->id, 'locale' => 'en', 'title' => 'Tour', 'description' => 'A guided visit.']);

    getJson('/api/public/tours/unapproved-operator-tour?locale=en')->assertNotFound()
        ->assertJsonMissingPath('data')
        ->assertDontSee('A guided visit.')
        ->assertDontSee('Unapproved Operator')
        ->assertDontSee('private@example.com');
});

it('ranks only published bookable related tours by destination then category then review quality', function () {
    $partner = makePartner();
    $otherCategory = Category::create(['name' => 'Other', 'slug' => 'other', 'is_active' => true]);
    $makeTour = function (string $slug, string $location, int $categoryId, string $status = 'published', bool $available = true) use ($partner): Tour {
        $tour = Tour::forceCreate([
            'category_id' => $categoryId, 'partner_id' => $partner->id,
            'price_amount' => 5000, 'slug' => $slug,
            'location' => $location, 'location_slug' => str_contains($location, 'Rome') ? 'rome' : 'florence',
            'duration_minutes' => 180, 'duration_label' => '3 hours',
            'group_size_min' => 1, 'group_size_max' => 8, 'status' => $status,
            'availability_enabled' => $available,
        ]);
        TourTranslation::create(['tour_id' => $tour->id, 'locale' => 'en', 'title' => $slug, 'description' => 'A guided visit.']);
        if ($available) {
            AvailabilityRule::create([
                'timezone' => 'UTC',
                'start_time' => '09:00:00',
                'tour_id' => $tour->id, 'rule_type' => 'specific_date',
                'start_date' => now()->addWeek()->toDateString(), 'capacity' => 8,
            ]);
        }

        return $tour;
    };
    $makeTour('current-tour', 'Rome, Italy', $this->category->id);
    $rated = $makeTour('same-destination', 'Rome, Italy', $otherCategory->id);
    $makeTour('same-destination-unrated', 'Rome, Italy', $otherCategory->id);
    $makeTour('same-category', 'Florence, Italy', $this->category->id);
    $makeTour('unrelated', 'Florence, Italy', $otherCategory->id);
    $makeTour('draft-related', 'Rome, Italy', $this->category->id, 'draft');
    $makeTour('unbookable-related', 'Rome, Italy', $this->category->id, 'published', false);
    $traveler = User::factory()->traveler()->create();
    $booking = Booking::create([
        'reference' => Booking::generateReference(), 'traveler_id' => $traveler->id,
        'tour_id' => $rated->id, 'tour_date' => now()->subDay(),
        'participant_count' => 1, 'price_per_person' => 5000,
        'total_price' => 5000, 'currency' => 'EUR', 'status' => 'completed',
    ]);
    $review = Review::create([
        'booking_id' => $booking->id, 'tour_id' => $rated->id,
        'traveler_id' => $traveler->id, 'rating' => 5,
        'status' => 'visible', 'locale' => 'en',
    ]);
    app(UpdateTourAggregateRating::class)->handle(new ReviewSubmitted($review));

    getJson('/api/public/tours/current-tour?locale=en')->assertOk()
        ->assertJsonCount(3, 'data.related_tours')
        ->assertJsonPath('data.related_tours.0.slug', 'same-destination')
        ->assertJsonPath('data.related_tours.1.slug', 'same-destination-unrated')
        ->assertJsonPath('data.related_tours.2.slug', 'same-category');
});

it('returns 404 for non-existent slug', function () {
    getJson('/api/public/tours/non-existent-tour?locale=en')
        ->assertStatus(404)
        ->assertJson(['message' => 'Tour not found.']);
});

it('returns 404 for draft tour', function () {
    $tour = Tour::create([
        'category_id' => $this->category->id,
        'partner_id' => makePartner()->id,
        'price_amount' => 5000,
        'slug' => 'draft-tour',
        'location' => 'Rome',
        'location_slug' => 'rome',
        'duration_minutes' => 120,
        'duration_label' => '2 hours',
        'group_size_min' => 1,
        'group_size_max' => 5,
        'status' => 'draft',
    ]);

    getJson('/api/public/tours/draft-tour?locale=en')
        ->assertStatus(404);
});

it('returns 404 for rejected tour', function () {
    $tour = Tour::create([
        'category_id' => $this->category->id,
        'partner_id' => makePartner()->id,
        'price_amount' => 5000,
        'slug' => 'rejected-tour',
        'location' => 'Berlin',
        'location_slug' => 'berlin',
        'duration_minutes' => 180,
        'duration_label' => '3 hours',
        'group_size_min' => 1,
        'group_size_max' => 8,
        'status' => 'rejected',
    ]);

    getJson('/api/public/tours/rejected-tour?locale=en')
        ->assertStatus(404);
});

it('returns 410 for an archived tour that was previously published', function () {
    $tour = Tour::create([
        'category_id' => $this->category->id,
        'partner_id' => makePartner()->id,
        'price_amount' => 5000,
        'slug' => 'archived-tour',
        'location' => 'Madrid',
        'location_slug' => 'madrid',
        'duration_minutes' => 300,
        'duration_label' => '5 hours',
        'group_size_min' => 2,
        'group_size_max' => 15,
        'status' => 'archived',
        'published_at' => now()->subWeek(),
    ]);

    getJson('/api/public/tours/archived-tour?locale=en')
        ->assertStatus(410)
        ->assertJson(['message' => 'This tour is no longer available.']);
});

it('returns 404 for an archived tour that was never published', function () {
    // Contract tour-detail-api.md:107-114 — archived + published_at null (never
    // publicly accessible) is 404, not 410, so stale links don't claim the
    // resource once existed.
    $tour = Tour::create([
        'category_id' => $this->category->id,
        'partner_id' => makePartner()->id,
        'price_amount' => 5000,
        'slug' => 'never-published-archived',
        'location' => 'Lisbon',
        'location_slug' => 'lisbon',
        'duration_minutes' => 300,
        'duration_label' => '5 hours',
        'group_size_min' => 2,
        'group_size_max' => 15,
        'status' => 'archived',
        'published_at' => null,
    ]);

    getJson('/api/public/tours/never-published-archived?locale=en')
        ->assertStatus(404)
        ->assertJson(['message' => 'Tour not found.']);
});

it('marks a published tour with no valid pricing as unavailable (F2)', function () {
    $tour = Tour::create([
        'category_id' => $this->category->id,
        'partner_id' => makePartner()->id,
        'price_amount' => 0,
        'slug' => 'mispriced-tour',
        'location' => 'Rome, Italy',
        'location_slug' => 'rome',
        'duration_minutes' => 240,
        'duration_label' => '4 hours',
        'group_size_min' => 1,
        'group_size_max' => 10,
        'status' => 'published',
    ]);
    TourTranslation::create([
        'tour_id' => $tour->id, 'locale' => 'en', 'title' => 'Mispriced',
        'description' => 'x', 'highlights' => [], 'inclusions' => [], 'exclusions' => [],
    ]);

    getJson('/api/public/tours/mispriced-tour?locale=en')
        ->assertOk()
        ->assertJsonPath('data.availability.is_unavailable', true);
});

it('marks a published tour with no upcoming availability as unavailable (F2)', function () {
    $tour = Tour::create([
        'category_id' => $this->category->id,
        'partner_id' => makePartner()->id,
        'price_amount' => 5000,
        'slug' => 'expired-availability-tour',
        'location' => 'Rome, Italy',
        'location_slug' => 'rome',
        'duration_minutes' => 240,
        'duration_label' => '4 hours',
        'group_size_min' => 1,
        'group_size_max' => 10,
        'status' => 'published',
    ]);
    TourTranslation::create([
        'tour_id' => $tour->id, 'locale' => 'en', 'title' => 'Expired',
        'description' => 'x', 'highlights' => [], 'inclusions' => [], 'exclusions' => [],
    ]);

    // No availability rules → no upcoming dates → not bookable, but still 200
    // per the contract's "Currently Unavailable" state.
    getJson('/api/public/tours/expired-availability-tour?locale=en')
        ->assertOk()
        ->assertJsonPath('data.availability.is_unavailable', true);
});

it('serves a fully bookable published tour as available (F2)', function () {
    $tour = Tour::forceCreate([
        'category_id' => $this->category->id,
        'partner_id' => makePartner()->id,
        'price_amount' => 5000,
        'slug' => 'bookable-tour',
        'location' => 'Rome, Italy',
        'location_slug' => 'rome',
        'duration_minutes' => 240,
        'duration_label' => '4 hours',
        'group_size_min' => 1,
        'group_size_max' => 10,
        'status' => 'published',
        'availability_enabled' => true,
    ]);
    TourTranslation::create([
        'tour_id' => $tour->id, 'locale' => 'en', 'title' => 'Bookable',
        'description' => 'x', 'highlights' => [], 'inclusions' => [], 'exclusions' => [],
    ]);
    AvailabilityRule::create([
        'timezone' => 'UTC',
        'start_time' => '09:00:00',
        'tour_id' => $tour->id,
        'rule_type' => 'recurring',
        'days_of_week' => [0, 1, 2, 3, 4, 5, 6],
        'capacity' => 10,
    ]);

    getJson('/api/public/tours/bookable-tour?locale=en')
        ->assertOk()
        ->assertJsonPath('data.availability.is_unavailable', false);
});

it('returns content in the requested locale', function () {
    $tour = Tour::create([
        'category_id' => $this->category->id,
        'partner_id' => makePartner()->id,
        'price_amount' => 5000,
        'slug' => 'localized-tour',
        'location' => 'Barcelona',
        'location_slug' => 'barcelona',
        'duration_minutes' => 360,
        'duration_label' => '6 hours',
        'group_size_min' => 1,
        'group_size_max' => 20,
        'status' => 'published',
    ]);

    TourTranslation::create([
        'tour_id' => $tour->id,
        'locale' => 'en',
        'title' => 'English Title',
        'description' => 'English description',
        'highlights' => [],
        'inclusions' => [],
        'exclusions' => [],
    ]);

    TourTranslation::create([
        'tour_id' => $tour->id,
        'locale' => 'es',
        'title' => 'Título en Español',
        'description' => 'Descripción en español',
        'highlights' => [],
        'inclusions' => [],
        'exclusions' => [],
    ]);
    markDerivedTourTranslationReady($tour, 'es');

    getJson('/api/public/tours/localized-tour?locale=es')
        ->assertOk()
        ->assertJsonPath('data.title', 'Título en Español')
        ->assertJsonPath('data.description', 'Descripción en español');
});

it('keeps guide languages separate from localized content and itinerary', function () {
    $tour = Tour::create([
        'category_id' => $this->category->id,
        'partner_id' => makePartner()->id,
        'price_amount' => 5000,
        'slug' => 'multilingual-guide-tour',
        'location' => 'Rome',
        'location_slug' => 'rome',
        'duration_minutes' => 180,
        'duration_label' => '3 hours',
        'group_size_min' => 1,
        'group_size_max' => 10,
        'status' => 'published',
        'guide_languages' => ['de', 'en', 'es'],
    ]);

    foreach (['en' => 'English', 'es' => 'Español', 'it' => 'Italiano'] as $locale => $language) {
        TourTranslation::create([
            'tour_id' => $tour->id,
            'locale' => $locale,
            'title' => "{$language} title",
            'description' => "{$language} description",
            'itinerary' => [['day' => 1, 'title' => "{$language} itinerary", 'stops' => []]],
        ]);

        if ($locale !== 'en') {
            markDerivedTourTranslationReady($tour, $locale);
        }

        expect($tour->load('translations')->toSearchableArray()['languages'])->toBe(['de', 'en', 'es']);

        getJson("/api/public/tours/multilingual-guide-tour?locale={$locale}")
            ->assertOk()
            ->assertJsonPath('data.title', "{$language} title")
            ->assertJsonPath('data.content_locale', $locale)
            ->assertJsonPath('data.description', "{$language} description")
            ->assertJsonPath('data.itinerary.0.title', "{$language} itinerary")
            ->assertJsonPath('data.itinerary_locale', $locale)
            ->assertJsonPath('data.guide_languages', ['de', 'en', 'es'])
            ->assertJsonPath('data.languages', ['de', 'en', 'es'])
            ->assertJsonMissingPath('data.translation_warning');
    }
});

it('marks an English itinerary fallback when only that field lacks localization', function () {
    $tour = Tour::create([
        'category_id' => $this->category->id,
        'partner_id' => makePartner()->id,
        'price_amount' => 5000,
        'slug' => 'partial-itinerary-tour',
        'location' => 'Rome',
        'location_slug' => 'rome',
        'duration_minutes' => 180,
        'duration_label' => '3 hours',
        'group_size_min' => 1,
        'group_size_max' => 10,
        'status' => 'published',
        'guide_languages' => ['de'],
    ]);
    TourTranslation::create([
        'tour_id' => $tour->id, 'locale' => 'en', 'title' => 'English title',
        'description' => 'English description',
        'itinerary' => [['day' => 1, 'title' => 'English itinerary', 'stops' => []]],
    ]);
    TourTranslation::create([
        'tour_id' => $tour->id, 'locale' => 'es', 'title' => 'Título español',
        'description' => 'Descripción española',
    ]);
    markDerivedTourTranslationReady($tour, 'es');

    getJson('/api/public/tours/partial-itinerary-tour?locale=es')
        ->assertOk()
        ->assertJsonPath('data.title', 'Título español')
        ->assertJsonPath('data.itinerary.0.title', 'English itinerary')
        ->assertJsonPath('data.content_locale', 'es')
        ->assertJsonPath('data.itinerary_locale', 'en')
        ->assertJsonPath('data.translation_warning', 'partial_translation')
        ->assertJsonPath('data.guide_languages', ['de']);
});

it('backfills a valid legacy itinerary into English without overwriting legacy data', function () {
    $tour = Tour::create([
        'category_id' => $this->category->id,
        'partner_id' => makePartner()->id,
        'price_amount' => 5000,
        'slug' => 'legacy-itinerary-tour',
        'location' => 'Rome',
        'location_slug' => 'rome',
        'duration_minutes' => 180,
        'duration_label' => '3 hours',
        'group_size_min' => 1,
        'group_size_max' => 10,
        'status' => 'published',
    ]);
    TourTranslation::create([
        'tour_id' => $tour->id, 'locale' => 'en', 'title' => 'English title',
        'description' => 'English description',
    ]);
    TourTranslation::create([
        'tour_id' => $tour->id, 'locale' => 'es', 'title' => 'Título español',
        'description' => 'Descripción española',
    ]);
    markDerivedTourTranslationReady($tour, 'es');
    $legacy = json_encode(['Arrival', 'City tour'], JSON_THROW_ON_ERROR);
    DB::table('tours')->where('id', $tour->id)->update(['itinerary' => $legacy]);

    $migration = require database_path('migrations/2026_09_25_000001_add_guide_languages_and_localized_itinerary.php');
    $migration->backfillLegacyItineraries();

    expect(DB::table('tours')->where('id', $tour->id)->value('itinerary'))->not->toBeNull();
    getJson('/api/public/tours/legacy-itinerary-tour?locale=es')
        ->assertOk()
        ->assertJsonPath('data.title', 'English title')
        ->assertJsonPath('data.content_locale', 'en')
        ->assertJsonPath('data.translation_status', 'stale')
        ->assertJsonPath('data.itinerary.0.title', 'Arrival')
        ->assertJsonPath('data.itinerary.1.title', 'City tour')
        ->assertJsonPath('data.itinerary_locale', 'en')
        ->assertJsonPath('data.translation_warning', 'partial_translation');
});

it('falls back to English when requested locale is unavailable', function () {
    $tour = Tour::create([
        'category_id' => $this->category->id,
        'partner_id' => makePartner()->id,
        'price_amount' => 5000,
        'slug' => 'fallback-tour',
        'location' => 'Milan',
        'location_slug' => 'milan',
        'duration_minutes' => 180,
        'duration_label' => '3 hours',
        'group_size_min' => 1,
        'group_size_max' => 10,
        'status' => 'published',
    ]);

    TourTranslation::create([
        'tour_id' => $tour->id,
        'locale' => 'en',
        'title' => 'English Fallback Title',
        'description' => 'English fallback description',
        'highlights' => [],
        'inclusions' => [],
        'exclusions' => [],
    ]);

    getJson('/api/public/tours/fallback-tour?locale=it')
        ->assertOk()
        ->assertJsonPath('data.title', 'English Fallback Title')
        ->assertJsonPath('data.content_locale', 'en')
        ->assertJsonPath('data.translation_warning', 'partial_translation')
        ->assertJsonPath('data.guide_languages', [])
        ->assertJsonPath('data.languages', []);
});

it('validates locale parameter is required', function () {
    getJson('/api/public/tours/any-tour')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['locale']);
});

it('includes SEO metadata in response', function () {
    $tour = Tour::create([
        'category_id' => $this->category->id,
        'partner_id' => makePartner()->id,
        'price_amount' => 5000,
        'slug' => 'seo-tour',
        'location' => 'Tokyo',
        'location_slug' => 'tokyo',
        'duration_minutes' => 480,
        'duration_label' => '8 hours',
        'group_size_min' => 2,
        'group_size_max' => 6,
        'status' => 'published',
    ]);

    TourTranslation::create([
        'tour_id' => $tour->id,
        'locale' => 'en',
        'title' => 'SEO Tour',
        'description' => 'A tour with proper SEO metadata',
        'highlights' => [],
        'inclusions' => [],
        'exclusions' => [],
    ]);

    getJson('/api/public/tours/seo-tour?locale=en')
        ->assertOk()
        ->assertJson(fn (AssertableJson $json) => $json->has('data.seo', fn (AssertableJson $seo) => $seo->has('meta_title')
            ->has('meta_description')
            ->has('canonical_url')
            ->has('hreflang', fn (AssertableJson $hreflang) => $hreflang->has('en')->has('es')->has('it')
            )
        )
        );
});

it('computes the review distribution from visible reviews (L4)', function () {
    $tour = Tour::create([
        'category_id' => $this->category->id,
        'partner_id' => makePartner()->id,
        'price_amount' => 5000,
        'slug' => 'reviewed-tour',
        'location' => 'Rome, Italy',
        'location_slug' => 'rome',
        'duration_minutes' => 240,
        'duration_label' => '4 hours',
        'group_size_min' => 1,
        'group_size_max' => 10,
        'status' => 'published',
        'average_rating' => 4.5,
        'review_count' => 4,
    ]);
    TourTranslation::create([
        'tour_id' => $tour->id, 'locale' => 'en', 'title' => 'Reviewed',
        'description' => 'x', 'highlights' => [], 'inclusions' => [], 'exclusions' => [],
    ]);

    $traveler = User::factory()->create();
    foreach ([5, 5, 4, 3] as $rating) {
        $booking = Booking::create([
            'reference' => Booking::generateReference(),
            'traveler_id' => $traveler->id,
            'tour_id' => $tour->id,
            'tour_date' => now()->subDay(),
            'participant_count' => 1,
            'price_per_person' => 5000,
            'total_price' => 5000,
            'currency' => 'EUR',
            'status' => Booking::STATUS_COMPLETED,
        ]);
        Review::create([
            'booking_id' => $booking->id,
            'tour_id' => $tour->id,
            'traveler_id' => $traveler->id,
            'rating' => $rating,
            'comment' => 'ok',
            'status' => 'visible',
            'locale' => 'en',
        ]);
    }

    getJson('/api/public/tours/reviewed-tour?locale=en')
        ->assertOk()
        ->assertJsonPath('data.reviews.distribution', [
            '5' => 2, '4' => 1, '3' => 1, '2' => 0, '1' => 0,
        ]);
});

// ─── Spec 019 US2 (T025): locale/state selection matrix ───
// Only row+ready+matching translated_hash is current; EN is source.
// Null derivative itinerary may use nonempty EN; explicit [] stays empty.
// Empty English creates no itinerary notice; warnings depend on actual
// nonempty fallback sections. Public never exposes hashes/provider/job state.

function spec019Us2MakeTour(string $slug, array $tourAttrs = []): Tour
{
    return Tour::create(array_merge([
        'category_id' => Category::where('slug', 'test-category')->firstOrFail()->id,
        'partner_id' => makePartner()->id,
        'price_amount' => 5000,
        'slug' => $slug,
        'location' => 'Rome, Italy',
        'location_slug' => 'rome',
        'duration_minutes' => 180,
        'duration_label' => '3 hours',
        'group_size_min' => 1,
        'group_size_max' => 8,
        'status' => 'published',
    ], $tourAttrs));
}

function spec019Us2English(Tour $tour, array $overrides = []): TourTranslation
{
    return TourTranslation::create(array_merge([
        'tour_id' => $tour->id,
        'locale' => 'en',
        'title' => 'English title',
        'description' => 'English description',
        'highlights' => ['English highlight'],
        'inclusions' => [],
        'exclusions' => [],
        'itinerary' => [['day' => 1, 'title' => 'English day', 'stops' => []]],
    ], $overrides, ['tour_id' => $tour->id, 'locale' => 'en']));
}

function spec019Us2Derivative(Tour $tour, string $locale, array $overrides = []): TourTranslation
{
    return TourTranslation::create(array_merge([
        'tour_id' => $tour->id,
        'locale' => $locale,
        'title' => $locale === 'es' ? 'Título español' : 'Titolo italiano',
        'description' => $locale === 'es' ? 'Descripción española' : 'Descrizione italiana',
        'itinerary' => [['day' => 1, 'title' => $locale === 'es' ? 'Día español' : 'Giorno italiano', 'stops' => []]],
    ], $overrides, ['tour_id' => $tour->id, 'locale' => $locale]));
}

function spec019Us2State(Tour $tour, string $locale, string $status, ?string $sourceHash = null, ?string $translatedHash = null): TourTranslationState
{
    $english = $tour->translations()->where('locale', 'en')->firstOrFail();
    $current = app(TourTranslationService::class)->sourceHash($english);

    return TourTranslationState::create([
        'tour_id' => $tour->id,
        'locale' => $locale,
        'source_hash' => $sourceHash ?? $current,
        'translated_hash' => $translatedHash,
        'status' => $status,
    ]);
}

it('serves current derivatives in en/es/it with exact source language and no fallback notice (US2)', function () {
    $tour = spec019Us2MakeTour('us2-current-all');
    spec019Us2English($tour);
    spec019Us2Derivative($tour, 'es');
    spec019Us2Derivative($tour, 'it');
    markDerivedTourTranslationReady($tour, 'es');
    markDerivedTourTranslationReady($tour, 'it');

    getJson('/api/public/tours/us2-current-all?locale=en')->assertOk()
        ->assertJsonPath('data.title', 'English title')
        ->assertJsonPath('data.content_locale', 'en')
        ->assertJsonPath('data.itinerary_locale', 'en')
        ->assertJsonPath('data.translation_status', 'source')
        ->assertJsonMissingPath('data.translation_warning');

    getJson('/api/public/tours/us2-current-all?locale=es')->assertOk()
        ->assertJsonPath('data.title', 'Título español')
        ->assertJsonPath('data.content_locale', 'es')
        ->assertJsonPath('data.itinerary_locale', 'es')
        ->assertJsonPath('data.translation_status', 'ready')
        ->assertJsonMissingPath('data.translation_warning');

    getJson('/api/public/tours/us2-current-all?locale=it')->assertOk()
        ->assertJsonPath('data.title', 'Titolo italiano')
        ->assertJsonPath('data.content_locale', 'it')
        ->assertJsonPath('data.itinerary_locale', 'it')
        ->assertJsonPath('data.translation_status', 'ready')
        ->assertJsonMissingPath('data.translation_warning');
});

it('falls back to current English for missing row+state, pending, stale and failed derivatives (US2)', function () {
    // Missing derivative row and missing state row.
    $missing = spec019Us2MakeTour('us2-missing-both');
    spec019Us2English($missing);

    getJson('/api/public/tours/us2-missing-both?locale=es')->assertOk()
        ->assertJsonPath('data.title', 'English title')
        ->assertJsonPath('data.content_locale', 'en')
        ->assertJsonPath('data.itinerary_locale', 'en')
        ->assertJsonPath('data.translation_status', 'pending')
        ->assertJsonPath('data.translation_warning', 'partial_translation');

    // Pending state without a derivative row.
    $pending = spec019Us2MakeTour('us2-pending-norow');
    spec019Us2English($pending);
    spec019Us2State($pending, 'es', 'pending');

    getJson('/api/public/tours/us2-pending-norow?locale=es')->assertOk()
        ->assertJsonPath('data.title', 'English title')
        ->assertJsonPath('data.content_locale', 'en')
        ->assertJsonPath('data.translation_status', 'pending')
        ->assertJsonPath('data.translation_warning', 'partial_translation');

    // Stale: outdated derivative row retained, desired hash advanced.
    $stale = spec019Us2MakeTour('us2-stale-old');
    spec019Us2English($stale);
    spec019Us2Derivative($stale, 'es', ['title' => 'Título antiguo']);
    markDerivedTourTranslationReady($stale, 'es');
    $english = $stale->translations()->where('locale', 'en')->firstOrFail();
    $english->update(['description' => 'English description v2']);
    $fresh = app(TourTranslationService::class)->sourceHash($english->fresh());
    TourTranslationState::where('tour_id', $stale->id)->where('locale', 'es')
        ->update(['status' => 'stale', 'source_hash' => $fresh]);

    getJson('/api/public/tours/us2-stale-old?locale=es')->assertOk()
        ->assertJsonPath('data.title', 'English title')
        ->assertJsonPath('data.description', 'English description v2')
        ->assertJsonPath('data.content_locale', 'en')
        ->assertJsonPath('data.translation_status', 'stale')
        ->assertJsonPath('data.translation_warning', 'partial_translation');

    // Failed: source preserved, sanitized status only.
    $failed = spec019Us2MakeTour('us2-failed-keep');
    spec019Us2English($failed);
    spec019Us2State($failed, 'it', 'failed');

    getJson('/api/public/tours/us2-failed-keep?locale=it')->assertOk()
        ->assertJsonPath('data.title', 'English title')
        ->assertJsonPath('data.content_locale', 'en')
        ->assertJsonPath('data.translation_status', 'failed')
        ->assertJsonPath('data.translation_warning', 'partial_translation');
});

it('maps an apparent-ready hash mismatch to stale English fallback (US2)', function () {
    $tour = spec019Us2MakeTour('us2-hash-mismatch');
    spec019Us2English($tour);
    spec019Us2Derivative($tour, 'es');
    // State claims ready but the translated hash does not match current EN.
    spec019Us2State($tour, 'es', 'ready', translatedHash: str_repeat('0', 64));

    getJson('/api/public/tours/us2-hash-mismatch?locale=es')->assertOk()
        ->assertJsonPath('data.title', 'English title')
        ->assertJsonPath('data.content_locale', 'en')
        ->assertJsonPath('data.itinerary.0.title', 'English day')
        ->assertJsonPath('data.itinerary_locale', 'en')
        ->assertJsonPath('data.translation_status', 'stale')
        ->assertJsonPath('data.translation_warning', 'partial_translation');
});

it('keeps requested general content while a null itinerary independently falls back to nonempty English (US2)', function () {
    $tour = spec019Us2MakeTour('us2-independent-itinerary');
    spec019Us2English($tour);
    spec019Us2Derivative($tour, 'es', ['itinerary' => null]);
    markDerivedTourTranslationReady($tour, 'es');

    getJson('/api/public/tours/us2-independent-itinerary?locale=es')->assertOk()
        ->assertJsonPath('data.title', 'Título español')
        ->assertJsonPath('data.content_locale', 'es')
        ->assertJsonPath('data.itinerary.0.title', 'English day')
        ->assertJsonPath('data.itinerary_locale', 'en')
        ->assertJsonPath('data.translation_status', 'ready')
        ->assertJsonPath('data.translation_warning', 'partial_translation');
});

it('treats an explicit empty derivative itinerary as intentional empty without English substitution (US2)', function () {
    $tour = spec019Us2MakeTour('us2-explicit-empty');
    spec019Us2English($tour);
    spec019Us2Derivative($tour, 'es', ['itinerary' => []]);
    markDerivedTourTranslationReady($tour, 'es');

    getJson('/api/public/tours/us2-explicit-empty?locale=es')->assertOk()
        ->assertJsonPath('data.title', 'Título español')
        ->assertJsonPath('data.content_locale', 'es')
        ->assertJsonPath('data.itinerary', [])
        ->assertJsonPath('data.itinerary_locale', 'es')
        ->assertJsonPath('data.translation_status', 'ready')
        ->assertJsonMissingPath('data.translation_warning');
});

it('produces no misleading itinerary warning when English itinerary is empty (US2 [] regression)', function () {
    $tour = spec019Us2MakeTour('us2-empty-english');
    spec019Us2English($tour, ['itinerary' => []]);
    // Current ES general content but explicitly unavailable itinerary; the
    // empty English array must not trigger a fallback warning.
    spec019Us2Derivative($tour, 'es', ['itinerary' => null]);
    markDerivedTourTranslationReady($tour, 'es');

    getJson('/api/public/tours/us2-empty-english?locale=es')->assertOk()
        ->assertJsonPath('data.title', 'Título español')
        ->assertJsonPath('data.content_locale', 'es')
        ->assertJsonPath('data.itinerary', [])
        ->assertJsonPath('data.itinerary_locale', 'es')
        ->assertJsonMissingPath('data.translation_warning');
});

it('returns empty itinerary without an itinerary claim when English has no itinerary (US2)', function () {
    $tour = spec019Us2MakeTour('us2-no-english-itinerary');
    spec019Us2English($tour, ['itinerary' => null]);

    getJson('/api/public/tours/us2-no-english-itinerary?locale=it')->assertOk()
        ->assertJsonPath('data.title', 'English title')
        ->assertJsonPath('data.content_locale', 'en')
        ->assertJsonPath('data.itinerary', [])
        // Empty itinerary retains the selected content locale without
        // claiming translated text exists.
        ->assertJsonPath('data.itinerary_locale', 'en')
        ->assertJsonPath('data.translation_warning', 'partial_translation');
});

// Root correction R1 (red first): an English row carrying ONLY itinerary
// text must still disclose the fallback in the compatible summary. The
// baseline computes itineraryFallback only when the selected itinerary is
// null, which is false under full fallback (t = EN, EN itinerary
// selected), while generalFallback is false for empty general fields.
it('discloses an English-only itinerary fallback in the compatible summary (US2 R1)', function () {
    foreach (['es', 'it'] as $locale) {
        $slug = "us2-itin-only-{$locale}";
        $tour = spec019Us2MakeTour($slug);
        spec019Us2English($tour, [
            'title' => '',
            'description' => '',
            'highlights' => [],
            'inclusions' => [],
            'exclusions' => [],
            'meeting_point' => null,
            'cancellation_policy' => null,
            'important_information' => null,
            'itinerary' => [['day' => 1, 'title' => 'English day', 'stops' => []]],
        ]);

        getJson("/api/public/tours/{$slug}?locale={$locale}")->assertOk()
            ->assertJsonPath('data.title', '')
            ->assertJsonPath('data.content_locale', 'en')
            ->assertJsonPath('data.itinerary.0.title', 'English day')
            ->assertJsonPath('data.itinerary_locale', 'en')
            ->assertJsonPath('data.translation_warning', 'partial_translation');
    }
});

// Root correction R4: data-driven actual-API matrix across es+it for
// every derivative status variant. Compact table, no duplicated bodies.
// EN kinds: FULL (all 9 fields), ITIN_ONLY (general empty, nonempty
// itinerary), EMPTY_ARR/EMPTY_NULL (fully empty). Derivative kinds: none,
// values, nullItin, emptyItin. States: none, pending, stale, failed,
// readyMatch, readyMismatch, readyNoRow.
it('selects actual languages across the full es/it status matrix (US2 R4)', function () {
    $variants = [
        // [name, enKind, derivKind, stateKind, expContent, expItin, expStatus, expWarn]
        ['current', 'FULL', 'values', 'readyMatch', 'req', 'req', 'ready', false],
        ['noRowNoState', 'FULL', 'none', 'none', 'en', 'en', 'pending', true],
        ['derivNoState', 'FULL', 'values', 'none', 'en', 'en', 'pending', true],
        ['readyNoRow', 'FULL', 'none', 'readyNoRow', 'en', 'en', 'stale', true],
        ['pendingRetained', 'FULL', 'values', 'pending', 'en', 'en', 'pending', true],
        ['staleRetained', 'FULL', 'values', 'stale', 'en', 'en', 'stale', true],
        ['failedRetained', 'FULL', 'values', 'failed', 'en', 'en', 'failed', true],
        ['readyMismatch', 'FULL', 'values', 'readyMismatch', 'en', 'en', 'stale', true],
        ['nullItinFallback', 'FULL', 'nullItin', 'readyMatch', 'req', 'en', 'ready', true],
        ['explicitEmpty', 'FULL', 'emptyItin', 'readyMatch', 'req', 'empty-req', 'ready', false],
        ['nullItinEmptyEN', 'EMPTY_ARR', 'nullItin', 'readyMatch', 'req', 'empty-req', 'ready', false],
        // Null vs [] empty EN itinerary both yield [] with no warning and
        // no fabricated content; only a nonempty EN itinerary warns.
        ['missingDerivEmptyEN', 'EMPTY_ARR', 'none', 'none', 'en', 'empty-en', 'pending', false],
        ['itinOnly', 'ITIN_ONLY', 'none', 'none', 'en', 'en', 'pending', true],
        ['emptyEnglish', 'EMPTY_NULL', 'none', 'none', 'en', 'empty-en', 'pending', false],
    ];

    foreach (['es', 'it'] as $locale) {
        $tag = strtoupper($locale);
        $enItin = [
            [
                'day' => 3,
                'title' => 'EN day A',
                'description' => 'EN desc A',
                'stops' => [
                    ['title' => 'EN stop A1', 'description' => 'EN stop desc', 'duration_minutes' => 15],
                    ['title' => 'EN stop A2', 'description' => null, 'duration_minutes' => null],
                ],
            ],
            ['day' => 3, 'title' => 'EN day B', 'description' => null, 'stops' => []],
        ];
        $derivItin = [
            [
                'day' => 3,
                'title' => "{$tag} day A",
                'description' => "{$tag} desc A",
                'stops' => [
                    ['title' => "{$tag} stop A1", 'description' => "{$tag} stop desc", 'duration_minutes' => 15],
                    ['title' => "{$tag} stop A2", 'description' => null, 'duration_minutes' => null],
                ],
            ],
            ['day' => 3, 'title' => "{$tag} day B", 'description' => null, 'stops' => []],
        ];
        $enFull = [
            'title' => 'EN title', 'description' => 'EN description',
            'highlights' => ['EN highlight'], 'inclusions' => ['EN inclusion'],
            'exclusions' => ['EN exclusion'], 'meeting_point' => 'EN meeting',
            'cancellation_policy' => 'EN policy', 'important_information' => ['EN info'],
        ];
        $derivFull = [
            'title' => "{$tag} title", 'description' => "{$tag} description",
            'highlights' => ["{$tag} highlight"], 'inclusions' => ["{$tag} inclusion"],
            'exclusions' => ["{$tag} exclusion"], 'meeting_point' => "{$tag} meeting",
            'cancellation_policy' => "{$tag} policy", 'important_information' => ["{$tag} info"],
        ];
        $emptyGeneral = [
            'title' => '', 'description' => '', 'highlights' => [], 'inclusions' => [],
            'exclusions' => [], 'meeting_point' => null, 'cancellation_policy' => null,
            'important_information' => null,
        ];

        foreach ($variants as [$name, $enKind, $derivKind, $stateKind, $expContent, $expItin, $expStatus, $expWarn]) {
            $slug = "us2mx-{$name}-{$locale}";
            $tour = spec019Us2MakeTour($slug);

            $enAttrs = match ($enKind) {
                'FULL' => [...$enFull, 'itinerary' => $enItin],
                'ITIN_ONLY' => [...$emptyGeneral, 'itinerary' => $enItin],
                'EMPTY_ARR' => [...$emptyGeneral, 'itinerary' => []],
                'EMPTY_NULL' => [...$emptyGeneral, 'itinerary' => null],
            };
            spec019Us2English($tour, $enAttrs);

            if ($derivKind !== 'none') {
                $derivItinValue = match ($derivKind) {
                    'values' => $derivItin,
                    'nullItin' => null,
                    'emptyItin' => [],
                };
                spec019Us2Derivative($tour, $locale, [...$derivFull, 'itinerary' => $derivItinValue]);
            }

            if ($stateKind !== 'none') {
                $english = $tour->translations()->where('locale', 'en')->firstOrFail();
                $current = app(TourTranslationService::class)->sourceHash($english);
                [$status, $translated] = match ($stateKind) {
                    'pending' => ['pending', null],
                    'stale' => ['stale', null],
                    'failed' => ['failed', null],
                    'readyMatch' => ['ready', $current],
                    'readyMismatch' => ['ready', str_repeat('0', 64)],
                    'readyNoRow' => ['ready', $current],
                };
                TourTranslationState::create([
                    'tour_id' => $tour->id, 'locale' => $locale,
                    'source_hash' => $current, 'translated_hash' => $translated,
                    'status' => $status,
                ]);
            }

            $expGeneral = $expContent === 'req' ? $derivFull : ($enKind === 'FULL' ? $enFull : $emptyGeneral);
            $expItinerary = match ($expItin) {
                'req' => $derivItin,
                'en' => $enItin,
                default => [],
            };
            $expItinLocale = match ($expItin) {
                'req' => $locale,
                'en' => 'en',
                'empty-req' => $locale,
                'empty-en' => 'en',
            };

            $response = getJson("/api/public/tours/{$slug}?locale={$locale}")->assertOk()
                ->assertJsonPath('data.content_locale', $expContent === 'req' ? $locale : 'en')
                ->assertJsonPath('data.itinerary_locale', $expItinLocale)
                ->assertJsonPath('data.translation_status', $expStatus)
                ->assertJsonPath('data.title', $expGeneral['title'])
                ->assertJsonPath('data.description', $expGeneral['description'] ?? '')
                ->assertJsonPath('data.highlights', $expGeneral['highlights'] ?? [])
                ->assertJsonPath('data.inclusions', $expGeneral['inclusions'] ?? [])
                ->assertJsonPath('data.exclusions', $expGeneral['exclusions'] ?? [])
                ->assertJsonPath('data.meeting_point', $expGeneral['meeting_point'] ?? '')
                ->assertJsonPath('data.cancellation_policy', $expGeneral['cancellation_policy'] ?? '')
                ->assertJsonPath('data.important_information', $expGeneral['important_information'] ?? [])
                ->assertJsonCount(count($expItinerary), 'data.itinerary')
                ->assertJsonMissingPath('data.source_hash')
                ->assertJsonMissingPath('data.translated_hash')
                ->assertJsonMissingPath('data.last_error_code')
                ->assertJsonMissingPath('data.provider_error')
                ->assertJsonMissingPath('data.job_state');

            // JSONB object-key order is immaterial; list order and nullable
            // primitive types must survive the public projection unchanged.
            $actualItinerary = $response->json('data.itinerary');
            $this->assertEquals($expItinerary, $actualItinerary);
            foreach ($expItinerary as $dayIndex => $day) {
                $this->assertSame($day['day'], $actualItinerary[$dayIndex]['day']);
                $this->assertSame($day['description'], $actualItinerary[$dayIndex]['description']);
                foreach ($day['stops'] as $stopIndex => $stop) {
                    $actualStop = $actualItinerary[$dayIndex]['stops'][$stopIndex];
                    $this->assertSame($stop['description'], $actualStop['description']);
                    $this->assertSame($stop['duration_minutes'], $actualStop['duration_minutes']);
                }
            }

            if ($expWarn) {
                $response->assertJsonPath('data.translation_warning', 'partial_translation');
            } else {
                $response->assertJsonMissingPath('data.translation_warning');
            }
        }
    }
});

it('always serves English source irrespective of derived states (US2 R4)', function () {
    $tour = spec019Us2MakeTour('us2-en-source');
    spec019Us2English($tour);
    spec019Us2Derivative($tour, 'es');
    spec019Us2Derivative($tour, 'it');
    spec019Us2State($tour, 'es', 'failed');
    spec019Us2State($tour, 'it', 'stale');

    getJson('/api/public/tours/us2-en-source?locale=en')->assertOk()
        ->assertJsonPath('data.title', 'English title')
        ->assertJsonPath('data.content_locale', 'en')
        ->assertJsonPath('data.itinerary.0.title', 'English day')
        ->assertJsonPath('data.itinerary_locale', 'en')
        ->assertJsonPath('data.translation_status', 'source')
        ->assertJsonMissingPath('data.translation_warning');
});

it('never exposes hashes, provider errors or job state on public detail (US2)', function () {
    $tour = spec019Us2MakeTour('us2-privacy');
    spec019Us2English($tour);
    TourTranslationState::create([
        'tour_id' => $tour->id,
        'locale' => 'es',
        'source_hash' => str_repeat('a', 64),
        'translated_hash' => null,
        'status' => 'failed',
        'last_error_code' => 'provider_unavailable',
    ]);

    $response = getJson('/api/public/tours/us2-privacy?locale=es')->assertOk()
        ->assertJsonPath('data.translation_status', 'failed')
        ->assertJsonMissingPath('data.source_hash')
        ->assertJsonMissingPath('data.translated_hash')
        ->assertJsonMissingPath('data.last_error_code')
        ->assertJsonMissingPath('data.provider_error')
        ->assertJsonMissingPath('data.provider_body')
        ->assertJsonMissingPath('data.job_state')
        ->assertJsonMissingPath('data.job_id');

    expect($response->json('data'))->not->toHaveKeys([
        'source_hash', 'translated_hash', 'last_error_code',
        'provider_error', 'provider_body', 'job_state', 'job_id',
    ]);
});

it('preserves locale validation, 404/410, canonicals and money behavior with US2 selection (US2)', function () {
    $tour = spec019Us2MakeTour('us2-compat-money');
    spec019Us2English($tour);

    getJson('/api/public/tours/us2-compat-money')->assertStatus(422)->assertJsonValidationErrors(['locale']);
    getJson('/api/public/tours/no-such-tour-us2?locale=en')->assertStatus(404);

    $archived = spec019Us2MakeTour('us2-archived', ['status' => 'archived', 'published_at' => now()->subWeek()]);
    spec019Us2English($archived);
    getJson('/api/public/tours/us2-archived?locale=en')->assertStatus(410);

    $response = getJson('/api/public/tours/us2-compat-money?locale=en')->assertOk();
    $data = $response->json('data');
    // Money stays server-authoritative integer minor units.
    expect($data['pricing']['base_price']['amount'])->toBeInt();
    // Canonicals/routes unchanged.
    expect($data['seo']['canonical_url'])->toContain('/en/tours/us2-compat-money');
    expect($data['seo']['hreflang'])->toHaveKeys(['en', 'es', 'it']);
    expect($data['slug'])->toBe('us2-compat-money');
});

it('excludes hidden reviews from the distribution (L4)', function () {
    $tour = Tour::create([
        'category_id' => $this->category->id,
        'partner_id' => makePartner()->id,
        'price_amount' => 5000,
        'slug' => 'hidden-review-tour',
        'location' => 'Rome, Italy',
        'location_slug' => 'rome',
        'duration_minutes' => 240,
        'duration_label' => '4 hours',
        'group_size_min' => 1,
        'group_size_max' => 10,
        'status' => 'published',
    ]);
    TourTranslation::create([
        'tour_id' => $tour->id, 'locale' => 'en', 'title' => 'Hidden Reviews',
        'description' => 'x', 'highlights' => [], 'inclusions' => [], 'exclusions' => [],
    ]);

    $traveler = User::factory()->create();
    foreach ([5, 1] as $rating) {
        $booking = Booking::create([
            'reference' => Booking::generateReference(),
            'traveler_id' => $traveler->id,
            'tour_id' => $tour->id,
            'tour_date' => now()->subDay(),
            'participant_count' => 1,
            'price_per_person' => 5000,
            'total_price' => 5000,
            'currency' => 'EUR',
            'status' => Booking::STATUS_COMPLETED,
        ]);
        Review::create([
            'booking_id' => $booking->id,
            'tour_id' => $tour->id,
            'traveler_id' => $traveler->id,
            'rating' => $rating,
            'comment' => 'ok',
            'status' => $rating === 1 ? 'hidden' : 'visible',
            'locale' => 'en',
        ]);
    }

    // The hidden 1-star review must not appear in the public distribution.
    getJson('/api/public/tours/hidden-review-tour?locale=en')
        ->assertOk()
        ->assertJsonPath('data.reviews.distribution', [
            '5' => 1, '4' => 0, '3' => 0, '2' => 0, '1' => 0,
        ]);
});

// ---------------------------------------------------------------------------
// Spec 019 US4 (T047): public gallery truthfulness and alt language.
// Authoring-only red-first regressions; root must run red before production
// (T052 projects real ordered images with optional alt_locale). Queue is
// faked inside the HTTP-driven test only (in-test artifact); provider key
// stays blank via the shared test env. Fixture derivatives reuse the shared
// TourContentFixtures state helper (current hash + stored derivative).
// ---------------------------------------------------------------------------

it('dedupes mixed legacy and typed gallery rows into sorted unique HTTP(S) images with the cover first (US4 T047)', function () {
    $tour = spec019Us2MakeTour('us4-mixed-gallery', [
        'cover_image_url' => 'https://images.example.com/legacy.jpg',
        'guide_languages' => ['de', 'en'],
        'difficulty_level' => 'moderate',
    ]);
    spec019Us2English($tour);
    TourMedia::create(['tour_id' => $tour->id, 'type' => 'gallery', 'url' => 'https://images.example.com/b.jpg', 'sort_order' => 2]);
    TourMedia::create(['tour_id' => $tour->id, 'type' => 'gallery', 'url' => 'https://images.example.com/a.jpg', 'sort_order' => 1]);
    TourMedia::create(['tour_id' => $tour->id, 'type' => 'image', 'url' => 'https://images.example.com/legacy.jpg', 'sort_order' => 5]);
    TourMedia::create(['tour_id' => $tour->id, 'type' => 'cover', 'url' => 'https://images.example.com/cover.jpg', 'sort_order' => 9]);
    TourMedia::create(['tour_id' => $tour->id, 'type' => 'gallery', 'url' => 'https://images.example.com/a.jpg', 'sort_order' => 10]);
    TourMedia::create(['tour_id' => $tour->id, 'type' => 'gallery', 'url' => 'ftp://images.example.com/junk.jpg', 'sort_order' => 0]);
    TourMedia::create(['tour_id' => $tour->id, 'type' => 'gallery', 'url' => 'not-a-url', 'sort_order' => 0]);

    // FR-019/020: cover first, remaining order kept, each URL once, no
    // unusable schemes; envelope and guide codes stay independent.
    getJson('/api/public/tours/us4-mixed-gallery?locale=en')->assertOk()
        ->assertJsonPath('data.slug', 'us4-mixed-gallery')
        ->assertJsonPath('data.difficulty_level', 'moderate')
        ->assertJsonPath('data.languages', ['de', 'en'])
        ->assertJsonPath('data.guide_languages', ['de', 'en'])
        ->assertJsonPath('data.images', [
            ['url' => 'https://images.example.com/cover.jpg', 'is_cover' => true, 'alt' => 'English title', 'alt_locale' => 'en'],
            ['url' => 'https://images.example.com/a.jpg', 'is_cover' => false, 'alt' => 'English title', 'alt_locale' => 'en'],
            ['url' => 'https://images.example.com/b.jpg', 'is_cover' => false, 'alt' => 'English title', 'alt_locale' => 'en'],
            ['url' => 'https://images.example.com/legacy.jpg', 'is_cover' => false, 'alt' => 'English title', 'alt_locale' => 'en'],
        ]);
});

it('surfaces an HTTP-authored specific English alt with an English locale mark on the public page (US4 T047)', function () {
    // RED until T051/T052: the old writer drops alt_text and the public
    // projection has no alt_locale, so alt falls back to the tour title.
    Queue::fake();
    Category::firstOrCreate(['slug' => 'wine-food'], ['name' => 'Wine & Food']);
    $partnerUser = User::factory()->partner()->create();
    $partner = Partner::create([
        'user_id' => $partnerUser->id,
        'role' => 'partner',
        'onboarding_status' => 'approved',
        'is_active' => true,
    ]);
    $token = $partnerUser->createToken('test', ['partner'])->plainTextToken;

    $created = postJson('/api/partner/tours', [
        'title' => 'US4 Specific Alt Gallery Tour',
        'description' => str_repeat('A guided vineyard walk in Florence. ', 5),
        'category' => 'wine-food',
        'destination' => 'Florence, Italy',
        'duration_value' => 3,
        'duration_unit' => 'hour',
        'difficulty_level' => 'easy',
        'guide_languages' => ['en', 'de'],
        'media' => [
            ['url' => 'https://images.example.com/vineyard-cover.jpg', 'is_cover' => true, 'alt_text' => 'Sunset over the vineyard rows'],
            ['url' => 'https://images.example.com/cellar.jpg'],
        ],
    ], ['Authorization' => 'Bearer ' . $token])->assertCreated();

    $tour = Tour::findOrFail($created->json('data.id'));
    // Publish the owned draft for the public read (same direct-update
    // precedent as the published-source tests above; not a moderation claim).
    $tour->update(['status' => 'published']);

    // FR-021: the specific description is English even on the page read.
    TourContentFixtures::seedDerivative($tour, 'es', 'current');
    TourContentFixtures::seedDerivative($tour, 'it', 'current');
    foreach (['en', 'es', 'it'] as $locale) {
        getJson("/api/public/tours/{$tour->slug}?locale={$locale}")->assertOk()
            ->assertJsonPath('data.slug', $tour->slug)
            ->assertJsonPath('data.guide_languages', ['en', 'de'])
            ->assertJsonPath('data.languages', ['en', 'de'])
            ->assertJsonPath('data.images.0.url', 'https://images.example.com/vineyard-cover.jpg')
            ->assertJsonPath('data.images.0.is_cover', true)
            ->assertJsonPath('data.images.0.alt', 'Sunset over the vineyard rows')
            ->assertJsonPath('data.images.0.alt_locale', 'en');
    }
});

it('falls back to the current Spanish title and content locale for image alt without specific text (US4 T047)', function () {
    // RED until T052 on alt_locale only; the selected-title fallback itself
    // already holds, so the locale mark is the genuine contract gap.
    $tour = spec019Us2MakeTour('us4-alt-current-es', ['difficulty_level' => 'easy']);
    spec019Us2English($tour);
    TourMedia::create(['tour_id' => $tour->id, 'type' => 'gallery', 'url' => 'https://images.example.com/a.jpg', 'sort_order' => 0]);
    TourContentFixtures::seedDerivative($tour, 'es', 'current');

    getJson('/api/public/tours/us4-alt-current-es?locale=es')->assertOk()
        ->assertJsonPath('data.content_locale', 'es')
        ->assertJsonPath('data.title', 'Title es')
        ->assertJsonPath('data.images.0.alt', 'Title es')
        ->assertJsonPath('data.images.0.alt_locale', 'es');
});

it('falls back to the English title for image alt when the derivative is stale (US4 T047)', function () {
    // RED until T052 on alt_locale only; stale English fallback itself holds.
    $tour = spec019Us2MakeTour('us4-alt-stale-es');
    spec019Us2English($tour);
    TourMedia::create(['tour_id' => $tour->id, 'type' => 'gallery', 'url' => 'https://images.example.com/a.jpg', 'sort_order' => 0]);
    TourContentFixtures::seedDerivative($tour, 'es', 'stale');

    getJson('/api/public/tours/us4-alt-stale-es?locale=es')->assertOk()
        ->assertJsonPath('data.content_locale', 'en')
        ->assertJsonPath('data.title', 'English title')
        ->assertJsonPath('data.images.0.alt', 'English title')
        ->assertJsonPath('data.images.0.alt_locale', 'en');
});

it('serves the nonblank legacy cover only without usable media and empty images when there is no photo (US4 T047)', function () {
    // FR-020: a real legacy cover survives with no gallery; no photo means
    // [] rather than an invented placeholder.
    $covered = spec019Us2MakeTour('us4-legacy-only', [
        'cover_image_url' => 'https://images.example.com/real-legacy.jpg',
    ]);
    spec019Us2English($covered);
    TourMedia::create(['tour_id' => $covered->id, 'type' => 'gallery', 'url' => 'ftp://images.example.com/junk.jpg', 'sort_order' => 0]);

    getJson('/api/public/tours/us4-legacy-only?locale=en')->assertOk()
        ->assertJsonCount(1, 'data.images')
        ->assertJsonPath('data.images.0.url', 'https://images.example.com/real-legacy.jpg')
        ->assertJsonPath('data.images.0.is_cover', true);

    $bare = spec019Us2MakeTour('us4-no-photo', ['cover_image_url' => '   ']);
    spec019Us2English($bare);

    getJson('/api/public/tours/us4-no-photo?locale=en')->assertOk()
        ->assertJsonPath('data.images', []);
});

it('projects genuine primary review facts even when cached legacy aggregates are stale', function () {
    Queue::fake();
    $tour = Tour::create([
        'category_id' => $this->category->id,
        'partner_id' => makePartner()->id,
        'slug' => 'us6-genuine-primary-review-facts',
        'location' => 'Rome, Italy', 'location_slug' => 'rome',
        'duration_minutes' => 180, 'duration_label' => '3 hours',
        'group_size_min' => 1, 'group_size_max' => 8,
        'status' => 'published', 'price_amount' => 5000,
    ]);
    $tour->translations()->create(['locale' => 'en', 'title' => 'Actual review facts', 'description' => 'An authored tour.']);
    DB::table('tours')->where('id', $tour->id)->update(['average_rating' => 5.0, 'review_count' => 50]);
    expect($tour->fresh()->averageRating())->toBe(5.0);
    expect($tour->fresh()->reviewCount())->toBe(50);

    getJson('/api/public/tours/us6-genuine-primary-review-facts?locale=en')
        ->assertOk()
        ->assertJsonPath('data.rating.count', 0)
        ->assertJsonPath('data.rating.average', 0)
        ->assertJsonPath('data.reviews.count', 0)
        ->assertJsonPath('data.reviews.average_rating', 0);

    $traveler = User::factory()->create();
    foreach ([[5, 'visible'], [3, 'flagged'], [1, 'hidden']] as [$rating, $status]) {
        $booking = Booking::create([
            'reference' => Booking::generateReference(), 'traveler_id' => $traveler->id,
            'tour_id' => $tour->id, 'tour_date' => now()->subDay(),
            'participant_count' => 1, 'price_per_person' => 5000, 'total_price' => 5000,
            'currency' => 'EUR', 'status' => Booking::STATUS_COMPLETED,
        ]);
        Review::create([
            'booking_id' => $booking->id, 'tour_id' => $tour->id, 'traveler_id' => $traveler->id,
            'rating' => $rating, 'status' => $status, 'locale' => 'en',
        ]);
    }
    getJson('/api/public/tours/us6-genuine-primary-review-facts?locale=en')
        ->assertOk()
        ->assertJsonPath('data.rating.count', 2)
        ->assertJsonPath('data.rating.average', 4)
        ->assertJsonPath('data.reviews.count', 2)
        ->assertJsonPath('data.reviews.average_rating', 4)
        ->assertJsonPath('data.reviews.distribution', ['5' => 1, '4' => 0, '3' => 1, '2' => 0, '1' => 0]);
    // A public read does not silently rewrite the old stored cache.
    expect($tour->fresh()->averageRating())->toBe(5.0);
    expect($tour->fresh()->reviewCount())->toBe(50);
})->group('spec019-us6');

it('exposes per_person tiered_pricing on public tour detail and options while keeping legacy null', function () {
    $tour = Tour::create([
        'category_id' => $this->category->id,
        'partner_id' => makePartner()->id,
        'price_amount' => 6000,
        'slug' => 'tiered-detail-tour',
        'location' => 'Rome, Italy',
        'location_slug' => 'rome',
        'duration_minutes' => 180,
        'duration_label' => '3 hours',
        'group_size_min' => 1,
        'group_size_max' => 8,
        'status' => 'published',
    ]);
    TourTranslation::create([
        'tour_id' => $tour->id,
        'locale' => 'en',
        'title' => 'Tiered Detail Tour',
        'description' => 'Tour with tiered pricing schedule.',
    ]);
    AvailabilityRule::create([
        'tour_id' => $tour->id,
        'rule_type' => 'specific_date',
        'start_date' => now()->addWeek()->toDateString(),
        'capacity' => 8,
    ]);

    // Legacy / no-tiers tour returns tiered_pricing: null
    getJson('/api/public/tours/tiered-detail-tour?locale=en')
        ->assertOk()
        ->assertJsonPath('data.pricing.tiered_pricing', null);

    // Add tour-level tier + option-level tiers on optA, while optB inherits tour-level fallback
    PricingTier::create([
        'tour_id' => $tour->id,
        'tour_option_id' => null,
        'name' => 'Tour Fallback',
        'min_participants' => 1,
        'max_participants' => 8,
        'price_amount' => 5800,
        'price' => '58.00',
        'currency' => 'EUR',
    ]);

    $optA = TourOption::create([
        'tour_id' => $tour->id,
        'title' => 'Private Tiered Option',
        'price_amount' => 7000,
        'group_size_max' => 8,
        'status' => 'active',
    ]);
    $optB = TourOption::create([
        'tour_id' => $tour->id,
        'title' => 'Standard Inherited Option',
        'price_amount' => 6000,
        'group_size_max' => 8,
        'status' => 'active',
    ]);

    PricingTier::create([
        'tour_id' => $tour->id,
        'tour_option_id' => $optA->id,
        'name' => 'Group 3+',
        'min_participants' => 3,
        'max_participants' => 8,
        'price_amount' => 5200,
        'price' => '52.00',
        'currency' => 'EUR',
        'sort_order' => 2,
    ]);
    PricingTier::create([
        'tour_id' => $tour->id,
        'tour_option_id' => $optA->id,
        'name' => 'Solo/Duo',
        'min_participants' => 1,
        'max_participants' => 2,
        'price_amount' => 7000,
        'price' => '70.00',
        'currency' => 'EUR',
        'sort_order' => 1,
    ]);

    $response = getJson('/api/public/tours/tiered-detail-tour?locale=en')->assertOk();
    $response->assertJsonPath('data.pricing.tiered_pricing.mode', 'per_person')
        ->assertJsonPath('data.pricing.tiered_pricing.tiers.0.price_amount', 5800);

    $options = collect($response->json('data.options'));
    $resOptA = $options->firstWhere('id', $optA->id);
    $resOptB = $options->firstWhere('id', $optB->id);

    expect($resOptA['pricing']['tiered_pricing']['mode'])->toBe('per_person')
        ->and($resOptA['pricing']['tiered_pricing']['tiers'][0]['min_participants'])->toBe(1)
        ->and($resOptA['pricing']['tiered_pricing']['tiers'][0]['price_amount'])->toBe(7000)
        ->and($resOptA['pricing']['tiered_pricing']['tiers'][1]['min_participants'])->toBe(3)
        ->and($resOptA['pricing']['tiered_pricing']['tiers'][1]['price_amount'])->toBe(5200)
        ->and($resOptB['pricing']['tiered_pricing'])->toBeNull();
});

it('uses locked tour sales state over a stale public detail cache in both directions', function () {
    $tour = spec019Us2MakeTour('sales-cache-test');
    $tour->forceFill(['availability_enabled' => true])->save();
    spec019Us2English($tour);
    AvailabilityRule::create([
        'timezone' => 'UTC',
        'start_time' => '09:00:00',
        'tour_id' => $tour->id,
        'rule_type' => 'recurring',
        'days_of_week' => [0, 1, 2, 3, 4, 5, 6],
        'capacity' => 10,
    ]);

    $path = '/api/public/tours/sales-cache-test?locale=en';
    getJson($path)->assertOk()->assertJsonPath('data.availability.is_unavailable', false);

    // Simulate a committed state change before its cache invalidation runs.
    DB::table('tours')->where('id', $tour->id)->update([
        'sales_suspended_at' => now(),
        'sales_suspension_reason' => 'Internal audit reason',
    ]);
    getJson($path)->assertOk()
        ->assertJsonPath('data.availability.booking_unavailable', 'temporarily_unavailable')
        ->assertJsonPath('data.availability.available_dates', [])
        ->assertDontSee('Internal audit reason');

    DB::table('tours')->where('id', $tour->id)->update([
        'sales_suspended_at' => null,
        'sales_suspension_reason' => null,
    ]);
    getJson($path)->assertOk()
        ->assertJsonMissingPath('data.availability.booking_unavailable')
        ->assertJsonPath('data.availability.is_unavailable', false);
});
