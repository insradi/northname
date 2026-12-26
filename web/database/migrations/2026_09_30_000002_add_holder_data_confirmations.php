<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * P53: keeping holder details correct. Once a year each account is asked to confirm or correct the details the
 * registries hold (ICANN's Whois Data Reminder Policy, and M68 § 3.4 for .fi and .ax), and every request is kept for
 * audits. A holder's email is also checked to work (M68 § 3.4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_confirmations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->timestamp('sent_at');
            $table->unsignedSmallInteger('recipients')->default(0);
            $table->json('contact_ids')->comment('The holder contacts shown, as they were');
            $table->json('shown')->comment('What the email showed, for audits: names, addresses, emails, phones, domains');
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('confirmed_email', 254)->nullable()->comment('A holder who confirmed through the emailed link');
            $table->timestamps();

            $table->index(['account_id', 'sent_at']);
        });

        Schema::table('contacts', function (Blueprint $table) {
            $table->timestamp('email_verified_at')->nullable()->after('email')->comment('The holder opened a link sent to this address');
            $table->timestamp('details_confirmed_at')->nullable()->after('email_verified_at');
        });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropColumn(['email_verified_at', 'details_confirmed_at']);
        });

        Schema::dropIfExists('data_confirmations');
    }
};
