<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where somebody got an error instead of an answer (P73): one row for each kind of error at each place, for monitoring. Nothing in it
 * says who, or what they had typed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('error_pages', function (Blueprint $table) {
            $table->id();
            $table->char('fingerprint', 40)->unique()->comment('Of place and error');
            $table->string('place')->comment('GET /account/domains/{domain}, or the part of a page whose button it was');
            $table->string('error')->comment('The kind of error, and the first line of ours on the way to it');
            $table->unsignedInteger('times')->default(1);
            $table->timestamp('first_at')->useCurrent();
            $table->timestamp('last_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('error_pages');
    }
};
