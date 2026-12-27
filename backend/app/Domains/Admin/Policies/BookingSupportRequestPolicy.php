<?php

namespace App\Domains\Admin\Policies;

use App\Domains\Admin\Services\AdminAuthorizationService;
use App\Domains\Booking\Models\BookingSupportRequest;
use App\Models\User;

/**
 * Per-action gate for booking support case handling (Spec 013, B6).
 *
 * Only an active admin holding `handle_booking_support_requests` may view,
 * assign, reassign or resolve cases. `create`, `update` and `delete` are
 * never granted through this policy — cases are written by the authorized
 * supplier surface and resolved cases cannot be reopened.
 */
class BookingSupportRequestPolicy
{
    public function __construct(private readonly AdminAuthorizationService $authz) {}

    public function isEligibleHandler(?User $user): bool
    {
        $fresh = $user?->fresh();

        return $fresh instanceof User
            && $fresh->role === 'admin'
            && ($fresh->status ?? 'active') === 'active'
            && $this->authz->can($fresh, AdminAuthorizationService::HANDLE_BOOKING_SUPPORT_REQUESTS);
    }

    public function viewAny(User $user): bool
    {
        return $this->isEligibleHandler($user);
    }

    public function view(User $user, BookingSupportRequest $supportRequest): bool
    {
        return $this->isEligibleHandler($user);
    }

    public function assign(User $user, BookingSupportRequest $supportRequest): bool
    {
        return $supportRequest->status === BookingSupportRequest::STATUS_OPEN && $this->isEligibleHandler($user);
    }

    public function reassign(User $user, BookingSupportRequest $supportRequest): bool
    {
        return $supportRequest->status === BookingSupportRequest::STATUS_OPEN && $this->isEligibleHandler($user);
    }

    public function resolve(User $user, BookingSupportRequest $supportRequest): bool
    {
        return $supportRequest->status === BookingSupportRequest::STATUS_OPEN && $this->isEligibleHandler($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, BookingSupportRequest $supportRequest): bool
    {
        return false;
    }

    public function delete(User $user, BookingSupportRequest $supportRequest): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
