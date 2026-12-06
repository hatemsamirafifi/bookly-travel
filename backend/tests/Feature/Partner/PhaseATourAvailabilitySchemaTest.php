<?php

use App\Models\Category;
use App\Models\Tour;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Phase A3 (a) — schema rehearsal for `tours.availability_enabled` (design
 * §4.1): column metadata (nullable boolean, no default), unmapped-NULL
 * semantics with no model exposure beyond a manual set, and an isolated,
 * transactional rehearsal of the migration's up/down guard (refuses any
 * stored value, drops only the unused column, preserves preexisting rows).
 */

uses(RefreshDatabase::class);

if (! function_exists('phaseAFixturedTour')) {
    /**
     * Single minimal fixture: a partner-owned synthetic Tour built with the
     * required PartnerBookingsTest columns. No booking/option records are
     * created; availability stays unset, leaving the row in the unmapped
     * NULL state.
     */
    function phaseAFixturedTour(): Tour
    {
        $partner = makePartner();
        $category = Category::firstOrCreate(['slug' => 'wine-food'], ['name' => 'Wine & Food']);

        return Tour::create([
            'partner_id' => $partner->id,
            'category_id' => $category->id,
            'slug' => 'phase-a-availability-' . uniqid(),
            'location' => 'Florence, Italy',
            'duration_minutes' => 300,
            'duration_label' => '5 hours',
            'group_size_min' => 1,
            'group_size_max' => 10,
            'price_amount' => 8900,
            'status' => 'published',
            'cover_image_url' => 'https://cdn.bookly.com/tours/42/cover.jpg',
        ]);
    }
}

it('stores availability_enabled as a nullable boolean with no default', function () {
    // PostgreSQL-specific DDL metadata; other drivers stay on portable checks
    // (PostgreSQL SQL is never run against SQLite).
    if (DB::connection()->getDriverName() === 'pgsql') {
        $column = DB::selectOne(
            'SELECT data_type, is_nullable, column_default '
            . 'FROM information_schema.columns '
            . "WHERE table_name = 'tours' AND column_name = 'availability_enabled'"
        );

        expect($column->data_type)->toBe('boolean');
        expect($column->is_nullable)->toBe('YES');
        expect($column->column_default)->toBeNull();
    } else {
        expect(Schema::hasColumn('tours', 'availability_enabled'))->toBeTrue();
    }
});

it('keeps unmapped rows NULL, ignores mass assignment and persists only a manual set', function () {
    $tour = phaseAFixturedTour();

    $row = DB::table('tours')->where('id', $tour->id)->first();
    expect($row->availability_enabled)->toBeNull();
    expect($row->status)->toBe('published');
    expect($row->price_amount)->toBe(8900);

    // Not mass assignable and not publicly exposed: create() must discard the
    // value, leaving the attempted row unmapped/NULL as well.
    $attempted = Tour::create(array_merge($tour->only([
        'partner_id', 'category_id', 'location', 'duration_minutes', 'duration_label',
        'group_size_min', 'group_size_max', 'price_amount', 'status', 'cover_image_url',
    ]), [
        'slug' => 'phase-a-mass-assign-' . uniqid(),
        'availability_enabled' => true,
    ]));

    expect($attempted->getFillable())->not->toContain('availability_enabled');
    expect($attempted->getAppends())->not->toContain('availability_enabled');
    expect(DB::table('tours')->where('id', $attempted->id)->value('availability_enabled'))->toBeNull();

    // The one sanctioned write is an explicit manual set; a persisted false
    // must survive too (it must never read back as NULL).
    $attempted->availability_enabled = false;
    $attempted->save();

    $stored = DB::table('tours')->where('id', $attempted->id)->value('availability_enabled');
    expect($stored)->not->toBeNull();
    expect((bool) $stored)->toBeFalse();
});

it('rehearses down/up: refuses stored false or true, drops only the NULL column and preserves rows', function () {
    $tour = phaseAFixturedTour();
    $migration = include base_path('database/migrations/2026_11_30_000001_add_availability_enabled_to_tours_table.php');

    // Isolated from the other tests by a nested transaction (a savepoint on
    // pgsql and SQLite on top of RefreshDatabase's outer transaction, which
    // also restores the applied migration state on any failure path).
    DB::transaction(function () use ($migration, $tour): void {
        // Refusal 1 — a stored false must block down().
        $tour->availability_enabled = false;
        $tour->save();

        try {
            $migration->down();
            $this->fail('down() must refuse to drop while a false availability value is stored.');
        } catch (RuntimeException $exception) {
            expect($exception->getMessage())->toContain('Refusing to drop tours.availability_enabled');
        }

        expect(Schema::hasColumn('tours', 'availability_enabled'))->toBeTrue();

        // Refusal 2 — a stored true must block down() likewise.
        $tour->availability_enabled = true;
        $tour->save();

        try {
            $migration->down();
            $this->fail('down() must refuse to drop while a true availability value is stored.');
        } catch (RuntimeException $exception) {
            expect($exception->getMessage())->toContain('Refusing to drop tours.availability_enabled');
        }

        expect(Schema::hasColumn('tours', 'availability_enabled'))->toBeTrue();

        // Explicit test-sanctioned reset of the fixture row to the unmapped
        // NULL state (no ownership write path exists yet); down() then removes
        // only the additive column.
        DB::table('tours')->where('id', $tour->id)->update(['availability_enabled' => null]);

        $migration->down();

        expect(Schema::hasColumn('tours', 'availability_enabled'))->toBeFalse();

        // The preexisting synthetic row survives with its values untouched.
        $row = DB::table('tours')->where('id', $tour->id)->first();
        expect($row->slug)->toBe($tour->slug);
        expect($row->status)->toBe('published');
        expect($row->price_amount)->toBe(8900);

        // A second up() re-adds the column; the row keeps its values and
        // returns to the unmapped NULL state (no backfill on re-apply).
        $migration->up();

        expect(Schema::hasColumn('tours', 'availability_enabled'))->toBeTrue();

        $row = DB::table('tours')->where('id', $tour->id)->first();
        expect($row->status)->toBe('published');
        expect($row->price_amount)->toBe(8900);
        expect($row->availability_enabled)->toBeNull();
    });

    // Back outside the savepoint the applied state is self-restored: column
    // present, synthetic row untouched and unmapped.
    expect(Schema::hasColumn('tours', 'availability_enabled'))->toBeTrue();
    expect(DB::table('tours')->where('id', $tour->id)->value('availability_enabled'))->toBeNull();
});
