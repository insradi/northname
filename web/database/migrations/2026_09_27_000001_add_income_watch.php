<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * P54: the VAT registration threshold warnings staff have had, so each level is sent once a calendar year, and an
 * index for the year-to-date sales sum the watch adds up every hour.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('income_threshold_alerts', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('level_percent');
            $table->bigInteger('sales_cents');
            $table->bigInteger('threshold_cents');
            $table->timestamps();

            $table->unique(['year', 'level_percent']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->index('paid_at');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['paid_at']);
        });

        Schema::dropIfExists('income_threshold_alerts');
    }
};
