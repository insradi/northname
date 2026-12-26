<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The customer API (P74): its tokens, the answers kept for repeated writes, and the webhooks customers set up.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_tokens', function (Blueprint $table) {
            $table->id();
            $table->morphs('tokenable');
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('token', 64)->unique()->comment('SHA-256 of the token; the token itself is shown once and kept nowhere');
            $table->json('abilities')->comment('Scopes (App\Enums\ApiScope)');
            $table->json('allowed_ips')->nullable()->comment('Addresses and networks it works from. Null: anywhere');
            $table->json('addresses')->nullable()->comment('Where it has been used from, and since when');
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_used_ip', 45)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        Schema::create('api_idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->char('key_hash', 64)->comment('SHA-256 of the Idempotency-Key: the database would take "a" and "A" for the same');
            $table->char('fingerprint', 64)->comment('HMAC of the method, the path and the body');
            $table->unsignedSmallInteger('status')->nullable()->comment('Null: the first call is still at it, or broke off');
            $table->longText('answer')->nullable()->comment('Encrypted');
            $table->timestamp('created_at')->nullable()->index();
            $table->timestamp('finished_at')->nullable();
            $table->unique(['account_id', 'key_hash']);
        });

        Schema::create('webhook_endpoints', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('url', 500);
            $table->json('events');
            $table->text('secret')->comment('Encrypted');
            $table->text('previous_secret')->nullable()->comment('Encrypted; signs beside the new one for a while');
            $table->timestamp('previous_secret_until')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamp('failing_since')->nullable();
            $table->timestamp('switched_off_at')->nullable()->comment('By us, because nothing got through');
            $table->timestamp('last_delivered_at')->nullable();
            $table->timestamps();
        });

        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('type', 60);
            $table->longText('payload')->comment('The body as it is sent and signed');
            $table->timestamp('created_at')->nullable()->index();
        });

        Schema::create('webhook_deliveries', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('webhook_endpoint_id')->constrained()->cascadeOnDelete();
            $table->foreignId('webhook_event_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->string('problem', 200)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'next_attempt_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_deliveries');
        Schema::dropIfExists('webhook_events');
        Schema::dropIfExists('webhook_endpoints');
        Schema::dropIfExists('api_idempotency_keys');
        Schema::dropIfExists('api_tokens');
    }
};
