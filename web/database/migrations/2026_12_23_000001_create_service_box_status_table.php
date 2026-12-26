<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_box_status', function (Blueprint $table) {
            $table->id();
            $table->timestamp('last_seen_at')->nullable();
            $table->string('agent_version', 20)->nullable();
            $table->string('applied_version', 16)->nullable()->comment('The configuration the box runs on');
            $table->string('wanted_version', 16)->nullable()->comment('The one it was offered last');
            $table->timestamp('applied_at')->nullable();
            $table->text('error')->nullable()->comment('Why the last configuration could not be put in place');
            $table->json('services')->nullable();
            $table->json('certificates')->nullable();
            $table->unsignedInteger('mail_queue')->nullable();
            $table->json('failed_units')->nullable();
            $table->unsignedTinyInteger('disk_free_percent')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_box_status');
    }
};
