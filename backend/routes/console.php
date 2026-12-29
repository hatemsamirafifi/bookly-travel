<?php

use App\Domains\Booking\Jobs\AnonymizeExpiredBookingData;
use App\Domains\Booking\Jobs\CompleteBookingJob;
use App\Domains\Booking\Services\BookingNotificationIntents;
use App\Domains\Partner\Jobs\MaintainDepartureHorizonJob;
use App\Domains\Partner\Services\TourDepartureService;
use App\Domains\Payment\Actions\ProcessRefundAction;
use App\Domains\Payment\Actions\ReconcileStripeFinancialEvents;
use App\Domains\Payment\Jobs\ExpirePendingBookingsJob;
use App\Domains\Payment\Services\SettlementStatementService;
use App\Domains\Search\Services\TourSalesProjectionRecovery;
use App\Jobs\AnonymizeStaleGuestIdentities;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Run before other events probe Redis-backed mutexes, which can abort the tick.
Schedule::call(fn () => app(TourSalesProjectionRecovery::class)->recoverPending())
    ->everyMinute()->name('recover-tour-sales-projections');

// FR-029: anonymize personal identifiers on bookings 90+ days past tour date
Schedule::job(new AnonymizeExpiredBookingData)
    ->dailyAt('02:00')
    ->name('anonymize-expired-booking-data')
    ->withoutOverlapping();

Schedule::job(new ExpirePendingBookingsJob)
    ->everyFiveMinutes()
    ->name('expire-pending-bookings')
    ->withoutOverlapping(10);

if (config('services.payment.financial_recovery_scheduler_enabled', true)) {
    Schedule::call(fn () => app(ReconcileStripeFinancialEvents::class)->recoverPending())
        ->everyMinute()->name('reconcile-stripe-financial-events')->withoutOverlapping(10);

    Schedule::call(fn () => app(ProcessRefundAction::class)->recoverPending())
        ->everyMinute()->name('reconcile-provider-refunds')->withoutOverlapping(10);
} else {
    Event::listen(CommandStarting::class, static function (CommandStarting $event): void {
        if (in_array($event->command, ['schedule:work', 'schedule:list'], true)) {
            Log::notice('Scheduled financial recovery disabled', [
                'setting' => 'FINANCIAL_RECOVERY_SCHEDULER_ENABLED',
            ]);
        }
    });
}

Schedule::call(fn () => app(BookingNotificationIntents::class)->recoverPending())
    ->everyMinute()->name('recover-booking-notifications')->withoutOverlapping(10);

Schedule::call(fn () => app(TourDepartureService::class)->finalizeWithdrawals())
    ->everyFiveMinutes()
    ->name('finalize-departure-withdrawals')
    ->withoutOverlapping(10);

Schedule::job(new CompleteBookingJob)
    ->hourly()
    ->name('complete-bookings')
    ->withoutOverlapping();

// Anonymize stale guest identities with last booking > 24 months and no future bookings
Schedule::job(new AnonymizeStaleGuestIdentities)
    ->dailyAt('03:00')
    ->name('anonymize-stale-guest-identities')
    ->withoutOverlapping();

Schedule::command('partner-invitations:expire')
    ->daily()
    ->name('expire-partner-invitations')
    ->withoutOverlapping();

// T-G02: publish due scheduled CMS content (static pages + blog posts)
Schedule::command('cms:publish-scheduled')
    ->everyMinute()
    ->name('publish-scheduled-cms-content')
    ->withoutOverlapping();

// EGM-005 D3: roll bounded 180-day explicit departures forward for published tours
Schedule::job(new MaintainDepartureHorizonJob)
    ->dailyAt('01:30')
    ->name('maintain-departure-horizon')
    ->withoutOverlapping();

// Spec 028 F4 (OC-F-04): monthly non-fiscal statement drafts (UTC day 1) and
// auto-issuance with hold on open critical discrepancy (UTC day 5).
Schedule::call(fn () => app(SettlementStatementService::class)->generateMonthlyDraftsForPreviousMonth())
    ->monthlyOn(1, '02:00')
    ->timezone('UTC')
    ->name('generate-monthly-settlement-drafts')
    ->withoutOverlapping();

Schedule::call(fn () => app(SettlementStatementService::class)->autoIssuePendingDraftsForPreviousMonth())
    ->monthlyOn(5, '02:00')
    ->timezone('UTC')
    ->name('auto-issue-monthly-settlement-statements')
    ->withoutOverlapping();
