<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_conversations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('booking_id')->unique()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('traveler_user_id');
            $table->unsignedBigInteger('supplier_user_id');
            $table->unsignedBigInteger('traveler_read_id')->default(0);
            $table->unsignedBigInteger('supplier_read_id')->default(0);
            $table->unsignedBigInteger('last_message_id')->nullable();
            $table->timestampTz('last_message_at')->nullable();
            $table->timestampsTz();
            $table->index(['traveler_user_id', 'last_message_id'], 'booking_conversations_traveler_activity');
            $table->index(['supplier_user_id', 'last_message_id'], 'booking_conversations_supplier_activity');
        });

        Schema::create('booking_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('booking_conversation_id')->constrained()->restrictOnDelete();
            $table->string('sender_type', 16);
            $table->unsignedBigInteger('sender_user_id');
            $table->uuid('client_request_id');
            $table->text('body');
            $table->timestampTz('created_at');
            $table->unique(['booking_conversation_id', 'sender_type', 'client_request_id'], 'booking_messages_request_identity');
            $table->index(['booking_conversation_id', 'id'], 'booking_messages_history');
            $table->index(['booking_conversation_id', 'sender_type', 'id'], 'booking_messages_unread');
        });

        Schema::create('booking_message_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('message_id')->constrained('booking_messages')->restrictOnDelete();
            $table->string('reporter_type', 16);
            $table->unsignedBigInteger('reporter_user_id');
            $table->string('reason', 16);
            $table->string('status', 16)->default('open');
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestampTz('reviewed_at')->nullable();
            $table->string('resolution', 48)->nullable();
            $table->timestampsTz();
            $table->unique(['message_id', 'reporter_type']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::statement('LOCK TABLE booking_conversations, booking_messages, booking_message_reports IN ACCESS EXCLUSIVE MODE');
        }

        if (DB::table('booking_conversations')->exists()) {
            throw new RuntimeException('Retain private booking conversation and report evidence on rollback.');
        }

        Schema::drop('booking_message_reports');
        Schema::drop('booking_messages');
        Schema::drop('booking_conversations');
    }
};
