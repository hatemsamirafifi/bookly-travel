<?php

namespace App\Domains\Booking\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class BookingMessageReport extends Model
{
    public const REASONS = ['fraud', 'harassment', 'spam', 'other'];

    protected $fillable = ['message_id', 'reporter_type', 'reporter_user_id', 'reason'];

    protected function casts(): array
    {
        return ['reviewed_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<BookingMessage, $this> */
    public function message(): BelongsTo
    {
        return $this->belongsTo(BookingMessage::class, 'message_id');
    }
}
