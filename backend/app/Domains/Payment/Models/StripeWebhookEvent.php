<?php

namespace App\Domains\Payment\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $stripe_event_id
 * @property string $event_type
 * @property string $processing_status
 * @property string $payload_hash
 * @property string|null $raw_payload
 * @property array<string, mixed>|null $financial_facts
 * @property Carbon|null $processed_at
 * @property Carbon|null $reconciled_at
 * @property Carbon|null $reconcile_due_at
 * @property Carbon|null $lease_expires_at
 * @property string|null $lease_token
 * @property int $reconcile_attempts
 * @property string|null $unresolved_reason
 * @property Carbon|null $quarantined_at
 * @property string|null $quarantine_reason
 * @property string|null $quarantine_class
 * @property Carbon|null $quarantine_released_at
 * @property int|null $quarantine_released_by_user_id
 * @property int $quarantine_release_count
 * @property int $quarantine_attempt_floor
 * @property Carbon|null $created_at
 */
class StripeWebhookEvent extends Model
{
    public const UPDATED_AT = null;

    public const STATUS_RECEIVED = 'received';

    public const STATUS_PROCESSED = 'processed';

    public const STATUS_UNRESOLVED = 'unresolved';

    public const STATUS_QUARANTINED = 'quarantined';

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
        'quarantined_at',
        'quarantine_reason',
        'quarantine_class',
        'quarantine_released_at',
        'quarantine_released_by_user_id',
        'quarantine_release_count',
        'quarantine_attempt_floor',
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
            'quarantined_at' => 'datetime',
            'quarantine_released_at' => 'datetime',
            'quarantine_released_by_user_id' => 'integer',
            'quarantine_release_count' => 'integer',
            'quarantine_attempt_floor' => 'integer',
        ];
    }

    public function isQuarantined(): bool
    {
        return $this->quarantined_at !== null
            && $this->processing_status === self::STATUS_QUARANTINED;
    }

    /** @return BelongsTo<User, $this> */
    public function quarantineReleasedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'quarantine_released_by_user_id');
    }
}
