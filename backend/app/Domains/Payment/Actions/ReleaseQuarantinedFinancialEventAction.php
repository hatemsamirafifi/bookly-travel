<?php

namespace App\Domains\Payment\Actions;

use App\Domains\Admin\Services\AdminAuthorizationService;
use App\Domains\Admin\Services\GovernanceAuditService;
use App\Domains\Payment\Models\StripeWebhookEvent;
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Releases a terminally quarantined financial recovery inbox event back into
 * the bounded retry queue under explicit admin authorization and an atomic,
 * immutable governance audit entry.
 */
class ReleaseQuarantinedFinancialEventAction
{
    public function __construct(
        private readonly AdminAuthorizationService $authorization,
        private readonly GovernanceAuditService $audit,
    ) {}

    /**
     * @throws AuthorizationException
     * @throws DomainException
     * @throws InvalidArgumentException
     */
    public function execute(User $actor, int $eventId, string $reason): StripeWebhookEvent
    {
        $liveActor = $actor->fresh();
        if (
            ! $liveActor instanceof User
            || ! $this->authorization->can($liveActor, AdminAuthorizationService::RELEASE_FINANCIAL_RECOVERY_QUARANTINE)
        ) {
            throw new AuthorizationException('You are not authorized to release quarantined financial recovery events.');
        }

        $trimmedReason = trim($reason);
        $length = mb_strlen($trimmedReason);
        if ($length < 10 || $length > 500) {
            throw new InvalidArgumentException('Release reason must be between 10 and 500 characters.');
        }

        return DB::transaction(function () use ($liveActor, $eventId, $trimmedReason): StripeWebhookEvent {
            $event = StripeWebhookEvent::query()
                ->whereKey($eventId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($event->reconciled_at !== null || ! $event->isQuarantined()) {
                throw new DomainException('Only unresolved quarantined financial recovery events can be released.');
            }

            $before = [
                'processing_status' => $event->processing_status,
                'quarantined_at' => $event->quarantined_at?->toIso8601String(),
                'quarantine_reason' => $event->quarantine_reason,
                'quarantine_class' => $event->quarantine_class,
                'unresolved_reason' => $event->unresolved_reason,
                'reconcile_attempts' => $event->reconcile_attempts,
                'quarantine_attempt_floor' => $event->quarantine_attempt_floor,
                'quarantine_release_count' => $event->quarantine_release_count,
            ];

            $releasedAt = now();
            $newReleaseCount = $event->quarantine_release_count + 1;
            $newAttemptFloor = $event->reconcile_attempts;

            $event->forceFill([
                'processing_status' => StripeWebhookEvent::STATUS_UNRESOLVED,
                'quarantined_at' => null,
                'quarantine_reason' => null,
                'quarantine_class' => null,
                'reconcile_due_at' => $releasedAt,
                'lease_token' => null,
                'lease_expires_at' => null,
                'quarantine_released_at' => $releasedAt,
                'quarantine_released_by_user_id' => $liveActor->id,
                'quarantine_release_count' => $newReleaseCount,
                'quarantine_attempt_floor' => $newAttemptFloor,
            ])->save();

            $after = [
                'processing_status' => StripeWebhookEvent::STATUS_UNRESOLVED,
                'quarantined_at' => null,
                'quarantine_reason' => null,
                'quarantine_class' => null,
                'unresolved_reason' => $event->unresolved_reason,
                'reconcile_attempts' => $event->reconcile_attempts,
                'quarantine_attempt_floor' => $newAttemptFloor,
                'quarantine_release_count' => $newReleaseCount,
                'quarantine_released_at' => $releasedAt->toIso8601String(),
                'quarantine_released_by_user_id' => $liveActor->id,
            ];

            $auditLog = $this->audit->log(
                $liveActor,
                'financial_recovery.quarantine_released',
                $event,
                $before,
                $after,
                ['reason' => $trimmedReason],
            );

            if (! $auditLog->exists) {
                throw new RuntimeException('Governance audit entry could not be persisted.');
            }

            return $event->refresh();
        });
    }
}
