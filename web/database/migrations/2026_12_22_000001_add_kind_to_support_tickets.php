<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * P50: a customer's notice that they withdraw from a contract is a support request of its own kind, so staff see it at
 * once and the money goes back in time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_tickets', function (Blueprint $table) {
            $table->string('kind', 20)->default('question')->after('uuid')->comment('question, or withdrawal: a notice of withdrawal from a contract');
        });
    }

    public function down(): void
    {
        Schema::table('support_tickets', function (Blueprint $table) {
            $table->dropColumn('kind');
        });
    }
};
