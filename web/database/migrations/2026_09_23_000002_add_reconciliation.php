<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * P36: where a manual refund is sent, imported bank statements, and the daily check that what the gateways say
 * matches what Northname recorded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            // Where a refund or a credit withdrawal is paid out. Encrypted: it is the customer's bank account.
            $table->text('payout_iban')->nullable()->after('gateway_reference');
            $table->string('payout_name', 120)->nullable()->after('payout_iban');
        });

        // One imported camt.053 file. The hash refuses the same file twice, whoever uploads it.
        Schema::create('bank_statements', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('file_name', 190);
            $table->char('file_hash', 64)->unique();
            $table->string('statement_id', 64)->nullable();
            $table->string('account_iban', 40)->nullable();
            $table->char('currency', 3)->default('EUR');
            $table->date('from_date')->nullable();
            $table->date('to_date')->nullable();
            $table->bigInteger('opening_balance_cents')->nullable();
            $table->bigInteger('closing_balance_cents')->nullable();
            $table->unsignedInteger('entry_count')->default(0);
            $table->unsignedInteger('matched_count')->default(0);
            $table->unsignedInteger('unmatched_count')->default(0);
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // One line of a statement. Credits are positive; money leaving the account is kept for the record only.
        Schema::create('bank_statement_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_statement_id')->constrained()->cascadeOnDelete();
            $table->string('bank_reference', 120)->index();
            $table->date('value_date')->nullable();
            $table->bigInteger('amount_cents');
            $table->char('currency', 3)->default('EUR');
            $table->string('reference', 40)->nullable()->index();
            $table->string('payer_name', 190)->nullable();
            $table->string('message', 255)->nullable();
            $table->string('status', 20)->index();
            $table->foreignId('payment_request_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $table->string('note', 255)->nullable();
            $table->timestamps();
        });

        // One day, one gateway: what the gateway reports against what is in `payments`.
        Schema::create('reconciliation_runs', function (Blueprint $table) {
            $table->id();
            $table->string('gateway', 20);
            $table->date('for_date');
            $table->string('status', 20)->index();
            $table->unsignedInteger('gateway_count')->default(0);
            $table->bigInteger('gateway_cents')->default(0);
            $table->unsignedInteger('recorded_count')->default(0);
            $table->bigInteger('recorded_cents')->default(0);
            $table->json('differences')->nullable();
            $table->string('message', 255)->nullable();
            $table->timestamps();

            $table->unique(['gateway', 'for_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reconciliation_runs');
        Schema::dropIfExists('bank_statement_entries');
        Schema::dropIfExists('bank_statements');

        Schema::table('refunds', function (Blueprint $table) {
            $table->dropColumn(['payout_iban', 'payout_name']);
        });
    }
};
