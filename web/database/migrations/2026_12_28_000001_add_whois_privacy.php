<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WHOIS privacy (P67): which endings allow it, what each domain has, and what was chosen when it was ordered.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tlds', function (Blueprint $table) {
            $table->boolean('supports_privacy')->nullable()->after('supports_dnssec')->comment('The holder can be kept out of the public record. Null: there is nothing to switch, or nobody has said');
        });

        Schema::table('domains', function (Blueprint $table) {
            $table->boolean('whois_privacy')->nullable()->after('transfer_lock')->comment('True: the public record hides the holder, as the registrar has confirmed. Null: not known');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->boolean('whois_privacy')->nullable()->after('contact_id')->comment('Whether the holder of its new domains is to be hidden. Null: nobody was asked');
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('whois_privacy'));
        Schema::table('domains', fn (Blueprint $table) => $table->dropColumn('whois_privacy'));
        Schema::table('tlds', fn (Blueprint $table) => $table->dropColumn('supports_privacy'));
    }
};
