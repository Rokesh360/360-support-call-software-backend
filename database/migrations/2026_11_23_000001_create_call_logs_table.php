
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('call_logs', function (Blueprint $table) {
            $table->id();

            // Parent relationship
            $table->foreignId('call_id')
                ->constrained('calls')
                ->cascadeOnDelete();

            // Exotel information
            $table->string('call_sid')->nullable()->index();

            // Event history
            $table->string('event_type');
            $table->string('old_status')->nullable();
            $table->string('new_status')->nullable();
            $table->text('description')->nullable();
            $table->string('source')->default('system');
            $table->json('payload')->nullable();

            // Call information
            $table->enum('direction', ['outbound', 'inbound'])
                ->nullable();

            $table->string('status')->nullable();

            $table->unsignedInteger('duration')->nullable();

            $table->unsignedInteger('conversation_duration')->nullable();

            $table->string('disconnected_by')->nullable();

            $table->string('recording_url')->nullable();

            // Employee disposition
            $table->string('disposition')->nullable();

            $table->string('disposition_reason')->nullable();

            $table->timestamp('disposition_at')->nullable();

            // Call timing
            $table->timestamp('started_at')->nullable();

            $table->timestamp('ended_at')->nullable();

            $table->timestamps();

            $table->index(['call_id', 'created_at']);
            $table->index(['call_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('call_logs');
    }
};
