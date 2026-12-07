<?php

namespace App\Domains\Booking\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class BookingMessage extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['sender_type', 'sender_user_id', 'client_request_id', 'body'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Booking messages are immutable.'));
    }

    protected function casts(): array
    {
        return ['sender_user_id' => 'integer', 'created_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }
}
