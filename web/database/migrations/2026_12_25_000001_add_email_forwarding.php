<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * P62: email forwarding, done by the service box. An address of a domain (an alias) goes to one or more mailboxes
 * elsewhere (destinations), each of which has said yes once. Of the messages only a log is kept, for 30 days.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_destinations', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('address', 254)->comment('Lower case');
            $table->string('locale', 5)->comment('Of the customer who added it: the mailbox is written to in this language');
            $table->timestamp('asked_at')->nullable()->comment('When the confirmation link was last sent');
            $table->timestamp('confirmed_at')->nullable()->comment('Nothing is forwarded there before');
            $table->timestamp('stopped_at')->nullable()->comment('Its owner said no, with the same link');
            $table->timestamp('paused_at')->nullable();
            $table->string('pause_reason', 20)->nullable();
            $table->string('pause_detail', 500)->nullable()->comment('What the mailbox’s server said');
            $table->timestamps();

            $table->unique(['account_id', 'address']);
        });

        Schema::create('mail_aliases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('domain_id')->constrained()->cascadeOnDelete();
            $table->string('local_part', 64)->comment('Before the @, lower case; * for every name without one of its own');
            $table->boolean('enabled')->default(true)->comment('The customer’s own switch');
            $table->timestamp('paused_at')->nullable();
            $table->string('pause_reason', 20)->nullable();
            $table->timestamps();

            $table->unique(['domain_id', 'local_part']);
        });

        Schema::create('mail_routes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mail_alias_id')->constrained()->cascadeOnDelete();
            $table->foreignId('mail_destination_id')->constrained()->cascadeOnDelete();
            $table->string('token', 24)->unique()->comment('In the sender’s address of what is forwarded, so that a bounce finds its way back');
            $table->timestamps();

            $table->unique(['mail_alias_id', 'mail_destination_id']);
        });

        Schema::create('mail_forward_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_id', 32)->unique()->comment('Given by the box, which may tell of one twice');
            $table->foreignId('domain_id')->constrained()->cascadeOnDelete();
            $table->foreignId('mail_alias_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('mail_destination_id')->nullable()->comment('None for what was refused at the door')->constrained()->nullOnDelete();
            $table->string('recipient', 254)->comment('The address at the customer’s domain');
            $table->string('sender_domain', 253)->default('')->comment('Never the sender’s whole address');
            $table->string('verdict', 20);
            $table->string('detail', 300)->nullable();
            $table->timestamp('at');

            $table->index(['domain_id', 'at']);
            $table->index(['mail_alias_id', 'verdict', 'at']);
            $table->index(['mail_destination_id', 'verdict', 'at']);
            $table->index('at');
        });

        Schema::table('service_box_status', function (Blueprint $table) {
            $table->unsignedInteger('mail_late')->nullable()->after('mail_queue')->comment('Messages that have waited for over an hour');
            $table->string('mail_late_reason', 300)->nullable()->after('mail_late');
        });
    }

    public function down(): void
    {
        Schema::table('service_box_status', fn (Blueprint $table) => $table->dropColumn(['mail_late', 'mail_late_reason']));
        Schema::dropIfExists('mail_forward_events');
        Schema::dropIfExists('mail_routes');
        Schema::dropIfExists('mail_aliases');
        Schema::dropIfExists('mail_destinations');
    }
};
