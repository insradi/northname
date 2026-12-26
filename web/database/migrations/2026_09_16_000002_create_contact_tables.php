<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            $table->string('first_name', 100);
            $table->string('last_name', 100)->nullable();
            $table->string('organization', 255)->nullable();
            $table->string('registration_number', 50)->nullable()->comment('Company or association ID');
            $table->string('vat_number', 30)->nullable();
            $table->string('email', 255);
            $table->string('phone', 20)->comment('E.164, e.g. +358401234567');
            $table->string('address_line1', 255);
            $table->string('address_line2', 255)->nullable();
            $table->string('city', 100);
            $table->string('postal_code', 20);
            $table->string('state', 100)->nullable();
            $table->char('country_code', 2);
            $table->text('registry_data')->nullable()->comment('Encrypted JSON: TLD-specific identity data');
            $table->boolean('is_default')->default(false);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('contact_registry_handles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained()->cascadeOnDelete();
            $table->string('backend', 20);
            $table->string('handle', 64);
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['backend', 'handle']);
            $table->unique(['contact_id', 'backend']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_registry_handles');
        Schema::dropIfExists('contacts');
    }
};
