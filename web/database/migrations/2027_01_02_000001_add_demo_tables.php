<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a demo keeps (P76): the state of its made-up registry in one row, and the emails it would have sent. Both stay empty
 * in a shop that is no demo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('demo_registry', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->longText('state');
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('demo_emails', function (Blueprint $table) {
            $table->id();
            $table->text('recipient');
            $table->string('subject', 500);
            $table->longText('html')->nullable();
            $table->longText('text')->nullable();
            $table->json('attachments')->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('demo_emails');
        Schema::dropIfExists('demo_registry');
    }
};
