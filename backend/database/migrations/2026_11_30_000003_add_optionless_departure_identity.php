<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        if (! $this->indexIsReady()) {
            DB::statement('CREATE UNIQUE INDEX CONCURRENTLY tour_departures_optionless_start_unique
                ON public.tour_departures (tour_id, starts_at) WHERE tour_option_id IS NULL');
        }

        if (! $this->indexIsReady()) {
            throw new RuntimeException('The optionless departure index was not found after the build.');
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::transaction(function (): void {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement('LOCK TABLE public.tour_departures IN ACCESS EXCLUSIVE MODE');

            $column = DB::selectOne("
                SELECT attnotnull FROM pg_catalog.pg_attribute
                WHERE attrelid = 'public.tour_departures'::regclass
                    AND attname = 'tour_option_id'
                    AND NOT attisdropped
            ");
            if (! ($column->attnotnull ?? false)) {
                throw new RuntimeException('Restore NOT NULL on departure options before removing optionless uniqueness.');
            }

            if ($this->indexIsReady()) {
                DB::statement('DROP INDEX public.tour_departures_optionless_start_unique');
            }
        });
    }

    private function indexIsReady(): bool
    {
        $index = DB::selectOne("
            SELECT coalesce(
                i.indrelid = 'public.tour_departures'::regclass
                AND i.indisunique AND i.indisvalid AND i.indisready AND i.indislive
                AND NOT i.indnullsnotdistinct
                AND i.indnkeyatts = 2 AND i.indnatts = 2
                AND pg_get_indexdef(i.indexrelid, 1, true) = 'tour_id'
                AND pg_get_indexdef(i.indexrelid, 2, true) = 'starts_at'
                AND pg_get_expr(i.indpred, i.indrelid, true) = 'tour_option_id IS NULL',
                false
            ) AS matches_contract
            FROM pg_catalog.pg_class c
            LEFT JOIN pg_catalog.pg_index i ON i.indexrelid = c.oid
            WHERE c.oid = to_regclass('public.tour_departures_optionless_start_unique')
        ");

        if ($index === null) {
            return false;
        }

        if (! $index->matches_contract) {
            throw new RuntimeException('The existing optionless departure index is invalid or does not match the approved identity.');
        }

        return true;
    }
};
