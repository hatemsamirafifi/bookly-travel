<?php

namespace App\Domains\Payment\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $booking_id
 * @property int|null $charge_effect_id
 * @property string $status
 * @property string|null $idempotency_key
 * @property int|null $requested_amount
 * @property bool $reverse_transfer
 * @property bool $refund_application_fee
 * @property bool $legacy_intent_request
 * @property string|null $provider_refund_id
 * @property Carbon|null $first_attempted_at
 * @property Carbon|null $lease_expires_at
 * @property string|null $lease_token
 * @property int $attempts
 */
class RefundCommand extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_UNRESOLVED = 'unresolved';

    public const STATUS_COMPLETE = 'complete';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'requested_amount' => 'integer',
            'reverse_transfer' => 'boolean',
            'refund_application_fee' => 'boolean',
            'legacy_intent_request' => 'boolean',
            'first_attempted_at' => 'datetime',
            'next_attempt_at' => 'datetime',
            'lease_expires_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }
}
