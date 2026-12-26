<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * P58: support requests. A customer writes from the client area (the request carries the account, and optionally a
 * domain and an order), anyone else through the public form or by email. Staff answer in the admin, the answer goes out
 * by email, and an emailed reply finds its way back through the token in the reply address.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_tickets', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('channel', 10)->comment('web: the client area or the public form; email: a new email to the support address');
            $table->foreignId('account_id')->nullable()->comment('Set for requests from the client area only')->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->comment('Who wrote it, signed in')->constrained()->nullOnDelete();
            $table->string('name', 150);
            $table->string('email', 254)->comment('Where answers go');
            $table->string('locale', 5)->default('en');
            $table->string('subject', 200);
            $table->foreignId('domain_id')->nullable()->constrained()->nullOnDelete();
            $table->string('domain_name', 253)->nullable()->comment('ASCII');
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 20)->default('open');
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('respond_by')->nullable()->comment('While it waits for an answer');
            $table->string('reply_token', 40)->unique()->comment('In the reply address of its emails, nowhere else');
            $table->string('ip', 45)->nullable()->comment('Where a web request came from, against misuse of the forms');
            $table->timestamp('last_message_at')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'respond_by']);
            $table->index(['account_id', 'status']);
            $table->index('email');
        });

        Schema::create('support_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('support_ticket_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 10)->comment('customer; staff: an answer the customer sees; note: staff only');
            $table->string('channel', 10)->comment('web, email, or staff: entered by staff for the customer');
            $table->foreignId('user_id')->nullable()->comment('The customer or staff member who wrote it')->constrained()->nullOnDelete();
            $table->string('from_email', 254)->nullable()->comment('The sender of an emailed message');
            $table->mediumText('body');
            $table->boolean('unverified_sender')->default(false)->comment('An email with the token from an address that is not the customer: kept as a note');
            $table->unsignedSmallInteger('attachments_dropped')->default(0)->comment('Attachments of an email, not kept');
            $table->string('email_message_id', 255)->nullable()->comment('Message-ID of an emailed message, so a repeat is recognised');
            $table->timestamps();

            $table->index('email_message_id');
        });

        Schema::create('canned_replies', function (Blueprint $table) {
            $table->id();
            $table->string('title', 100);
            $table->text('body_en');
            $table->text('body_fi');
            $table->text('body_sv');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('canned_replies');
        Schema::dropIfExists('support_messages');
        Schema::dropIfExists('support_tickets');
    }
};
