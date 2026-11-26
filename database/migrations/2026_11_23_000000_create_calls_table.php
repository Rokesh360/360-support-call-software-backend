<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('calls', function (Blueprint $t) {
            $t->id();
            $t->string('call_sid')->nullable()->unique();
            $t->foreignId('agent_id')->nullable()->constrained('users')->nullOnDelete();
            $t->enum('direction', ['outbound', 'inbound'])->default('outbound');
            $t->string('agent_number', 20)->nullable();
            $t->string('customer_number', 20);
            $t->string('customer_name')->nullable();
            $t->string('status')->default('queued'); // queued, ringing, in-progress, completed, busy, no-answer, failed, canceled
            $t->unsignedInteger('duration')->nullable(); // seconds
            $t->string('recording_url')->nullable();
            $t->text('notes')->nullable();
            $t->string('disposition')->nullable(); // resolved, follow-up, escalated
            $t->timestamp('started_at')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->json('raw_payload')->nullable();
            $t->timestamps();
            $t->index(['agent_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calls');
    }
};
