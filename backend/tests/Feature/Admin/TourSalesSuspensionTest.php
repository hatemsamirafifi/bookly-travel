<?php

use App\Domains\Admin\Actions\ReinstateTourSalesAction;
use App\Domains\Admin\Actions\SuspendTourSalesAction;
use App\Domains\Admin\Models\GovernanceAuditLog;
use App\Domains\Search\Jobs\ReconcileTourSalesProjection;
use App\Domains\Search\Services\TourPublicCacheService;
use App\Domains\Search\Services\TourSalesProjectionRecovery;
use App\Models\Tour;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->tour = makeSearchableTour();
    $this->tour->forceFill(['availability_enabled' => true])->save();
    $this->admin = User::factory()->admin()->create();
    $this->admin->adminPermission()->create(['flags' => ['manage_tours' => true]]);
    $this->suspend = app(SuspendTourSalesAction::class);
    $this->reinstate = app(ReinstateTourSalesAction::class);
});

it('enforces live manage_tours permission and requires both reasons', function (string $blankReason): void {
    $restricted = User::factory()->admin()->create();
    expect(fn () => $this->suspend->execute($restricted, $this->tour, 'Corrective action'))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $this->suspend->execute($this->admin, $this->tour, $blankReason))
        ->toThrow(ValidationException::class);

    $this->suspend->execute($this->admin, $this->tour, 'Corrective action');
    expect(fn () => $this->reinstate->execute($this->admin, $this->tour, $blankReason))
        ->toThrow(ValidationException::class);

    $this->admin->adminPermission()->update(['flags' => json_encode(['manage_tours' => false])]);
    expect(fn () => $this->reinstate->execute($this->admin, $this->tour, 'Confirmed correction'))
        ->toThrow(AuthorizationException::class)
        ->and($this->tour->fresh()->isSalesSuspended())->toBeTrue();
})->with(['ASCII spaces' => '  ', 'Unicode spaces' => "\u{00A0}\u{2003}"]);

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

it('returns a committed sales suspension when catalog cache invalidation fails', function (): void {
    Queue::fake();
    Cache::partialMock()->shouldReceive('put')
        ->with(
            TourPublicCacheService::CATALOG_GENERATION_KEY,
            Mockery::type('string'),
            TourPublicCacheService::CATALOG_GENERATION_TTL,
        )
        ->andThrow(new RedisException('Synthetic connection refused'));

    $suspended = $this->suspend->execute($this->admin, $this->tour, 'Review the operating schedule');

    expect($suspended->fresh()->acceptsNewBookings())->toBeFalse();
    expect(GovernanceAuditLog::where('target_id', $suspended->id)->where('action', 'tour.sales_suspended')->count())->toBe(1);
    expect(DB::table('pending_tour_sales_projections')->where('tour_id', $suspended->id)->exists())->toBeTrue();
    Queue::assertPushed(ReconcileTourSalesProjection::class);
});

it('rolls back the suspension and pending projection together', function (): void {
    Queue::fake();

    expect(fn () => DB::transaction(function (): never {
        $this->suspend->execute($this->admin, $this->tour, 'Rolled back sales change');
        throw new RuntimeException('Abort the transaction');
    }))->toThrow(RuntimeException::class, 'Abort the transaction');

    expect($this->tour->fresh()->isSalesSuspended())->toBeFalse()
        ->and(DB::table('pending_tour_sales_projections')->where('tour_id', $this->tour->id)->exists())->toBeFalse()
        ->and(GovernanceAuditLog::where('target_id', $this->tour->id)->where('action', 'tour.sales_suspended')->exists())->toBeFalse();
    Queue::assertNotPushed(ReconcileTourSalesProjection::class);
});

it('keeps a newer pending revision when processing a stale job', function (): void {
    Queue::fake();
    $markers = DB::table('pending_tour_sales_projections')->where('tour_id', $this->tour->id);
    $this->suspend->execute($this->admin, $this->tour, 'Inspect the schedule');
    $first = (string) $markers->value('revision');
    $this->reinstate->execute($this->admin, $this->tour, 'Schedule confirmed');
    $second = (string) $markers->value('revision');

    $recovery = app(TourSalesProjectionRecovery::class);
    (new ReconcileTourSalesProjection($this->tour->id, $first))->handle($recovery);
    expect($second)->not->toBe($first)
        ->and($markers->value('revision'))->toBe($second);

    (new ReconcileTourSalesProjection($this->tour->id, $second))->handle($recovery);
    expect($markers->exists())->toBeFalse()
        ->and($this->tour->fresh()->isSalesSuspended())->toBeFalse();
});
