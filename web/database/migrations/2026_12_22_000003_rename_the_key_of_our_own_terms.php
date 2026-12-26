<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The shop's own terms are accepted under a key without the software's name (P75): it shows in the checkout's source.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('order_agreements')->where('key', 'northname_terms')->update(['key' => 'our_terms']);
    }

    public function down(): void
    {
        DB::table('order_agreements')->where('key', 'our_terms')->update(['key' => 'northname_terms']);
    }
};
