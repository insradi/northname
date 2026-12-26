<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Checkout (P30): the contact an order registers its domains to, and the registry terms the customer accepted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('contact_id')->nullable()->after('user_id')->constrained()->nullOnDelete();
        });

        Schema::create('order_agreements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('key', 50);
            $table->string('version', 50);
            $table->string('url', 255);
            $table->timestamp('accepted_at');
            $table->string('ip_address', 45)->nullable()->comment('Evidence of acceptance');
            $table->timestamps();

            $table->unique(['order_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_agreements');

        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('contact_id');
        });
    }
};
