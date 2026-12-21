<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * B5 — Supplier Tour Quality & Corrective Actions.
 *
 * Additive tour-level sales suspension state. No backfill and no data updates:
 * existing rows are not suspended. Lifecycle/publication state is untouched;
 * suspension is an independent selling gate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tours', function (Blueprint $table) {
            $table->timestamp('sales_suspended_at')->nullable();
            $table->foreignId('sales_suspended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('sales_suspension_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tours', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sales_suspended_by');
            $table->dropColumn(['sales_suspended_at', 'sales_suspension_reason']);
        });
    }
};
