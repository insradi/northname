<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('registry_operations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('domain_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('order_item_id')->nullable()->constrained()->nullOnDelete();
            $table->string('backend', 20);
            $table->string('type', 30);
            $table->string('status', 20);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->json('request')->nullable()->comment('Summary only: never secrets or auth codes');
            $table->json('response')->nullable();
            $table->string('error_code', 50)->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('available_at')->nullable()->comment('Next retry');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['backend', 'status']);
        });

        Schema::create('ax_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('registry_operation_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('status', 20)->index();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->json('result')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('registry_poll_messages', function (Blueprint $table) {
            $table->id();
            $table->string('backend', 20);
            $table->string('message_id', 100);
            $table->string('domain_name', 253)->nullable();
            $table->string('type', 50)->nullable();
            $table->json('payload');
            $table->timestamp('received_at');
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['backend', 'message_id']);
        });

        Schema::create('mail_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('recipient', 255);
            $table->string('subject', 255);
            $table->string('notification', 255)->nullable();
            $table->string('status', 20);
            $table->string('message_id', 255)->nullable();
            $table->text('error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_logs');
        Schema::dropIfExists('registry_poll_messages');
        Schema::dropIfExists('ax_tasks');
        Schema::dropIfExists('registry_operations');
    }
};
