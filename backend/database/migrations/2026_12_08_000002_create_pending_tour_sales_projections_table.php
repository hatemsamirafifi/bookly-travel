<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pending_tour_sales_projections', function (Blueprint $table): void {
            $table->foreignId('tour_id')->primary()->constrained()->cascadeOnDelete();
            $table->uuid('revision');
            $table->string('slug');
            $table->unsignedBigInteger('content_version');
            $table->timestampTz('retry_at');
            $table->index(['retry_at', 'tour_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pending_tour_sales_projections');
    }
};
