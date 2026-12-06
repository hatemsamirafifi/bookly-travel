<?php

namespace App\Domains\Booking\Actions;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Queries\SupplierBookingSchedule;
use App\Models\Tour;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class GetPartnerBookingsAction
{
    /**
     * @param  array{tour_slug?: string, tour_id?: int, status?: string, date_from?: string, date_to?: string, page?: int, period?: string, search?: string}  $filters
     */
    public function execute(int $partnerId, array $filters, bool $canContact): array
    {
        $query = Booking::forSupplier($partnerId)
            ->when(isset($filters['tour_slug']), fn (Builder $query) => $query->whereRelation('tour', 'slug', $filters['tour_slug']))
            ->when(isset($filters['tour_id']), fn (Builder $query) => $query->where('bookings.tour_id', $filters['tour_id']))
            ->when(isset($filters['status']), fn (Builder $query) => $query->where('bookings.status', $filters['status']))
            ->when(isset($filters['date_from']), fn (Builder $query) => $query->where('bookings.tour_date', '>=', $filters['date_from']))
            ->when(isset($filters['date_to']), fn (Builder $query) => $query->where('bookings.tour_date', '<=', $filters['date_to']));

        $period = $filters['period'] ?? null;
        $now = Carbon::now('UTC');

        if ($period === 'upcoming' || $period === 'history') {
            $comparison = $period === 'history' ? '<' : '>=';
            SupplierBookingSchedule::joinLegacyDeparture($query);
            $start = SupplierBookingSchedule::START;
            $query->where(fn (Builder $query) => $query
                ->whereRaw("{$start} {$comparison} ?", [$now->toIso8601String()])
                ->orWhere(fn (Builder $legacy) => $legacy->whereRaw("{$start} is null")
                    ->where('bookings.tour_date', $comparison, $now->toDateString())));
        } elseif ($period === null && ! isset($filters['date_from'])) {
            $query->where('bookings.tour_date', '>=', now()->toDateString());
        }

        $search = trim($filters['search'] ?? '');
        if ($search !== '') {
            $pattern = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $query->where(function (Builder $query) use ($pattern, $canContact): void {
                $query->whereRaw("reference ILIKE ? ESCAPE '!'", [$pattern]);
                if ($canContact) {
                    $query->orWhereHas('traveler', fn (Builder $traveler) => $traveler->whereRaw("name ILIKE ? ESCAPE '!'", [$pattern]));
                }
            });
        }

        $counts = (clone $query)->join('tours', 'tours.id', '=', 'bookings.tour_id')
            ->selectRaw('tours.slug, bookings.status, count(*) as booking_count')
            ->groupBy('tours.slug', 'bookings.status')
            ->toBase()->get();

        $total = (int) $counts->sum('booking_count');
        $byStatus = $counts->groupBy('status')->map(fn ($rows) => $rows->sum('booking_count'));
        $byTour = $counts->groupBy('slug')->map(fn ($rows) => [
            'confirmed' => $rows->where('status', Booking::STATUS_CONFIRMED)->sum('booking_count'),
            'total' => $rows->sum('booking_count'),
        ]);

        $paginator = $query->with(['tour.translations', 'supplierCharge', 'departure'])
            ->when($canContact, fn (Builder $query) => $query->with('traveler:id,name'))
            ->orderBy('bookings.tour_date', $period === 'upcoming' ? 'asc' : 'desc')
            ->orderByRaw('start_time ' . ($period === 'upcoming' ? 'asc' : 'desc') . ' nulls last')
            ->orderByDesc('bookings.id')
            ->paginate(25, ['bookings.*'], 'page', (int) ($filters['page'] ?? 1), $total);

        return [
            'data' => $paginator->getCollection()->map(function (Booking $booking) use ($canContact): array {
                $departure = $booking->purchasedDeparture();
                $option = $booking->bookingOption();

                return [
                    'id' => $booking->id,
                    'reference' => $booking->reference,
                    ...($canContact ? ['traveler_name' => $booking->traveler->name ?? ''] : []),
                    'tour' => ['id' => $booking->tour_id, 'slug' => $booking->tour->slug, 'title' => $booking->supplierTourTitle()],
                    'tour_date' => $booking->tour_date->toDateString(),
                    'tour_time' => isset($departure['local_time']) ? substr($departure['local_time'], 0, 5) : $booking->start_time?->format('H:i'),
                    'departure' => $departure,
                    'option' => $option === null ? null : ['id' => $option['id'], 'title' => $option['title']],
                    'participant_count' => $booking->participant_count,
                    'total_participants' => $booking->participant_count,
                    'total_price' => [
                        'amount' => $booking->total_price,
                        'currency' => $booking->currency,
                        'formatted' => Booking::formatPrice($booking->total_price, $booking->currency),
                    ],
                    'currency' => $booking->currency,
                    'status' => $booking->status,
                    'payment_status' => $booking->supplierCharge?->status,
                    'created_at' => $booking->created_at->toIso8601String(),
                ];
            })->values()->all(),
            'aggregates' => [
                'total_bookings' => $paginator->total(),
                'by_status' => array_replace(array_fill_keys(['confirmed', 'completed', 'cancelled', 'no_show'], 0), $byStatus->all()),
                'by_tour' => (object) $byTour->all(),
            ],
            'tours' => Tour::query()->where('partner_id', $partnerId)
                ->whereHas('bookings', fn (Builder $query) => $query->whereNull('accepted_partner_id')
                    ->orWhere('accepted_partner_id', $partnerId))
                ->with('translations')->orderBy('slug')->limit(100)->get()->map(fn (Tour $tour) => [
                    'id' => $tour->id,
                    'title' => $tour->sourceTranslation()->title ?? $tour->slug,
                ])->values(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }
}
