<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notices to every customer (P56): what staff wrote, once in each language, and which mailbox of which account it went to.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_notices', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('kind', 20);
            $table->string('status', 20)->default('draft')->index();
            $table->json('texts')->comment('Language => subject and body, in Markdown');
            $table->date('takes_effect_on')->nullable();
            $table->string('audience', 20)->comment('Whose accounts hear of it');
            $table->json('registries')->nullable()->comment('Only accounts with a domain at these');
            $table->json('domains')->nullable()->comment('Only the accounts these domains are in');
            $table->boolean('tell_holders')->default(false)->comment('Also holders whose address nobody in the account has');
            $table->timestamp('shown_until')->nullable()->comment('On every page of the site until then');
            $table->foreignId('written_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable()->comment('Everybody there was had been told');
            $table->timestamps();
        });

        Schema::create('customer_notice_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_notice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->comment('Null: the holder of a domain')->constrained()->nullOnDelete();
            $table->string('email')->nullable()->comment('Gone once the person’s data is');
            $table->string('locale', 5);
            $table->foreignId('same_as_id')->nullable()->comment('This mailbox hears of it through another account already')->constrained('customer_notice_deliveries')->nullOnDelete();
            $table->unsignedTinyInteger('tries')->default(0);
            $table->timestamp('claimed_at')->nullable()->comment('Being sent since');
            $table->timestamp('next_try_at')->nullable()->comment('Null while nothing is left to do');
            $table->timestamp('sent_at')->nullable();
            $table->foreignId('mail_log_id')->nullable()->constrained('mail_logs')->nullOnDelete();
            $table->string('problem', 500)->nullable();
            $table->timestamps();

            // One mailbox of one account, once.
            $table->unique(['customer_notice_id', 'account_id', 'email'], 'notice_delivery_unique');
            $table->index(['customer_notice_id', 'next_try_at'], 'notice_delivery_due');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_notice_deliveries');
        Schema::dropIfExists('customer_notices');
    }
};
