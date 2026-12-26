<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * P49: hijack protection and account recovery. Transfers away the registries report (with the deny that stops one),
 * the per-account change delay with the changes waiting for their owners, and staff-guided two-factor recoveries.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->boolean('change_delay')->default(false)->after('einvoice_operator');
        });

        Schema::create('transfer_away_requests', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('domain_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            // The registry's own reference for the request (Dynadot's transfer-away order ID).
            $table->string('reference', 100);
            $table->string('registry_status', 60)->nullable();
            $table->string('status', 20);
            $table->timestamp('detected_at');
            $table->timestamp('deny_requested_at')->nullable();
            $table->foreignId('deny_requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('denied_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['domain_id', 'reference']);
            $table->index('status');
        });

        Schema::create('delayed_changes', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('domain_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 30);
            // What to do when it goes ahead: nameservers, or the member and role. Never a secret.
            $table->json('payload')->nullable();
            $table->string('status', 20);
            $table->timestamp('effective_at');
            $table->timestamp('applied_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('failure', 250)->nullable();
            $table->timestamps();

            $table->index(['status', 'effective_at']);
        });

        Schema::create('delayed_change_confirmations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delayed_change_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['delayed_change_id', 'user_id']);
        });

        Schema::create('account_recoveries', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            // The customer who lost their second factor.
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            // Which identity checks staff did, and their notes. Never an identity code or a card number.
            $table->json('identity_checks');
            $table->text('notes')->nullable();
            $table->string('status', 20);
            $table->timestamp('completes_at');
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 250)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_recoveries');
        Schema::dropIfExists('delayed_change_confirmations');
        Schema::dropIfExists('delayed_changes');
        Schema::dropIfExists('transfer_away_requests');

        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn('change_delay');
        });
    }
};
