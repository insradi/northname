<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Transactional email (P44): the mail log gets the transport it went through, its language and what the provider said
 * afterwards (delivered, bounced, complained), and addresses that bounce for good or complain are kept so staff see
 * them on the customer's account.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mail_logs', function (Blueprint $table) {
            $table->string('mailer', 20)->nullable()->after('status')->comment('smtp, log or array: what was underneath');
            $table->string('locale', 5)->nullable()->after('mailer');
            $table->string('feedback', 1000)->nullable()->after('error')->comment('What the provider reported after sending');
            $table->timestamp('feedback_at')->nullable()->after('feedback');

            $table->index('message_id');
            $table->index('recipient');
            $table->index('created_at');
        });

        Schema::create('undeliverable_emails', function (Blueprint $table) {
            $table->id();
            $table->string('address', 255)->unique();
            $table->string('reason', 20)->comment('bounce or complaint');
            $table->string('detail', 1000)->nullable();
            $table->foreignId('mail_log_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('cleared_at')->nullable();
            $table->foreignId('cleared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('undeliverable_emails');

        Schema::table('mail_logs', function (Blueprint $table) {
            $table->dropIndex(['message_id']);
            $table->dropIndex(['recipient']);
            $table->dropIndex(['created_at']);
            $table->dropColumn(['mailer', 'locale', 'feedback', 'feedback_at']);
        });
    }
};
