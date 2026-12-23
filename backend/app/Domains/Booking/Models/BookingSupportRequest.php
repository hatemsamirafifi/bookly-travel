<?php

namespace App\Domains\Booking\Models;

use App\Domains\Partner\Models\Partner;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A booking-linked support case owned by a historical accepted supplier.
 * Cases carry their own open/resolved lifecycle and are authorized strictly
 * through accepted-supplier ownership (with legacy corroboration where
 * `accepted_partner_id` is null).
 */
class BookingSupportRequest extends Model
{
    public const CATEGORY_PAYMENT_OR_REFUND = 'payment_or_refund';

    public const CATEGORY_BOOKING_OR_CANCELLATION = 'booking_or_cancellation';

    public const CATEGORY_OTHER_BOOKING_ISSUE = 'other_booking_issue';

    public const CATEGORIES = [
        self::CATEGORY_PAYMENT_OR_REFUND,
        self::CATEGORY_BOOKING_OR_CANCELLATION,
        self::CATEGORY_OTHER_BOOKING_ISSUE,
    ];

    public const STATUS_OPEN = 'open';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_RESOLVED,
    ];

    public const MAX_TEXT_LENGTH = 2000;

    public const REFERENCE_PREFIX = 'BSR-';

    public const REFERENCE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public const REFERENCE_LENGTH = 10;

    protected $table = 'booking_support_requests';

    protected $fillable = [
        'reference',
        'booking_id',
        'accepted_partner_id',
        'created_by_user_id',
        'category',
        'status',
        'assigned_to_user_id',
        'assigned_at',
        'follow_up_of_request_id',
        'request_body',
        'resolution_body',
        'resolved_by_user_id',
        'resolved_at',
        'version',
        'idempotency_key',
        'payload_fingerprint',
    ];

    protected function casts(): array
    {
        return [
            'booking_id' => 'integer',
            'accepted_partner_id' => 'integer',
            'created_by_user_id' => 'integer',
            'assigned_to_user_id' => 'integer',
            'follow_up_of_request_id' => 'integer',
            'resolved_by_user_id' => 'integer',
            'version' => 'integer',
            'assigned_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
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
        } while (self::query()->where('reference', $reference)->exists());

        return $reference;
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function acceptedSupplier(): BelongsTo
    {
        return $this->belongsTo(Partner::class, 'accepted_partner_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_user_id');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by_user_id');
    }

    public function followUpOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'follow_up_of_request_id');
    }
}
