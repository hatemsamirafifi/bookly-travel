<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class PrivateBookingBrowserTravelerSeeder extends Seeder
{
    public function run(): void
    {
        $database = DB::connection()->getDatabaseName();
        if (! app()->environment('testing')
            || ! config('app.allow_admin_e2e_fixtures')
            || preg_match('/(?:^|[-_])(?:test|testing)(?:[-_]|$)|^:memory:$/i', $database) !== 1) {
            throw new RuntimeException('Private booking browser fixtures require an opted-in disposable test database.');
        }

        $password = Hash::make('Password123!');
        foreach (['departures', 'tiered-pricing', 'checkout', 'session-recovery'] as $scenario) {
            foreach (['desktop', 'mobile'] as $device) {
                User::query()->updateOrCreate(
                    ['email' => "e2e-{$scenario}-{$device}@bookly.test"],
                    [
                        'name' => "Private Booking Browser {$scenario} {$device}",
                        'password' => $password,
                        'role' => 'traveler',
                        'status' => 'active',
                        'email_verified_at' => now(),
                    ],
                );
            }
        }
    }
}
