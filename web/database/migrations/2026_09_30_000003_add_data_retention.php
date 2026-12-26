<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * P57: data retention. A customer may close their account; the details are anonymised a set time later by the nightly
 * retention run, and a domain remembers when it left Northname, which starts the clock on the data kept for it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('closed_at')->nullable()->after('last_login_ip')->comment('The customer closed their account; no sign-in');
            $table->timestamp('anonymised_at')->nullable()->after('closed_at');
        });

        Schema::table('accounts', function (Blueprint $table) {
            $table->timestamp('closed_at')->nullable()->after('change_delay');
            $table->timestamp('anonymised_at')->nullable()->after('closed_at');
        });

        Schema::table('domains', function (Blueprint $table) {
            $table->timestamp('left_at')->nullable()->after('suspension_report_id')->comment('Moved away, deleted or never registered');
        });

        // Domains that had already gone: the last change is the best guess of when.
        DB::table('domains')
            ->whereIn('status', ['transferred_out', 'deleted', 'failed'])
            ->update(['left_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->dropColumn('left_at');
        });

        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn(['closed_at', 'anonymised_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['closed_at', 'anonymised_at']);
        });
    }
};
