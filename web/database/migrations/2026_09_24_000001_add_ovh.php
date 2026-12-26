<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * P28: OVH answers an order with a task that finishes minutes or days later, so the operation waiting for it is
 * remembered here and finished by `registry:poll-ovh-tasks`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ovh_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('registry_operation_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('domain', 253)->index();
            $table->unsignedBigInteger('ovh_task_id');
            $table->string('function', 60);
            $table->string('status', 30)->index();
            $table->string('order_id', 40)->nullable();
            $table->string('last_message', 255)->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['domain', 'ovh_task_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ovh_tasks');
    }
};
