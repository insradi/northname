<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ax_tasks', function (Blueprint $table) {
            // When staff were last reminded about this task, so `ax:remind` repeats at a fixed interval (P23).
            $table->timestamp('reminded_at')->nullable()->after('due_at');
            $table->index(['status', 'due_at']);
        });
    }

    public function down(): void
    {
        Schema::table('ax_tasks', function (Blueprint $table) {
            $table->dropIndex(['status', 'due_at']);
            $table->dropColumn('reminded_at');
        });
    }
};
