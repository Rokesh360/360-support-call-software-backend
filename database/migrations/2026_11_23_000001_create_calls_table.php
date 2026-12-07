<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calls', function (Blueprint $table) {
            $table->id();

            // who handled it / who it was with (names resolve through these)
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained('contacts')->nullOnDelete();

            // raw numbers exactly as Exotel reports them
            $table->string('from_number', 20)->nullable();
            $table->string('to_number', 20)->nullable();

            // last-10-digit copies, used only for matching and linking
            $table->string('from_normalized', 10)->nullable()->index();
            $table->string('to_normalized', 10)->nullable()->index();

            $table->string('exotel_sid')->nullable()->unique();

            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index(['contact_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calls');
    }
};
