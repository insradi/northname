<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tlds', function (Blueprint $table) {
            $table->id();
            $table->string('name', 63)->unique()->comment('ASCII, lowercase, without the dot, e.g. "fi"');
            $table->string('backend', 20)->index();
            $table->boolean('is_active')->default(true);
            $table->boolean('supports_idn')->default(false);
            $table->string('idn_characters', 255)->nullable()->comment('Extra characters allowed, e.g. "åäö"');
            $table->json('allowed_years')->comment('Registration periods offered, e.g. [1,3,5]');
            $table->unsignedSmallInteger('grace_period_days')->nullable();
            $table->unsignedSmallInteger('redemption_period_days')->nullable();
            $table->boolean('supports_dnssec')->default(false);
            $table->timestamps();
        });

        Schema::create('tld_costs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tld_id')->constrained()->cascadeOnDelete();
            $table->string('action', 20);
            $table->unsignedTinyInteger('years');
            $table->unsignedInteger('cost_cents')->comment('Wholesale cost for the whole period');
            $table->char('currency', 3)->default('EUR');
            $table->string('source', 20);
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['tld_id', 'action', 'years']);
        });

        Schema::create('price_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tld_id')->nullable()->comment('Null = default for all TLDs')->constrained()->cascadeOnDelete();
            $table->string('action', 20)->nullable()->comment('Null = all actions');
            $table->unsignedInteger('markup_percent_bp')->default(0)->comment('Basis points: 2000 = 20%');
            $table->integer('markup_fixed_cents')->default(0);
            $table->unsignedInteger('minimum_margin_cents')->default(0);
            $table->string('rounding', 20)->default('none');
            $table->smallInteger('priority')->default(0);
            $table->boolean('is_active')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('price_rules');
        Schema::dropIfExists('tld_costs');
        Schema::dropIfExists('tlds');
    }
};
