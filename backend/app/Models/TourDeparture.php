<?php

namespace App\Models;

use App\Domains\Booking\Models\Booking;
use App\Domains\Partner\Models\AvailabilityRule;
use App\Domains\Search\Services\TourPublicCacheService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A concrete occurrence of a tour, with an option when the tour uses options.
 *
 * `starts_at` is the authoritative UTC instant; `timezone`/`local_date`/
 * `local_time` are cached display projections of the same instant in the
 * operating location's IANA timezone.
 *
 * @property int $tour_id
 * @property int|null $tour_option_id
 * @property Carbon $starts_at
 * @property string $timezone
 * @property string $local_date
 * @property string $local_time
 * @property int|null $capacity
 * @property int $booking_cutoff_hours
 * @property int|null $calendar_days
 * @property bool|null $authored_manually
 * @property string $status
 * @property int|null $recurrence_rule_id
 * @property-read Tour $tour
 * @property-read TourOption|null $tourOption
 * @property-read AvailabilityRule|null $recurrenceRule
 */
class TourDeparture extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_WITHDRAWING = 'withdrawing';

    protected $fillable = [
        'tour_id',
        'tour_option_id',
        'starts_at',
        'timezone',
        'local_date',
        'local_time',
        'capacity',
        'booking_cutoff_hours',
        'calendar_days',
        'authored_manually',
        'status',
        'recurrence_rule_id',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'capacity' => 'integer',
            'booking_cutoff_hours' => 'integer',
            'calendar_days' => 'integer',
            'authored_manually' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saved(function (self $departure): void {
            self::invalidateForTour((int) $departure->tour_id);
        });

        static::deleted(function (self $departure): void {
            self::invalidateForTour((int) $departure->tour_id);
        });
    }

    private static function invalidateForTour(int $tourId): void
    {
        app(TourPublicCacheService::class)->forgetDetailAfterCommit(
            Tour::query()->whereKey($tourId)->pluck('slug')->filter()->values()->all()
        );
    }

    public function tour(): BelongsTo
    {
        return $this->belongsTo(Tour::class);
    }

    public function tourOption(): BelongsTo
    {
        return $this->belongsTo(TourOption::class);
    }

    public function recurrenceRule(): BelongsTo
    {
        return $this->belongsTo(AvailabilityRule::class, 'recurrence_rule_id');
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class, 'tour_departure_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function isBookable(): bool
    {
        return $this->status === self::STATUS_ACTIVE
            && now()->lt($this->starts_at->copy()->subHours($this->booking_cutoff_hours));
    }

    public function timingSnapshot(Tour $tour): array
    {
        $start = $this->starts_at->copy()->utc();
        $localStart = $start->copy()->setTimezone($this->timezone);
        $calendarDays = $this->recurrence_rule_id === null
            ? ($this->calendar_days ?? 0)
            : ($this->recurrenceRule->calendar_days ?? 0);
        $elapsedEnd = $calendarDays > 0 ? null : $start->copy()->addMinutes($tour->duration_minutes);
        $localEnd = $elapsedEnd?->copy()->setTimezone($this->timezone)
            ?? $localStart->copy()->addDays(max(0, $calendarDays - 1));

        return [
            'id' => $this->id,
            'starts_at' => $start->toIso8601String(),
            'local_date' => $this->local_date,
            'local_time' => $this->local_time,
            'timezone' => $this->timezone,
            'utc_offset' => $localStart->format('P'),
            'experience_end_date' => $localEnd->toDateString(),
            'experience_ends_at' => $elapsedEnd?->toIso8601String(),
            'duration_minutes' => $tour->duration_minutes,
        ];
    }

    public function hasPendingPayments(): bool
    {
        return $this->bookings()
            ->where('status', Booking::STATUS_PENDING_PAYMENT)
            ->where(fn (Builder $query) => $query
                ->whereNull('pending_expires_at')
                ->orWhere('pending_expires_at', '>', now()))
            ->exists();
    }

    /**
     * Seats already reserved on this departure: confirmed/completed bookings
     * count unconditionally; pending_payment bookings count only while their
     * `pending_expires_at` is in the future (expired pendings release their
     * hold, per design §4.4 rule 4).
     */
    public function reservedCapacity(): int
    {
        return (int) $this->bookings()
            ->where(function (Builder $query): void {
                $query
                    ->whereIn('status', [Booking::STATUS_CONFIRMED, Booking::STATUS_COMPLETED])
                    ->orWhere(function (Builder $sub): void {
                        $sub
                            ->where('status', Booking::STATUS_PENDING_PAYMENT)
                            ->where('pending_expires_at', '>', now());
                    });
            })
            ->sum('participant_count');
    }

    /**
     * Seats left on this departure, floored at zero (over-holds never
     * produce negative availability).
     */
    public function remainingCapacity(): int
    {
        return max(0, $this->capacity - $this->reservedCapacity());
    }
}
