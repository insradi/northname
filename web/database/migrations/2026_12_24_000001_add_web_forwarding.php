<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * P61: web forwarding and parked pages, served by the service box. A forwarded name is a row here; its A and AAAA
 * records are worked out when the zone is published, so they follow the box wherever it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('web_forwards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('domain_id')->constrained()->cascadeOnDelete();
            $table->string('name', 253)->comment('Relative to the domain, @ for the domain itself; ASCII, lower case');
            $table->string('host', 253)->comment('The name in full');
            $table->text('target')->comment('An http or https address, escaped (App\Forwarding\ForwardTarget)');
            $table->boolean('permanent')->comment('301, otherwise 302');
            $table->boolean('keep_path')->comment('What the visitor typed after the name goes along');
            $table->timestamps();

            $table->unique(['domain_id', 'name']);
            $table->index('host');
        });

        Schema::table('domains', function (Blueprint $table) {
            $table->boolean('parked_page')->default(true)->after('transfer_lock')->comment('Visitors see a page of ours while the domain has no website');
            $table->boolean('for_sale')->default(false)->after('parked_page')->comment('That page says so, with a form to write to the owner');
        });

        Schema::table('dns_zones', function (Blueprint $table) {
            // Zones published while the box had other addresses, or before there was one, are published again.
            $table->string('box_addresses', 255)->default('')->after('published_at')->comment('The service box when the zone was last published');
        });

        Schema::table('dns_zone_changes', function (Blueprint $table) {
            // Kept with the change like its records, so that an undo brings the forwarding back too.
            $table->json('forwards_before')->nullable()->after('after')->comment('The web forwarding the change ended');
            $table->json('forwards_after')->nullable()->after('forwards_before')->comment('The web forwarding it started');
        });

        Schema::table('service_box_status', function (Blueprint $table) {
            // The box lists only its own names and those with a problem; these count all of them.
            $table->unsignedInteger('certificates_wanted')->nullable()->after('certificates');
            $table->unsignedInteger('certificates_working')->nullable()->after('certificates_wanted');
        });
    }

    public function down(): void
    {
        Schema::table('service_box_status', fn (Blueprint $table) => $table->dropColumn(['certificates_wanted', 'certificates_working']));
        Schema::table('dns_zone_changes', fn (Blueprint $table) => $table->dropColumn(['forwards_before', 'forwards_after']));
        Schema::table('dns_zones', fn (Blueprint $table) => $table->dropColumn('box_addresses'));
        Schema::table('domains', fn (Blueprint $table) => $table->dropColumn(['parked_page', 'for_sale']));
        Schema::dropIfExists('web_forwards');
    }
};
