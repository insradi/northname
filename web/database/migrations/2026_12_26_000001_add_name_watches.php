<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * P65: names somebody else has, which customers have us watch. One row per account and name: several accounts may watch
 * the same name, it is asked about once for all of them, and each row remembers what its own customer has been told.
 * Nothing about the name's holder is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('name_watches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->comment('Who asked, and who is written to')->constrained()->nullOnDelete();
            $table->foreignId('tld_id')->constrained()->cascadeOnDelete();
            $table->string('domain', 253)->comment('ASCII, lower case');

            $table->string('stage', 20)->default('new')->comment('What the last look saw');
            $table->timestamp('stage_since')->nullable();
            $table->string('doubted_stage', 20)->nullable()->comment('A change seen once, which the next look has to confirm');
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('free_from')->nullable()->comment('When anyone may register it if nobody renews it, where the registry’s rules fix the day');
            $table->boolean('premium')->default(false);
            $table->unsignedInteger('round')->default(1)->comment('Goes up when a name that was about to become free is kept after all');

            $table->timestamp('looked_at')->nullable()->comment('The last look that learned something');
            $table->timestamp('next_look_at')->nullable();
            $table->string('problem', 500)->nullable()->comment('Why the last look learned nothing, for staff');

            $table->timestamp('ends_at')->nullable();
            $table->timestamp('reminded_at')->nullable()->comment('Told that the watch ends soon');
            $table->timestamp('ended_at')->nullable();
            $table->string('end_reason', 20)->nullable();
            $table->timestamps();

            $table->unique(['account_id', 'domain']);
            $table->index(['ended_at', 'next_look_at']);
            $table->index('domain');
        });

        Schema::create('name_watch_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('name_watch_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('round');
            $table->string('kind', 20);
            $table->timestamps();

            // Each kind of email once in a round, whatever runs at the same time.
            $table->unique(['name_watch_id', 'round', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('name_watch_notices');
        Schema::dropIfExists('name_watches');
    }
};
