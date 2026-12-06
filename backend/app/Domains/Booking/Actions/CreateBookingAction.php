<?php

namespace App\Domains\Booking\Actions;

use App\Domains\Booking\DTOs\BookingResponseDTO;
use App\Domains\Booking\DTOs\CreateBookingDTO;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Services\AuditService;
use App\Domains\Partner\Models\Partner;
use App\Domains\Partner\Services\PricingTierService;
use App\Domains\Partner\Services\TourDepartureService;
use App\Domains\Partner\Services\TourTranslationService;
use App\Domains\Payment\Actions\CreatePaymentIntentAction;
use App\Models\Tour;
use App\Models\TourDeparture;
use App\Models\TourOption;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class CreateBookingAction
{
    public function __construct(
        private readonly TourDepartureService $departures,
        private readonly AuditService $audit,
        private readonly CreatePaymentIntentAction $createPaymentIntent,
        private readonly TourTranslationService $translations,
        private readonly PricingTierService $pricingService,
    ) {}

    public function execute(CreateBookingDTO $dto): array
    {
        // Resolve the tour outside the transaction only for the early
        // 404 / draft checks — it is re-fetched locked inside the txn below.
        $tour = Tour::where('slug', $dto->tourSlug)->first();
        if (! $tour || $tour->status !== 'published') {
            throw new NotFoundHttpException('Tour not found.');
        }

        $observedPartnerId = (int) $tour->partner_id;
        $date = Carbon::parse($dto->tourDate, 'UTC')->startOfDay();

        // Phase 1 — DB transaction ONLY (no Stripe I/O). Creates the booking,
        // and writes the `created` audit entry. The
        // PaymentIntent is created after this commits (Phase 2) so a Stripe
        // outage can never leave an open DB transaction or an orphan intent
        // tied to an uncommitted booking.
        [$booking, $priceChanged, $isRetry] = DB::transaction(function () use ($dto, $tour, $date, $observedPartnerId) {
            $traveler = User::find($dto->travelerId);
            abort_unless($traveler?->role === 'traveler' && $traveler->hasVerifiedEmail(), 403, 'A verified traveler account is required.');

            // Match publication/suspension's owner-first order. Missing owners
            // remain nullable until the authorized idempotent retry branch.
            $lockedPartner = Partner::query()->whereKey($observedPartnerId)->sharedLock()->first();

            // F1 + F4: lock + refresh the tour row inside the txn. Concurrent
            // booking transactions for the same tour serialize on this row
            // alongside supplier edits, and prices and dates are read fresh
            // (fixing the stale-value window). Rules/exceptions are eager-loaded
            // (read-only) for the operating-schedule + start-time decisions.
            $tour = Tour::with(['availabilityRules', 'availabilityExceptions', 'translations', 'translationStates'])
                ->where('id', $tour->id)
                ->lockForUpdate()
                ->firstOrFail();

            // F3: idempotency re-check inside the txn (after the tour lock). A
            // concurrent request may have just committed this booking; if so,
            // return it as a retry instead of re-authorizing the date or
            // inserting. (A plain read, not lockForUpdate — the unique index
            // + the savepoint catch below close the true concurrent race.)
            $existing = Booking::where('idempotency_key', $dto->idempotencyKey)->first();
            if ($existing) {
                $this->assertSameBookingRequest($existing, $tour, $dto);
                $existing->load('tour.translations');

                return [$existing, false, true];
            }

            abort_unless($tour->status === 'published', 404, 'Tour not found.');

            $currentPartnerId = (int) $tour->partner_id;
            if ($currentPartnerId !== $observedPartnerId) {
                // Do not acquire a replacement owner lock after holding Tour.
                throw new ConflictHttpException('Tour ownership changed during booking.');
            }
            if (! $lockedPartner || ! $lockedPartner->isPubliclyEligible()) {
                throw new NotFoundHttpException('Tour not found.');
            }

            if (! $tour->acceptsNewBookings()) {
                throw new ConflictHttpException('TOUR_SALES_DISABLED');
            }

            $option = $this->resolveOption($tour, $dto->tourOptionId);
            $this->validateParticipantCount($tour, $option, $dto->participantCount);
            $departure = $this->resolveDeparture($tour, $option, $date, $dto->tourDepartureId);

            // Snapshot the option EXACTLY as currently served in the requested
            // booking locale: the derivative texts when that derivative is
            // genuinely current, otherwise the authored source texts, with the
            // text's actual locale. A later rename, retire or regeneration
            // never rewrites what this traveler bought.
            $optionData = null;
            if ($option !== null) {
                $text = $this->translations->localizedOptionText($tour, $option, $dto->locale);
                $optionData = [
                    'id' => $option->id,
                    'title' => $text['title'],
                    'pickup_instructions' => $text['pickup_instructions'],
                    'content_locale' => $text['content_locale'],
                ];
            }

            // EGM-005 D5: Participant-count tiered pricing
            $pricing = $option !== null
                ? $this->pricingService->calculatePrice($option, $dto->participantCount, $tour)
                : $this->pricingService->calculateTourPrice($tour, $dto->participantCount);
            $pricePerPerson = $pricing['unit_price_cents'];
            $totalPrice = $pricing['total_price_cents'];
            $pricingTierId = $pricing['tier_id'];
            $pricingSnapshot = ($option !== null || $pricing['mode'] === 'tiered_per_person')
                ? array_merge($pricing, [
                    'participant_count' => $dto->participantCount,
                ])
                : null;

            // FR-027: detect price drift between page load and confirmation time
            $priceChanged = $dto->pageLoadPrice !== null && $dto->pageLoadPrice !== $pricePerPerson;

            $departureSnapshot = $departure->timingSnapshot($tour) + [
                'requested_departure_id' => $dto->tourDepartureId,
            ];
            $content = $this->translations->currentTranslation($tour, $dto->locale) ?? $tour->sourceTranslation();
            if ($content !== null) {
                $departureSnapshot['meeting'] = [
                    'meeting_point' => $content->meeting_point,
                    'instructions' => $content->important_information ?? [],
                    'content_locale' => $content->locale,
                ];
            }

            // F3 + F8: rely on the unique indexes (idempotency_key, reference)
            // as the source of truth for the concurrent same-key race. The
            // insert runs in its own savepoint so a unique-constraint failure
            // rolls back only the failed insert (Postgres otherwise aborts the
            // whole transaction), leaving the outer txn healthy for the re-read.
            // On 23505: if a row with this idempotency key now exists a peer
            // won the race — return it as a retry; otherwise it was a
            // reference collision and we regenerate and retry.
            $booking = null;
            for ($attempt = 1; $attempt <= 3; $attempt++) {
                try {
                    $booking = DB::transaction(fn () => Booking::create([
                        'reference' => Booking::generateReference(),
                        'traveler_id' => $dto->travelerId,
                        'tour_id' => $tour->id,
                        'accepted_partner_id' => $currentPartnerId,
                        'tour_option_id' => $optionData['id'] ?? null,
                        'tour_departure_id' => $departure->id,
                        'departure_snapshot' => $departureSnapshot,
                        'pricing_tier_id' => $pricingTierId,
                        'pricing_snapshot' => $pricingSnapshot,
                        // Snapshot: a later rename/retire/regeneration of the
                        // option must not rewrite what this traveler booked.
                        'tour_option_title' => $optionData['title'] ?? null,
                        'tour_option_pickup_instructions' => $optionData['pickup_instructions'] ?? null,
                        'tour_option_content_locale' => $optionData['content_locale'] ?? null,
                        'tour_date' => $departure->local_date,
                        'start_time' => $departure->local_time,
                        'participant_count' => $dto->participantCount,
                        'price_per_person' => $pricePerPerson,
                        'total_price' => $totalPrice,
                        'currency' => $tour->currency(),
                        'status' => Booking::STATUS_PENDING_PAYMENT,
                        'idempotency_key' => $dto->idempotencyKey,
                        'cancellation_policy' => $tour->cancellation_policy ?? 'Free cancellation up to 24 hours before the tour start time.',
                        'cancellation_window_hours' => $tour->cancellation_window_hours ?? 24,
                        'locale' => $dto->locale,
                        'pending_expires_at' => now()->addMinutes(15),
                    ]), 1);
                    break;
                } catch (QueryException $e) {
                    if (($e->errorInfo[0] ?? null) !== '23505') {
                        throw $e;
                    }

                    $existing = Booking::where('idempotency_key', $dto->idempotencyKey)->first();
                    if ($existing) {
                        $this->assertSameBookingRequest($existing, $tour, $dto);
                        $existing->load('tour.translations');

                        return [$existing, false, true];
                    }

                    // Reference collision — regenerate on the next attempt.
                }
            }

            if (! $booking) {
                throw new HttpException(503, 'Unable to allocate a unique booking reference. Please try again.');
            }

            $this->audit->log(
                $booking,
                'system',
                null,
                'created',
                null,
                Booking::STATUS_PENDING_PAYMENT,
                array_filter([
                    'idempotency_key' => $dto->idempotencyKey,
                    'tour_option_id' => $option?->id,
                ]),
            );

            $booking->load('tour.translations');

            return [$booking, $priceChanged, false];
        });

        // A booking that has already left pending_payment needs no PaymentIntent.
        if ($booking->status === Booking::STATUS_EXPIRED) {
            throw new HttpException(410, 'This booking attempt has expired. Please start a new booking.');
        }

        if (in_array($booking->status, [Booking::STATUS_CONFIRMED, Booking::STATUS_COMPLETED], true)) {
            return [
                'data' => BookingResponseDTO::fromBooking($booking),
                'is_retry' => $isRetry,
                'price_changed' => $priceChanged,
                'payment' => null,
            ];
        }

        // Phase 2 — create the PaymentIntent AFTER the DB transaction commits.
        // CreatePaymentIntentAction reuses a stored client_secret on retry
        // (no duplicate intent, no Stripe call); only a fresh (or never-
        // completed) pending_payment booking hits Stripe.
        try {
            $clientSecret = $this->createPaymentIntent->execute($booking);
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::warning('PaymentIntent initialization requires recovery', [
                'booking_id' => $booking->id,
                'error_class' => $e::class,
            ]);

            throw new HttpException(503, 'Payment service temporarily unavailable. Please try again.');
        }

        return [
            'data' => BookingResponseDTO::fromBooking($booking),
            'is_retry' => $isRetry,
            'price_changed' => $priceChanged,
            'payment' => [
                'client_secret' => $clientSecret,
                'stripe_publishable_key' => config('services.payment.gateway', 'stripe') === 'stripe' ? config('services.stripe.key') : null,
                'gateway' => config('services.payment.gateway', 'stripe'),
            ],
        ];
    }

    /**
     * Resolve the option the traveler asked for, or null for a tour that
     * offers none.
     *
     * Rejections (all 422 on `tour_option_id`, never a silent fallback):
     *  - unknown id, or an id belonging to another tour (forged/foreign);
     *  - a retired option;
     *  - no selection on a tour that uses explicit options.
     *
     * Tours with no options at all keep the legacy option-less booking path.
     */
    private function resolveOption(Tour $tour, ?int $optionId): ?TourOption
    {
        if ($optionId !== null) {
            $option = TourOption::query()
                ->where('tour_id', $tour->id)
                ->whereKey($optionId)
                ->first();

            if (! $option) {
                throw ValidationException::withMessages([
                    'tour_option_id' => ['The selected option is not available for this tour.'],
                ]);
            }

            if (! $option->isActive()) {
                throw ValidationException::withMessages([
                    'tour_option_id' => ['The selected option is no longer available.'],
                ]);
            }

            return $option;
        }

        if (TourOption::query()->where('tour_id', $tour->id)->exists()) {
            throw ValidationException::withMessages([
                'tour_option_id' => ['Please select an option for this tour.'],
            ]);
        }

        return null;
    }

    private function resolveDeparture(Tour $tour, ?TourOption $option, Carbon $date, ?int $departureId): TourDeparture
    {
        if ($departureId === null) {
            $this->departures->generateDate($tour, $option, $date);
        }

        $candidates = $tour->departures()
            ->with('tourOption')
            ->where('tour_option_id', $option?->id)
            ->when(
                $departureId !== null,
                fn ($query) => $query->whereKey($departureId),
                fn ($query) => $query->where('local_date', $date->toDateString()),
            )
            ->active()
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $candidates = $candidates->filter(fn (TourDeparture $departure) => $departure->isBookable()
            && $this->departures->matchesSchedule($tour, $departure));

        $supplied = $candidates->first();
        if ($departureId !== null && $supplied !== null && $supplied->local_date !== $date->toDateString()) {
            throw ValidationException::withMessages(['tour_date' => ['Select the local date of the offered departure.']]);
        }

        if ($candidates->count() > 1) {
            $message = 'Select a departure time for this date.';
            throw new HttpResponseException(response()->json([
                'code' => 'DEPARTURE_REQUIRED_FOR_DATE',
                'message' => $message,
                'errors' => ['tour_departure_id' => [$message]],
            ], 422));
        }

        return $supplied ?? throw new ConflictHttpException('SCHEDULE_UNAVAILABLE');
    }

    private function validateParticipantCount(Tour $tour, ?TourOption $option, int $count): void
    {
        $min = max(1, (int) ($tour->group_size_min ?? 1));
        $max = (int) ($option->group_size_max ?? $tour->group_size_max ?? 10);

        if ($count < $min || $count > $max) {
            throw ValidationException::withMessages([
                'participant_count' => ["Participant count must be between {$min} and {$max}."],
            ]);
        }
    }

    private function assertSameBookingRequest(Booking $booking, Tour $tour, CreateBookingDTO $dto): void
    {
        if ((int) $booking->traveler_id !== $dto->travelerId
            || (int) $booking->tour_id !== $tour->id
            || $booking->tour_option_id !== $dto->tourOptionId
            || data_get($booking->departure_snapshot, 'requested_departure_id', $booking->tour_departure_id) !== $dto->tourDepartureId
            || $booking->tour_date->toDateString() !== $dto->tourDate
            || $booking->participant_count !== $dto->participantCount) {
            throw new ConflictHttpException('This Idempotency-Key is already in use.');
        }
    }
}
