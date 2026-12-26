<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Whether an ending's registry gives out new names (P73). Some stop, and go on renewing those that are there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tlds', function (Blueprint $table) {
            $table->boolean('new_registrations')->default(true)->after('is_active')->comment('Off: no new names. Renewals and transfers go on');
        });

        // OVH's own page says so of .ovh (read 2026-12-23).
        DB::table('tlds')->where(['name' => 'ovh', 'backend' => 'ovh'])->update(['new_registrations' => false]);
    }

    public function down(): void
    {
        Schema::table('tlds', function (Blueprint $table) {
            $table->dropColumn('new_registrations');
        });
    }
};
