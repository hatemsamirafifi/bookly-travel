<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Private Marketplace Phase A — A3 slice (a): additive availability-switch
 * schema (design §4.1; additive order §11.2-a). Approved for controlled local
 * delivery after the independent A0 review of 2026-11-30.
 *
 * `tours.availability_enabled` is one nullable `boolean` with no database
 * default. No backfill and no data updates are performed: existing and newly
 * created unmapped rows keep NULL until the future, owner-approved Phase A3
 * write path/mapping (U7) interprets NULL as non-sellable (disabled). No
 * index is created (single-row read under the Tour lock) and no
 * capacity-dependent schema is introduced.
 *
 * This slice flips no live or local booking write, configures no historical
 * enablement mapping, alters no departure capacity/options, and exposes no
 * public field. Confirmed booking and eligibility behavior stays in operation
 * unchanged; the verified `tour_departures` constraint set (including the
 * named `tour_departures_capacity_check`) is untouched here, and applied
 * historical migrations in this file tree are never modified.
 *
 * down() removes only this still-unused additive column and refuses to run
 * while any row stores an availability value: newly written availability
 * state is never silently discarded (rollback tolerates the additive column
 * per §11.5; destructive follow-ups need separate owner approval). The check
 * and drop run inside one DB transaction; on pgsql an ACCESS EXCLUSIVE lock
 * on tours is taken first so a concurrent writer cannot store a value
 * between the existence check and the drop.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tours', function (Blueprint $table) {
            $table->boolean('availability_enabled')->nullable();
        });
    }

    public function down(): void
    {
        // The existence check, the stored-value guard and the drop all run in
        // one transaction. On pgsql, ACCESS EXCLUSIVE on tours serializes the
        // checks against concurrent writers; other drivers keep the identical
        // transactional check/drop sequence with no engine-specific statement.
        DB::transaction(function (): void {
            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::statement('LOCK TABLE tours IN ACCESS EXCLUSIVE MODE');
            }

            // Rehearsal idempotence (§11.3): nothing to remove when the column
            // is already absent (rolled back or never applied).
            if (! Schema::hasColumn('tours', 'availability_enabled')) {
                return;
            }

            // Guard any stored value — true AND false both count: newly
            // written availability state is never silently discarded.
            if (DB::table('tours')->whereNotNull('availability_enabled')->exists()) {
                throw new RuntimeException(
                    'Refusing to drop tours.availability_enabled: rows store an availability value (true or false). '
                    . 'Rollback may remove only the still-unused additive column; discarding written availability state requires separate owner approval.'
                );
            }

            Schema::table('tours', function (Blueprint $table) {
                // Drop only the still-unused additive column.
                $table->dropColumn('availability_enabled');
            });
        });
    }
};
