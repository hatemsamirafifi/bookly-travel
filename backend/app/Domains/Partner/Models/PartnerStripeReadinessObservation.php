<?php

namespace App\Domains\Partner\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Read-only record of a trustworthy Stripe Connect readiness observation for a
 * partner account and provider mode. Observations are written by verified
 * Connect flows; this model exposes them for finance readiness reads.
 *
 * @property int $id
 * @property int $partner_id
 * @property string $stripe_account_id
 * @property bool $livemode
 * @property CarbonImmutable $observed_at
 * @property string $source
 * @property string|null $source_event_id
 * @property CarbonImmutable|null $source_event_created_at
 * @property int|null $source_sequence
 * @property bool $charges_enabled
 * @property bool $payouts_enabled
 * @property bool $details_submitted
 * @property bool $onboarding_completed
 * @property bool $is_conflicting
 */
class PartnerStripeReadinessObservation extends Model
{
    public const SOURCE_STRIPE_WEBHOOK = 'stripe_webhook';

    public const SOURCE_STRIPE_ACCOUNT_CREATE = 'stripe_account_create';

    public const SOURCE_STRIPE_STATUS_SYNC = 'stripe_status_sync';

    public const SOURCE_DETERMINISTIC_OBSERVATION = 'deterministic_observation';

    public const SOURCES = [
        self::SOURCE_STRIPE_WEBHOOK,
        self::SOURCE_STRIPE_ACCOUNT_CREATE,
        self::SOURCE_STRIPE_STATUS_SYNC,
        self::SOURCE_DETERMINISTIC_OBSERVATION,
    ];

    public const FRESHNESS_HOURS = 24;

    public const STATE_MISSING = 'missing';

    public const STATE_UNKNOWN = 'unknown';

    public const STATE_RESTRICTED = 'restricted';

    public const STATE_STALE = 'stale';

    public const STATE_READY = 'ready';

    protected $table = 'partner_stripe_readiness_observations';

    protected $fillable = [
        'partner_id',
        'stripe_account_id',
        'livemode',
        'observed_at',
        'source',
        'source_event_id',
        'source_event_created_at',
        'source_sequence',
        'charges_enabled',
        'payouts_enabled',
        'details_submitted',
        'onboarding_completed',
        'is_conflicting',
    ];

    protected function casts(): array
    {
        return [
            'livemode' => 'boolean',
            'charges_enabled' => 'boolean',
            'payouts_enabled' => 'boolean',
            'details_submitted' => 'boolean',
            'onboarding_completed' => 'boolean',
            'is_conflicting' => 'boolean',
            'observed_at' => 'immutable_datetime',
            'source_event_created_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'partner_id' => 'integer',
            'source_sequence' => 'integer',
        ];
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }
}
