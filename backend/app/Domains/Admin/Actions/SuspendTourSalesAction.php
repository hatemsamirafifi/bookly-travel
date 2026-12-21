<?php

namespace App\Domains\Admin\Actions;

use App\Domains\Admin\Services\GovernanceAuditService;
use App\Domains\Admin\Services\TourPublicationGuardService;
use App\Domains\Search\Services\TourSalesProjectionRecovery;
use App\Models\Tour;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * B5 manual corrective action: suspend new sales for a tour with a mandatory
 * reason. Publication/lifecycle stays independent; existing bookings and
 * pending payment attempts are untouched.
 *
 * Owner-first + tour locking serializes concurrent corrective actions and
 * publication. Authorization is re-resolved freshly against the locked record;
 * repeating the transition is an idempotent no-op with no duplicate audit.
 */
class SuspendTourSalesAction
{
    public function __construct(
        private readonly GovernanceAuditService $audit,
        private readonly TourPublicationGuardService $guard,
        private readonly TourSalesProjectionRecovery $projectionRecovery,
    ) {}

    public function execute(User $actor, Tour $tour, string $reason): Tour
    {
        return DB::transaction(function () use ($actor, $tour, $reason): Tour {
            $locked = $this->guard->lockTourForMutation($tour);
            $authorizedActor = $actor->fresh();

            if ($authorizedActor === null || ! $authorizedActor->can('suspendSales', $locked)) {
                throw new AuthorizationException('You are not authorized to suspend tour sales.');
            }

            $reason = $this->validatedReason($reason);

            if ($locked->isSalesSuspended()) {
                return $locked;
            }

            $before = [
                'sales_suspended' => false,
                'availability_enabled' => $locked->availability_enabled === true,
            ];

            $locked->forceFill([
                'sales_suspended_at' => now(),
                'sales_suspended_by' => (int) $authorizedActor->id,
                'sales_suspension_reason' => $reason,
            ])->saveQuietly();

            $this->audit->log(
                $authorizedActor,
                'tour.sales_suspended',
                $locked,
                $before,
                [
                    'sales_suspended' => true,
                    'availability_enabled' => $locked->availability_enabled === true,
                ],
                ['reason' => $reason],
            );

            $this->projectionRecovery->record($locked);

            return $locked;
        });
    }

    private function validatedReason(string $reason): string
    {
        $reason = Str::trim($reason);

        if ($reason === '' || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages([
                'reason' => ['A suspension reason of 1-500 characters is required.'],
            ]);
        }

        return $reason;
    }
}
