<?php

namespace App\Domains\Payment\Models;

use Illuminate\Database\Eloquent\Model;

/** @property array<string, string> $metadata */
class PaymentIntentRequest extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $hidden = ['client_secret'];

    protected $fillable = [
        'id',
        'booking_id',
        'idempotency_key',
        'amount',
        'currency',
        'provider_account',
        'livemode',
        'destination_account_id',
        'application_fee_amount',
        'partner_id',
        'metadata',
        'replaces_payment_intent_id',
        'stripe_payment_intent_id',
        'client_secret',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'booking_id' => 'integer',
            'amount' => 'integer',
            'livemode' => 'boolean',
            'application_fee_amount' => 'integer',
            'partner_id' => 'integer',
            'metadata' => 'array',
            'client_secret' => 'encrypted',
            'resolved_at' => 'datetime',
        ];
    }
}
