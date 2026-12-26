<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * P47: the risk score an order was given, the evidence behind it, and who decided what happened next.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedSmallInteger('risk_score')->default(0)->after('total_cents');
            $table->string('risk_status', 20)->default('not_screened')->index()->after('risk_score');
            // Why the score is what it is. Kept so a decision can be explained months later.
            $table->json('risk_signals')->nullable()->after('risk_status');
            $table->string('risk_ip', 45)->nullable()->after('risk_signals');
            $table->foreignId('reviewed_by')->nullable()->after('risk_ip')->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');
            $table->string('review_note', 255)->nullable()->after('reviewed_at');
        });

        // Which country an address belongs to, from a database kept on this server: screening never calls anybody.
        // Addresses are stored as 16 bytes, IPv4 mapped into IPv6, so one comparison serves both.
        Schema::create('ip_country_ranges', function (Blueprint $table) {
            $table->id();
            $table->binary('start_ip', 16);
            $table->binary('end_ip', 16);
            $table->char('country_code', 2);

            $table->index('start_ip');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ip_country_ranges');

        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn(['risk_score', 'risk_status', 'risk_signals', 'risk_ip', 'reviewed_at', 'review_note']);
        });
    }
};
