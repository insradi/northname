<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('node_jobs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('kind', 20);
            $table->string('command', 50);
            $table->string('reference', 255)->nullable()->comment('What the job is about (domain, setting key); never secrets');
            $table->unsignedTinyInteger('priority')->default(0);
            $table->string('status', 20);
            $table->text('payload')->nullable()->comment('Encrypted; removed once the job is finished');
            $table->text('result')->nullable()->comment('Encrypted; removed once read');
            $table->string('expected_fingerprint', 64)->nullable()->comment('Config jobs: salted fingerprint node must confirm');
            $table->string('error_kind', 20)->nullable();
            $table->string('error_code', 50)->nullable();
            $table->text('error_message')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('lease_token', 64)->nullable();
            $table->timestamp('leased_until')->nullable();
            $table->timestamp('deadline_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'priority', 'id']);
            $table->index(['kind', 'reference']);
        });

        Schema::create('node_status', function (Blueprint $table) {
            $table->id();
            $table->string('node', 30)->unique();
            $table->timestamp('last_heartbeat_at')->nullable();
            $table->string('worker_version', 50)->nullable();
            $table->string('environment', 20)->nullable()->comment('test or production, as the worker reports it');
            $table->boolean('epp_connected')->default(false);
            $table->string('epp_error', 255)->nullable();
            $table->string('config_public_key', 64)->nullable()->comment('X25519 public key (base64) for sealed secrets');
            $table->json('secrets')->nullable()->comment('Per key: fingerprint and time confirmed by node; never values');
            $table->timestamp('offline_alerted_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('node_status');
        Schema::dropIfExists('node_jobs');
    }
};
