<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * P35: gap-free invoice and credit-note numbers, the customer's VAT ID, and the optional e-invoice address.
 */
return new class extends Migration
{
    public function up(): void
    {
        // One row per series; a number is handed out under a row lock, so two payments at once can't share one.
        Schema::create('number_sequences', function (Blueprint $table) {
            $table->id();
            $table->string('series', 20)->unique();
            $table->unsignedInteger('next_number')->default(1);
            $table->timestamps();
        });

        Schema::table('accounts', function (Blueprint $table) {
            // For business customers: their VAT ID (checked with VIES) and, optionally, where to send e-invoices.
            $table->string('vat_id', 20)->nullable()->after('name');
            $table->string('einvoice_address', 40)->nullable()->after('vat_id');
            $table->string('einvoice_operator', 40)->nullable()->after('einvoice_address');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->timestamp('einvoice_sent_at')->nullable()->after('issued_at');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('einvoice_sent_at');
        });

        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn(['vat_id', 'einvoice_address', 'einvoice_operator']);
        });

        Schema::dropIfExists('number_sequences');
    }
};
