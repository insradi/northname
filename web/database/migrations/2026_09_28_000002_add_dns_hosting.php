<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * P41: DNS hosting. `dns_zones` (P13) gains what publishing and DNSSEC need, and the records themselves live here:
 * the provider is made to match them, so a zone can be published again anywhere (Bunny DNS later).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dns_zones', function (Blueprint $table) {
            $table->string('status', 20)->default('active')->after('provider');
            // Every change to the records raises `version`; the publisher records the version the provider has.
            $table->unsignedInteger('version')->default(1)->after('status');
            $table->unsignedInteger('published_version')->default(0)->after('version');
            $table->timestamp('published_at')->nullable()->after('published_version');
            $table->string('publish_error', 255)->nullable()->after('published_at')->comment('For staff; never shown to customers');
            $table->unsignedSmallInteger('publish_failures')->default(0)->after('publish_error');

            // `dnssec` (P13) says whether the zone is signed at the provider; the state is where DNSSEC is going.
            $table->string('dnssec_state', 20)->default('off')->after('dnssec');
            $table->timestamp('dnssec_since')->nullable()->after('dnssec_state');
            $table->timestamp('dnssec_signed_at')->nullable()->after('dnssec_since');
            $table->json('dnssec_key')->nullable()->after('dnssec_signed_at')->comment('Public key and DS record: not secret');
            $table->foreignId('ds_operation_id')->nullable()->after('dnssec_key')->constrained('registry_operations')->nullOnDelete();
            $table->string('dnssec_problem', 30)->nullable()->after('ds_operation_id');
            $table->timestamp('dnssec_alerted_at')->nullable()->after('dnssec_problem');

            $table->index('status');
            $table->index('dnssec_state');
        });

        Schema::create('dns_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dns_zone_id')->constrained()->cascadeOnDelete();
            $table->string('name', 253)->comment('Relative to the zone, @ for the zone itself; ASCII, lower case');
            $table->string('type', 10);
            $table->unsignedInteger('ttl');
            $table->text('content')->comment('As the nameservers publish it');
            $table->timestamps();

            $table->index(['dns_zone_id', 'name', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dns_records');

        Schema::table('dns_zones', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ds_operation_id');
            $table->dropIndex(['status']);
            $table->dropIndex(['dnssec_state']);
            $table->dropColumn([
                'status', 'version', 'published_version', 'published_at', 'publish_error', 'publish_failures',
                'dnssec_state', 'dnssec_since', 'dnssec_signed_at', 'dnssec_key', 'dnssec_problem', 'dnssec_alerted_at',
            ]);
        });
    }
};
