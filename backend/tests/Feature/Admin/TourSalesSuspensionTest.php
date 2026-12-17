<?php

use App\Domains\Admin\Actions\ReinstateTourSalesAction;
use App\Domains\Admin\Actions\SuspendTourSalesAction;
use App\Domains\Admin\Models\GovernanceAuditLog;
use App\Models\Tour;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->tour = makeSearchableTour();
    $this->tour->forceFill(['availability_enabled' => true])->save();
    $this->admin = User::factory()->admin()->create();
    $this->admin->adminPermission()->create(['flags' => ['manage_tours' => true]]);
    $this->suspend = app(SuspendTourSalesAction::class);
    $this->reinstate = app(ReinstateTourSalesAction::class);
});

it('enforces live manage_tours permission and requires both reasons', function (): void {
    $restricted = User::factory()->admin()->create();
    expect(fn () => $this->suspend->execute($restricted, $this->tour, 'Corrective action'))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $this->suspend->execute($this->admin, $this->tour, '  '))
        ->toThrow(ValidationException::class);

    $this->suspend->execute($this->admin, $this->tour, 'Corrective action');
    expect(fn () => $this->reinstate->execute($this->admin, $this->tour, '  '))
        ->toThrow(ValidationException::class);

    $this->admin->adminPermission()->update(['flags' => json_encode(['manage_tours' => false])]);
    expect(fn () => $this->reinstate->execute($this->admin, $this->tour, 'Confirmed correction'))
        ->toThrow(AuthorizationException::class)
        ->and($this->tour->fresh()->isSalesSuspended())->toBeTrue();
});

it('audits each state change once and preserves editorial and normal availability state', function (): void {
    $this->suspend->execute($this->admin, $this->tour, 'Oversight required');
    $this->suspend->execute($this->admin, $this->tour, 'Duplicate request');
    expect($this->tour->fresh()->status)->toBe('published')
        ->and(Tour::bookable()->whereKey($this->tour->id)->exists())->toBeFalse()
        ->and($this->tour->fresh()->availability_enabled)->toBeTrue();

    $this->tour->fresh()->forceFill(['availability_enabled' => false])->save();
    $this->reinstate->execute($this->admin, $this->tour, 'Correction confirmed');
    $this->reinstate->execute($this->admin, $this->tour, 'Duplicate request');
    expect($this->tour->fresh()->isSalesSuspended())->toBeFalse()
        ->and($this->tour->fresh()->acceptsNewBookings())->toBeFalse()
        ->and($this->tour->fresh()->status)->toBe('published');

    $events = GovernanceAuditLog::where('target_type', $this->tour->getMorphClass())
        ->where('target_id', $this->tour->id)->where('actor_id', $this->admin->id)
        ->orderBy('id')->get();
    expect($events->pluck('action')->all())->toBe(['tour.sales_suspended', 'tour.sales_reinstated'])
        ->and($events->pluck('metadata.reason')->all())->toBe(['Oversight required', 'Correction confirmed'])
        ->and($events->pluck('before_state.sales_suspended')->all())->toBe([false, true])
        ->and($events->pluck('after_state.sales_suspended')->all())->toBe([true, false])
        ->and($events->first()->created_at)->not->toBeNull();
});
