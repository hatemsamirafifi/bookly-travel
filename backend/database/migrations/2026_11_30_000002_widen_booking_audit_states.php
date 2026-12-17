<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            // Match bookings.status so cancellation_requested can be audited.
            DB::statement('ALTER TABLE booking_audit_logs
                ALTER COLUMN before_state TYPE varchar(32),
                ALTER COLUMN after_state TYPE varchar(32)');
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::transaction(function (): void {
            DB::statement('LOCK TABLE booking_audit_logs IN ACCESS EXCLUSIVE MODE');

            $hasLongStates = DB::table('booking_audit_logs')
                ->whereRaw('char_length(before_state) > 20 OR char_length(after_state) > 20')
                ->exists();

            if ($hasLongStates) {
                throw new RuntimeException('Cannot narrow booking audit columns while longer lifecycle states are recorded.');
            }

            DB::statement('ALTER TABLE booking_audit_logs
                ALTER COLUMN before_state TYPE varchar(20),
                ALTER COLUMN after_state TYPE varchar(20)');
        });
    }
};
