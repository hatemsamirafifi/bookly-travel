<?php

namespace App\Domains\Partner\Models;

use App\Domains\Admin\Models\GovernanceAuditLog;
use App\Domains\Search\Services\TourPublicCacheService;
use App\Enums\PartnerStatus;
use App\Models\Tour;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Partner extends Model
{
    protected $fillable = [
        'user_id',
        'stripe_account_id',
        'stripe_charges_enabled',
        'stripe_payouts_enabled',
        'stripe_onboarding_completed',
        'stripe_details_submitted',
        'role',
        'onboarding_status',
        'is_active',
        'invited_by_admin',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'invited_by_admin' => 'boolean',
            'stripe_charges_enabled' => 'boolean',
            'stripe_payouts_enabled' => 'boolean',
            'stripe_onboarding_completed' => 'boolean',
            'stripe_details_submitted' => 'boolean',
        ];
    }

    /** @var list<array{id: int, slug: string, content_version: int}> */
    private array $transientDeletionTargets = [];

    protected static function booted(): void
    {
        static::saved(function (Partner $partner): void {
            // saved fires before originals synchronize; unlike wasChanged,
            // dirty facts do not repeat a preceding update on a no-op save.
            if (! $partner->isDirty(['onboarding_status', 'is_active'])) {
                return;
            }

            $targets = app(TourPublicCacheService::class)->captureOwnerTargets((int) $partner->id);
            if ($targets === []) {
                return;
            }

            app(TourPublicCacheService::class)->invalidateOwnerTargetsAfterCommit($targets);
        });

        static::deleting(function (Partner $partner): void {
            $partner->transientDeletionTargets = app(TourPublicCacheService::class)->captureOwnerTargets((int) $partner->id);
        });

        static::deleted(function (Partner $partner): void {
            $targets = $partner->transientDeletionTargets;
            $partner->transientDeletionTargets = [];
            if ($targets === []) {
                return;
            }

            app(TourPublicCacheService::class)->invalidateOwnerTargetsAfterCommit($targets);
        });
    }

    public function isPayoutReady(): bool
    {
        return ! empty($this->stripe_account_id) && $this->stripe_charges_enabled && $this->stripe_payouts_enabled;
    }

    public function isPubliclyEligible(): bool
    {
        return $this->onboarding_status === 'approved' && $this->is_active;
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopePubliclyEligible(Builder $query): Builder
    {
        return $query->where('onboarding_status', 'approved')->where('is_active', true);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<Tour, $this> */
    public function tours(): HasMany
    {
        return $this->hasMany(Tour::class, 'partner_id');
    }

    public function profile(): HasOne
    {
        return $this->hasOne(PartnerProfile::class);
    }

    /**
     * Governance audit entries targeting this partner (morph map `partner`).
     *
     * @return HasMany<GovernanceAuditLog, $this>
     */
    public function governanceAuditLogs(): HasMany
    {
        return $this->hasMany(GovernanceAuditLog::class, 'target_id')
            ->where('target_type', 'partner');
    }

    public function settings(): HasOne
    {
        return $this->hasOne(PartnerSettings::class);
    }

    /** @return HasMany<PartnerMembership, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(PartnerMembership::class);
    }

    /** @return HasMany<PartnerMemberInvitation, $this> */
    public function memberInvitations(): HasMany
    {
        return $this->hasMany(PartnerMemberInvitation::class);
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class);
    }

    public function unreadNotifications(): HasMany
    {
        return $this->hasMany(Notification::class)->whereNull('read_at');
    }

    /**
     * Guard partner lifecycle transitions (FR-006, data-model.md §5).
     *
     * Allowed: pending → approved|rejected; approved → suspended;
     * suspended → approved; rejected → pending. The legacy DB default
     * `incomplete` is normalized to Pending so existing rows are governable
     * without a schema migration.
     */
    public function canTransitionTo(PartnerStatus|string $to): bool
    {
        return static::canTransition($this->onboarding_status, $to);
    }

    public static function canTransition(PartnerStatus|string|null $from, PartnerStatus|string $to): bool
    {
        $to = $to instanceof PartnerStatus ? $to->value : (string) $to;
        $from = $from instanceof PartnerStatus ? $from->value : (string) $from;
        if ($from === 'incomplete') {
            $from = PartnerStatus::Pending->value;
        }

        $allowed = [
            'pending' => ['approved', 'rejected'],
            'approved' => ['suspended'],
            'suspended' => ['approved'],
            'rejected' => ['pending'],
        ];

        return in_array($to, $allowed[$from] ?? [], true);
    }

    /**
     * FR-006: remove the partner's published tours from public discovery on
     * suspension. Tours drop to draft so Tour::shouldBeSearchable() (which
     * requires status === 'published') excludes them. `is_active` mirrors the
     * lifecycle for fast filtering. The SuspendPartnerAction audits the
     * partner.approve→suspend transition; this hook only mutates tour state.
     */
    public function removeToursFromDiscovery(): void
    {
        // Save each tour individually so the Tour::saved event fires and the
        // Scout observer re-evaluates shouldBeSearchable() (draft tours are
        // removed from the search index). A bulk ->update() bypasses model
        // events and would leave suspended partners' tours stale in the index.
        $this->tours()
            ->where('status', 'published')
            ->get()
            ->each(function (Tour $tour) {
                $tour->status = 'draft';
                $tour->save();
            });

        $this->forceFill(['is_active' => false])->save();
    }

    /**
     * Reinstate: flip `is_active` back on. Tours are NOT auto-republished —
     * the partner must resubmit them for admin approval (pending_review),
     * preserving the governed publishing flow (FR-005).
     */
    public function restoreToursToDiscovery(): void
    {
        $this->forceFill(['is_active' => true])->save();
    }
}
