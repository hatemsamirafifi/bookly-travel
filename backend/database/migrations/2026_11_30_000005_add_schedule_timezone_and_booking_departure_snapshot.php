<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('availability_rules', function (Blueprint $table): void {
            $table->string('timezone', 64)->nullable();
            $table->unsignedSmallInteger('calendar_days')->nullable();
            $table->timestampTz('retired_at')->nullable();
        });
        Schema::table('tour_departures', function (Blueprint $table): void {
            $table->unsignedSmallInteger('calendar_days')->nullable();
            $table->boolean('authored_manually')->nullable();
        });
        Schema::table('bookings', function (Blueprint $table): void {
            $table->jsonb('departure_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::statement('LOCK TABLE tour_departures, availability_rules, bookings IN ACCESS EXCLUSIVE MODE');
            }

            if (DB::table('availability_rules')->whereNotNull('timezone')->orWhereNotNull('calendar_days')->orWhereNotNull('retired_at')->exists()
                || DB::table('tour_departures')->whereNotNull('calendar_days')->orWhereNotNull('authored_manually')->exists()
                || DB::table('bookings')->whereNotNull('departure_snapshot')->exists()) {
                throw new RuntimeException('Cannot drop authored schedule timezones or purchased departure snapshots.');
            }

            Schema::table('bookings', fn (Blueprint $table) => $table->dropColumn('departure_snapshot'));
            Schema::table('availability_rules', fn (Blueprint $table) => $table->dropColumn(['timezone', 'calendar_days', 'retired_at']));
            Schema::table('tour_departures', fn (Blueprint $table) => $table->dropColumn(['calendar_days', 'authored_manually']));
        });
    }
};
