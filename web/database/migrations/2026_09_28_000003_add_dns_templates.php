<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * P63: DNS templates and Domain Connect. Each template applied to a zone keeps what it added and removed, so it can
 * be undone. Domain Connect templates are imported by staff, one reviewed file at a time; the built-in ones are
 * files in resources/dns-templates and need no table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dns_template_applications', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('dns_zone_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('source', 20)->comment('builtin or domain_connect');
            $table->string('provider_id', 255);
            $table->string('service_id', 255);
            $table->string('service_name', 255);
            $table->string('host', 253)->default('')->comment('Relative to the zone; empty for the domain itself');
            $table->json('variables')->comment('DNS record data only, public once published');
            $table->json('added');
            $table->json('removed');
            $table->timestamp('undone_at')->nullable();
            $table->foreignId('undone_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['dns_zone_id', 'created_at']);
        });

        Schema::create('domain_connect_templates', function (Blueprint $table) {
            $table->id();
            $table->string('provider_id', 255);
            $table->string('service_id', 255);
            $table->unsignedInteger('version')->default(1);
            $table->longText('template')->comment('The JSON as imported');
            $table->char('sha256', 64);
            $table->string('source_url', 500)->nullable()->comment('A file at a fixed commit of Domain-Connect/Templates');
            $table->string('status', 20)->default('pending');
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['provider_id', 'service_id']);
            $table->index('status');
        });

        // Every zone gains the _domainconnect record: publish them all again.
        DB::table('dns_zones')->where('status', 'active')->increment('version');
    }

    public function down(): void
    {
        Schema::dropIfExists('domain_connect_templates');
        Schema::dropIfExists('dns_template_applications');
    }
};
