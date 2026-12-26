<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Admin notifications by email (P56), and the record of recovery drills.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->timestamp('emailed_at')->nullable()->after('read_at');
        });

        // What is there already isn't news.
        DB::table('notifications')->update(['emailed_at' => now()]);

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('wants_admin_emails')->default(true)->after('staff_role');
        });

        Schema::create('drills', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);
            $table->string('result', 20);
            $table->date('done_on')->index();
            $table->unsignedInteger('minutes')->nullable();
            $table->string('summary', 250);
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('drills');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('wants_admin_emails'));
        Schema::table('notifications', fn (Blueprint $table) => $table->dropColumn('emailed_at'));
    }
};
