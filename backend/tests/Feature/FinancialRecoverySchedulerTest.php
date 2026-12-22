<?php

use Illuminate\Console\Scheduling\Schedule as ConsoleSchedule;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Schedule;

it('scopes the financial recovery flag to its two scheduled callbacks', function (?string $value, bool $enabled): void {
    $variable = 'FINANCIAL_RECOVERY_SCHEDULER_ENABLED';
    $env = Env::getRepository();
    $original = $env->get($variable);

    try {
        if ($value === null) {
            $env->clear($variable);
        } else {
            $env->set($variable, $value);
        }

        $services = require config_path('services.php');
    } finally {
        if ($original === null) {
            $env->clear($variable);
        } else {
            $env->set($variable, $original);
        }
    }

    $flag = $services['payment']['financial_recovery_scheduler_enabled'];
    expect($flag)->toBe($enabled);
    config(['services.payment.financial_recovery_scheduler_enabled' => $flag]);

    $schedule = new ConsoleSchedule;
    Schedule::swap($schedule);
    require base_path('routes/console.php');

    $events = collect($schedule->events())->keyBy(fn ($event) => $event->description);

    foreach (['reconcile-stripe-financial-events', 'reconcile-provider-refunds'] as $name) {
        expect($events->has($name))->toBe($enabled);
        if ($enabled) {
            expect($events[$name]->expression)->toBe('* * * * *')
                ->and($events[$name]->withoutOverlapping)->toBeTrue()
                ->and($events[$name]->expiresAt)->toBe(10);
        }
    }

    expect($events->has('expire-pending-bookings'))->toBeTrue()
        ->and($events->has('complete-bookings'))->toBeTrue()
        ->and($events->has('recover-tour-sales-projections'))->toBeTrue()
        ->and($events->has('recover-booking-notifications'))->toBeTrue();
})->with([
    'enabled' => ['true', true],
    'disabled' => ['false', false],
    'unset' => [null, true],
]);
