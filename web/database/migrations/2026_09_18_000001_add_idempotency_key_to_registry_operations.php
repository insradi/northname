<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registry_operations', function (Blueprint $table) {
            $table->string('idempotency_key', 100)->nullable()->unique()->after('uuid')
                ->comment('e.g. order_item:12:register, so the same action is never queued twice');
            $table->index(['status', 'available_at']);
        });
    }

    public function down(): void
    {
        Schema::table('registry_operations', function (Blueprint $table) {
            $table->dropIndex(['status', 'available_at']);
            $table->dropUnique(['idempotency_key']);
            $table->dropColumn('idempotency_key');
        });
    }
};
