<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Whether an ending takes DNSSEC was "no" for every ending imported from Dynadot, because its price list doesn't say (P70).
 * "Not known" is a state of its own now, and App\Registry\Dynadot\EndingDnssec finds out from the DNS.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tlds', function (Blueprint $table) {
            $table->boolean('supports_dnssec')->nullable()->default(null)->comment('Null: nobody has said, and when the DNS was last asked, the ending was not signed')->change();
        });

        DB::table('tlds')->where('backend', 'dynadot')->where('supports_dnssec', false)->update(['supports_dnssec' => null]);
    }

    public function down(): void
    {
        DB::table('tlds')->whereNull('supports_dnssec')->update(['supports_dnssec' => false]);

        Schema::table('tlds', function (Blueprint $table) {
            $table->boolean('supports_dnssec')->nullable(false)->default(false)->comment('')->change();
        });
    }
};
