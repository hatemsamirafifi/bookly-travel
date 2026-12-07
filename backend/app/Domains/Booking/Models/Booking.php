<?php

namespace App\Domains\Booking\Models;

use App\Domains\Admin\Models\GovernanceAuditLog;
use App\Domains\Partner\Models\Partner;
use App\Domains\Partner\Models\PricingTier;
use App\Domains\Payment\Models\Payment;
use App\Models\GuestIdentity;
use App\Models\Tour;
use App\Models\TourDeparture;
use App\Models\TourOption;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use LogicException;

/**
 * @property array<string, mixed>|null $pricing_snapshot
 * @property array<string, mixed>|null $departure_snapshot
 * @property-read TourDeparture|null $departure
 * @property-read PricingTier|null $pricingTier
 */
class Booking extends Model
{
    protected static function booted(): void
    {
        static::creating(function (Booking $booking) {
            if (empty($booking->idempotency_key)) {
                $booking->idempotency_key = Str::uuid()->toString();
            }
        });

        static::updating(function (Booking $booking): void {
            if ($booking->isDirty(['departure_snapshot', 'tour_option_pickup_instructions', 'tour_option_content_locale'])) {
                throw new LogicException('Purchased meeting and pickup terms are immutable.');
            }
        });
    }

    public const STATUS_PENDING_PAYMENT = 'pending_payment';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_NO_SHOW = 'no_show';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_CANCELLATION_REQUESTED = 'cancellation_requested';

    public const REFERENCE_PREFIX = 'BKO-';

    public const REFERENCE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public const REFERENCE_LENGTH = 6;

    protected $fillable = [
        'reference',
        'traveler_id',
        'guest_identity_id',
        'tour_id',
        'accepted_partner_id',
        'confirmed_charge_effect_id',
        'tour_option_id',
        'tour_option_title',
        'tour_option_pickup_instructions',
        'tour_option_content_locale',
        'tour_date',
        'start_time',
        'participant_count',
        'price_per_person',
        'total_price',
        'currency',
        'status',
        'idempotency_key',
        'cancellation_policy',
        'cancellation_window_hours',
        'cancelled_at',
        'cancellation_reason',
        'confirmation_email_sent_at',
        'locale',
        'anonymized_at',
        'stripe_payment_intent_id',
        'stripe_invoice_id',
        'stripe_invoice_url',
        'stripe_invoice_pdf',
        'stripe_invoice_status',
        'payment_confirmed_at',
        'pending_expires_at',
        'voucher_generated_at',
        'voucher_content_hash',
        'tour_departure_id',
        'pricing_tier_id',
        'pricing_snapshot',
        'departure_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'tour_date' => 'date',
            'start_time' => 'datetime:H:i:s',
            'tour_option_id' => 'integer',
            'participant_count' => 'integer',
            'price_per_person' => 'integer',
            'total_price' => 'integer',
            'cancellation_window_hours' => 'integer',
            'cancelled_at' => 'datetime',
            'confirmation_email_sent_at' => 'datetime',
            'anonymized_at' => 'datetime',
            'payment_confirmed_at' => 'datetime',
            'pending_expires_at' => 'datetime',
            'voucher_generated_at' => 'datetime',
            'tour_departure_id' => 'integer',
            'pricing_tier_id' => 'integer',
            'pricing_snapshot' => 'array',
            'departure_snapshot' => 'array',
        ];
    }

    /** @param Builder<Booking> $query */
    public function scopeForSupplier(Builder $query, int $partnerId): void
    {
        $query->whereRelation('tour', 'partner_id', $partnerId)
            ->where(fn (Builder $query) => $query->whereNull('accepted_partner_id')
                ->orWhere('accepted_partner_id', $partnerId));
    }

    /** @return array<string, mixed>|null */
    public function purchasedDeparture(): ?array
    {
        $snapshot = $this->getAttribute('departure_snapshot');
        if (is_array($snapshot)) {
            return array_intersect_key($snapshot, array_flip([
                'id', 'starts_at', 'local_date', 'local_time', 'timezone', 'utc_offset',
                'experience_end_date', 'experience_ends_at', 'duration_minutes',
            ]));
        }

        $departure = $this->relationLoaded('departure') ? $this->departure : null;
        if ($departure === null || $departure->tour_id !== $this->tour_id
            || $departure->local_date !== $this->tour_date->toDateString()
            || $departure->tour_option_id !== $this->tour_option_id) {
            return null;
        }

        return [
            'id' => $departure->id,
            'starts_at' => $departure->starts_at->toIso8601String(),
            'timezone' => $departure->timezone,
            'local_date' => $departure->local_date,
            'local_time' => $departure->local_time,
        ];
    }

    /** @return array<string, mixed>|null */
    public function purchasedMeeting(): ?array
    {
        $departure = $this->getAttribute('departure_snapshot');
        $meeting = is_array($departure) && is_array($departure['meeting'] ?? null)
            ? $departure['meeting'] : [];
        $point = $meeting['meeting_point'] ?? null;
        $instructions = $meeting['instructions'] ?? [];
        $pickup = $this->tour_option_pickup_instructions;

        if (blank($point) && $instructions === [] && blank($pickup)) {
            return null;
        }

        return [
            'meeting_point' => $point,
            'instructions' => $instructions,
            'content_locale' => $meeting['content_locale'] ?? null,
            'pickup_instructions' => $pickup,
            'pickup_content_locale' => $this->tour_option_content_locale,
            'timezone' => $departure['timezone'] ?? null,
        ];
    }

    public function supplierTourTitle(): string
    {
        $translations = $this->tour->translations;

        return $translations->firstWhere('locale', $this->locale)->title
            ?? $this->tour->sourceTranslation()->title
            ?? $translations->firstWhere('locale', 'en')->title
            ?? '';
    }

    /** @return BelongsTo<Partner, $this> */
    public function acceptedSupplier(): BelongsTo
    {
        return $this->belongsTo(Partner::class, 'accepted_partner_id');
    }

    public function traveler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'traveler_id');
    }

    public function guestIdentity(): BelongsTo
    {
        return $this->belongsTo(GuestIdentity::class);
    }

    public function tour(): BelongsTo
    {
        return $this->belongsTo(Tour::class);
    }

    /**
     * The purchased tour option (null for legacy bookings and for tours that
     * offer no options). The title / pickup instructions shown for a booking
     * come from the snapshot columns — captured in the booking's requested
     * locale (see `tour_option_content_locale` for the text's actual language)
     * — not from this live relation.
     */
    public function tourOption(): BelongsTo
    {
        return $this->belongsTo(TourOption::class);
    }

    /**
     * The explicit departure booked (EGM-005 D3); null for legacy
     * date-based bookings.
     *
     * @return BelongsTo<TourDeparture, $this>
     */
    public function departure(): BelongsTo
    {
        return $this->belongsTo(TourDeparture::class, 'tour_departure_id');
    }

    /**
     * The participant-count tier resolved at purchase time (EGM-005 D5).
     * The immutable `pricing_snapshot` array is the authoritative price
     * record; the live tier may have been re-priced since.
     *
     * @return BelongsTo<PricingTier, $this>
     */
    public function pricingTier(): BelongsTo
    {
        return $this->belongsTo(PricingTier::class, 'pricing_tier_id');
    }

    /**
     * The snapshotted option rendering exactly as served to the traveler at
     * purchase time, or null for option-less bookings.
     *
     * @return array{id: int, title: string, pickup_instructions: ?string, content_locale: ?string}|null
     */
    public function bookingOption(): ?array
    {
        if ($this->tour_option_id === null) {
            return null;
        }

        return [
            'id' => (int) $this->tour_option_id,
            'title' => (string) ($this->tour_option_title ?? ''),
            'pickup_instructions' => $this->tour_option_pickup_instructions,
            'content_locale' => $this->tour_option_content_locale,
        ];
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(BookingAuditLog::class);
    }

    /**
     * Unified governance audit entries written by admin actions (Spec 013).
     * Inverse of GovernanceAuditLog::target() morphTo — target_type='booking'.
     */
    public function governanceAuditLogs(): HasMany
    {
        return $this->hasMany(GovernanceAuditLog::class, 'target_id')
            ->where('target_type', 'booking');
    }

    public function payment(): HasOne
    {
        return $this->hasOne(Payment::class);
    }

    /** @return HasOne<Payment, $this> */
    public function supplierCharge(): HasOne
    {
        return $this->hasOne(Payment::class)->ofMany(['id' => 'max'], fn (Builder $query) => $query->where('type', 'charge'));
    }

    /**
     * All financial events for this booking — a charge plus any refund(s).
     * The audit endpoint exposes these as `linked_financial_events` (a list,
     * per audit-api.md), so this is a HasMany, not the single-row `payment()`.
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('created_at');
    }

    public static function generateReference(): string
    {
        $alphabet = self::REFERENCE_ALPHABET;
        $length = self::REFERENCE_LENGTH;
        $alphabetLength = strlen($alphabet);

        do {
            $random = '';
            for ($i = 0; $i < $length; $i++) {
                $random .= $alphabet[random_int(0, $alphabetLength - 1)];
            }
            $reference = self::REFERENCE_PREFIX . $random;
        } while (self::where('reference', $reference)->exists());

        return $reference;
    }

    /**
     * The tour start as a concrete datetime for this booking — `tour_date`
     * set to the snapshotted `start_time`, or the configured default start
     * (bookings.default_start_time, '09:00') when no start time was captured.
     * Anchors cancellation and no_show cutoffs to the actual start, not
     * `tour_date` midnight (F5).
     */
    public function startDateTime(): Carbon
    {
        /** @var array<string, mixed>|null $snapshot */
        $snapshot = $this->getAttribute('departure_snapshot');
        $purchasedStart = $snapshot['starts_at'] ?? null;
        if (is_string($purchasedStart)) {
            return Carbon::parse($purchasedStart)->utc();
        }

        if ($this->tour_departure_id !== null) {
            /** @var TourDeparture|null $departure */
            $departure = $this->relationLoaded('departure') ? $this->departure : $this->departure()->first();
            if ($departure !== null) {
                return $departure->starts_at->copy()->utc();
            }
        }

        // `start_time` is cast `datetime:H:i:s` and `tour_date` is cast `date`;
        // both return Carbon at runtime, but larastan types them as string
        // because of the format suffixes — so parse them explicitly here.
        $time = $this->start_time
            ? Carbon::parse($this->start_time)->format('H:i:s')
            : config('bookings.default_start_time', '09:00');

        [$h, $m, $s] = array_pad(explode(':', $time), 3, '0');

        return Carbon::parse($this->tour_date)->startOfDay()->setTime((int) $h, (int) $m, (int) $s);
    }

    public function canCancel(): bool
    {
        if ($this->status !== self::STATUS_CONFIRMED) {
            return false;
        }

        if ($this->cancellation_window_hours === null) {
            return true;
        }

        $deadline = $this->startDateTime()->subHours($this->cancellation_window_hours);

        return now()->lt($deadline);
    }

    /**
     * Guard admin booking-status transitions (FR-009, data-model.md §5).
     *
     * Returns true only for admin-initiated transitions the admin surface is
     * allowed to record. Transitions with a financial side-effect
     * (confirmed → cancellation_requested|cancelled) are allowed here — the
     * TransitionBookingStatusAction delegates the refund to Spec 008 and only
     * logs the booking.transition audit entry; this guard does NOT execute
     * the refund. Phase A6 (D05): new attendance marks are retired —
     * `no_show` is no longer an allowed outgoing target of `confirmed`.
     * Historical `no_show` rows and their reads are preserved unchanged.
     */
    public function canTransitionTo(string $to): bool
    {
        $allowed = [
            self::STATUS_CONFIRMED => [
                self::STATUS_COMPLETED,
                self::STATUS_CANCELLATION_REQUESTED,
                self::STATUS_CANCELLED,
            ],
            self::STATUS_CANCELLATION_REQUESTED => [
                self::STATUS_CANCELLED,
            ],
            self::STATUS_PENDING_PAYMENT => [
                self::STATUS_EXPIRED,
            ],
        ];

        return in_array($to, $allowed[$this->status] ?? [], true);
    }

    public static function formatPrice(int $amount, string $currency): string
    {
        return Tour::formatPrice($amount, $currency);
    }
}
