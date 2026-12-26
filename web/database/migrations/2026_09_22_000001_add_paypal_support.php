<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * P32: accounts can be frozen after a chargeback, and gateway webhook deliveries are remembered so a repeated
 * delivery is handled once. No payload is stored: it holds the payer's personal data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->timestamp('frozen_at')->nullable()->after('name');
            $table->string('frozen_reason', 255)->nullable()->after('frozen_at');
        });

        Schema::create('gateway_events', function (Blueprint $table) {
            $table->id();
            $table->string('gateway', 20);
            $table->string('event_id', 128);
            $table->string('type', 64);
            $table->string('resource_id', 128)->nullable();
            $table->string('outcome', 30)->comment('processed, ignored or failed');
            $table->string('note', 255)->nullable();
            $table->timestamps();

            $table->unique(['gateway', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_events');

        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn(['frozen_at', 'frozen_reason']);
        });
    }
};
