<?php

namespace App\Domains\Booking\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** @property CarbonImmutable|null $last_message_at */
final class BookingConversation extends Model
{
    protected $fillable = ['booking_id', 'traveler_user_id', 'supplier_user_id'];

    protected function casts(): array
    {
        return [
            'booking_id' => 'integer',
            'traveler_user_id' => 'integer',
            'supplier_user_id' => 'integer',
            'traveler_read_id' => 'integer',
            'supplier_read_id' => 'integer',
            'last_message_id' => 'integer',
            'last_message_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Booking, $this> */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    /** @return HasMany<BookingMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(BookingMessage::class);
    }
}
