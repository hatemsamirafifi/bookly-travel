<?php

namespace App\Domains\Payment\Models;

use Illuminate\Database\Eloquent\Model;

class StripeWebhookEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'stripe_event_id',
        'event_type',
        'processing_status',
        'payload_hash',
        'raw_payload',
        'financial_facts',
        'processed_at',
        'reconciled_at',
        'reconcile_due_at',
        'lease_expires_at',
        'lease_token',
        'reconcile_attempts',
        'unresolved_reason',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'processed_at' => 'datetime',
            'financial_facts' => 'array',
            'reconciled_at' => 'datetime',
            'reconcile_due_at' => 'datetime',
            'lease_expires_at' => 'datetime',
            'reconcile_attempts' => 'integer',
        ];
    }
}
