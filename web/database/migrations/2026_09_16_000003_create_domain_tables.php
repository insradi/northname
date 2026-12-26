<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('domains', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->foreignId('tld_id')->constrained()->restrictOnDelete();
            $table->string('name', 253)->unique()->comment('ASCII (punycode for IDN), lowercase');
            $table->string('unicode_name', 253);
            $table->string('status', 20)->index();
            $table->string('registry_id', 100)->nullable()->comment('Registry object ID (ROID / reseller ID)');
            $table->timestamp('registered_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->boolean('auto_renew')->default(true);
            $table->boolean('transfer_lock')->default(true);
            $table->text('auth_code')->nullable()->comment('Encrypted');
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
        });

        Schema::create('domain_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('domain_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained()->restrictOnDelete();
            $table->string('role', 20);
            $table->timestamps();

            $table->unique(['domain_id', 'role']);
        });

        Schema::create('domain_nameservers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('domain_id')->constrained()->cascadeOnDelete();
            $table->string('hostname', 253);
            $table->unsignedTinyInteger('position')->default(0);
            $table->string('ipv4', 15)->nullable()->comment('Glue, only for in-domain nameservers');
            $table->string('ipv6', 45)->nullable();
            $table->timestamps();

            $table->unique(['domain_id', 'hostname']);
        });

        Schema::create('domain_ds_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('domain_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('key_tag');
            $table->unsignedTinyInteger('algorithm');
            $table->unsignedTinyInteger('digest_type');
            $table->string('digest', 128);
            $table->timestamps();

            $table->unique(['domain_id', 'key_tag', 'algorithm', 'digest_type', 'digest'], 'domain_ds_records_unique');
        });

        Schema::create('dns_zones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('domain_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 253)->unique();
            $table->string('provider', 20)->default('powerdns');
            $table->boolean('dnssec')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dns_zones');
        Schema::dropIfExists('domain_ds_records');
        Schema::dropIfExists('domain_nameservers');
        Schema::dropIfExists('domain_contacts');
        Schema::dropIfExists('domains');
    }
};
