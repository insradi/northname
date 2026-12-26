<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The template with a new zone's own records lost the software's name (P75): customers see a template's ID in the address
 * of its page.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('dns_template_applications')->where('service_id', 'northname-no-email')->update(['service_id' => 'no-email']);
    }

    public function down(): void
    {
        DB::table('dns_template_applications')->where('service_id', 'no-email')->update(['service_id' => 'northname-no-email']);
    }
};
