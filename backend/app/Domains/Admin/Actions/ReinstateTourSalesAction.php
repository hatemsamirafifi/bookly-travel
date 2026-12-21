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
 * B5 manual corrective action: clear a tour's sales suspension with a mandatory
 * reason and governance audit.
 *
 * Reinstatement only clears the B5 sales gate. Publication, owner approval,
 * pricing, availability enablement and booking cutoff checks continue to gate
 * booking through the normal paths; this action never re-enables availability
 * or changes lifecycle state.
 */
class ReinstateTourSalesAction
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

            if ($authorizedActor === null || ! $authorizedActor->can('reinstateSales', $locked)) {
                throw new AuthorizationException('You are not authorized to reinstate tour sales.');
            }

            $reason = $this->validatedReason($reason);

            if (! $locked->isSalesSuspended()) {
                return $locked;
            }

            $before = [
                'sales_suspended' => true,
                'availability_enabled' => $locked->availability_enabled === true,
            ];

            $locked->forceFill([
                'sales_suspended_at' => null,
                'sales_suspended_by' => null,
                'sales_suspension_reason' => null,
            ])->saveQuietly();

            $this->audit->log(
                $authorizedActor,
                'tour.sales_reinstated',
                $locked,
                $before,
                [
                    'sales_suspended' => false,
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
                'reason' => ['A reinstatement reason of 1-500 characters is required.'],
            ]);
        }

        return $reason;
    }
}
