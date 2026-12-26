<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Monitoring's own monitoring (P56): who looks at the installation from outside, and how each scheduled command is doing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outside_watchers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 40)->unique();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });

        Schema::create('scheduled_runs', function (Blueprint $table) {
            $table->id();
            $table->string('command', 191)->unique();
            // Since when it should be running: when it was first seen, or when the scheduler came back after a break.
            $table->timestamp('expected_from')->useCurrent();
            $table->timestamp('ended_well_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->string('problem')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_runs');
        Schema::dropIfExists('outside_watchers');
    }
};
