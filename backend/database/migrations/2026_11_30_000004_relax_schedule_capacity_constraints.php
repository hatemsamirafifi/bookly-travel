<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::transaction(function (): void {
            $this->lockScheduleTables();
            $identity = DB::selectOne("
                SELECT indisvalid AND indisready AND indisunique AND indislive AND NOT indnullsnotdistinct
                    AND indrelid = 'public.tour_departures'::regclass
                    AND indnkeyatts = 2 AND indnatts = 2
                    AND pg_get_indexdef(indexrelid, 1, true) = 'tour_id'
                    AND pg_get_indexdef(indexrelid, 2, true) = 'starts_at'
                    AND pg_get_expr(indpred, indrelid, true) = 'tour_option_id IS NULL' AS ready
                FROM pg_catalog.pg_index
                WHERE indexrelid = to_regclass('public.tour_departures_optionless_start_unique')
            ");
            if (! ($identity->ready ?? false)) {
                throw new RuntimeException('The optionless departure index must be ready before schedule constraints are relaxed.');
            }
            if ($this->isRelaxed()) {
                return;
            }

            DB::statement('ALTER TABLE public.tour_departures
                DROP CONSTRAINT tour_departures_capacity_check,
                ALTER COLUMN capacity DROP NOT NULL,
                ALTER COLUMN tour_option_id DROP NOT NULL');
            DB::statement('ALTER TABLE public.availability_rules ALTER COLUMN capacity DROP NOT NULL');
        });
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::transaction(function (): void {
            $this->lockScheduleTables();
            if (! $this->isRelaxed()) {
                return;
            }

            $hasUnrepresentableDepartures = DB::table('public.tour_departures')
                ->whereNull('tour_option_id')
                ->orWhereNull('capacity')
                ->orWhere('capacity', '<', 1)
                ->exists();
            if ($hasUnrepresentableDepartures || DB::table('public.availability_rules')->whereNull('capacity')->exists()) {
                throw new RuntimeException('Cannot restore legacy schedule constraints while capacity-free or optionless rows exist.');
            }

            DB::statement('ALTER TABLE public.tour_departures
                ADD CONSTRAINT tour_departures_capacity_check CHECK (capacity >= 1),
                ALTER COLUMN capacity SET NOT NULL,
                ALTER COLUMN tour_option_id SET NOT NULL');
            DB::statement('ALTER TABLE public.availability_rules ALTER COLUMN capacity SET NOT NULL');
        });
    }

    private function lockScheduleTables(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        DB::statement('LOCK TABLE public.tour_departures, public.availability_rules IN ACCESS EXCLUSIVE MODE');
    }

    private function isRelaxed(): bool
    {
        $schema = DB::selectOne("
            SELECT count(*) FILTER (WHERE attnotnull) AS required_columns,
                count(*) FILTER (WHERE atthasdef) AS column_defaults,
                (
                    SELECT pg_get_constraintdef(oid, true)
                    FROM pg_catalog.pg_constraint
                    WHERE conrelid = 'public.tour_departures'::regclass
                        AND conname = 'tour_departures_capacity_check'
                ) AS capacity_check
            FROM pg_catalog.pg_attribute
            WHERE (attrelid = 'public.tour_departures'::regclass AND attname IN ('tour_option_id', 'capacity')
                OR attrelid = 'public.availability_rules'::regclass AND attname = 'capacity')
                AND NOT attisdropped
            HAVING count(*) = 3
        ");

        if ($schema === null || (int) $schema->column_defaults !== 0) {
            throw new RuntimeException('Unexpected schedule column defaults or missing columns. Run the U7 catalog preflight.');
        }

        if ((int) $schema->required_columns === 0 && $schema->capacity_check === null) {
            return true;
        }

        if ((int) $schema->required_columns === 3 && $schema->capacity_check === 'CHECK (capacity >= 1)') {
            return false;
        }

        throw new RuntimeException('Unexpected schedule constraints. Run the U7 catalog preflight before retrying.');
    }
};
