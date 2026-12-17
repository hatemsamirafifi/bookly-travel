<?php

namespace App\Domains\Booking\Models;

use Illuminate\Database\Eloquent\Model;

class BookingNotificationIntent extends Model
{
    public const CONFIRMATION = 'confirmation';

    public const MESSAGE = 'booking_message';

    public const CANCELLATION = 'cancellation';

    public const ADMINISTRATOR_ALERT = 'administrator_alert';

    public const TRAVELER = 'traveler';

    public const SUPPLIER = 'supplier';

    public const ADMINISTRATOR = 'administrator';

    protected $fillable = [
        'deduplication_key',
        'booking_id',
        'purpose',
        'recipient_kind',
        'recipient_user_id',
        'partner_id',
        'alert_reason',
        'subject_type',
        'subject_id',
        'next_attempt_at',
    ];

    protected function casts(): array
    {
        return [
            'booking_id' => 'integer',
            'recipient_user_id' => 'integer',
            'partner_id' => 'integer',
            'subject_id' => 'integer',
            'attempts' => 'integer',
            'next_attempt_at' => 'datetime',
            'lease_expires_at' => 'datetime',
            'sent_at' => 'datetime',
            'skipped_at' => 'datetime',
            'ambiguous_at' => 'datetime',
        ];
    }
}
