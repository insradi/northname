<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * P55: staff roles (every existing staff member becomes an owner), the role in each audit entry, and the calendar of
 * what Northname itself must renew or pay.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('staff_role', 20)->nullable()->after('is_staff');
        });

        DB::table('users')->where('is_staff', true)->update(['staff_role' => 'owner']);

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->string('actor_role', 20)->nullable()->after('user_id')->comment('The staff role at the time');
        });

        Schema::create('own_renewals', function (Blueprint $table) {
            $table->id();
            $table->string('source', 10)->default('staff');
            $table->string('detector_key', 100)->nullable()->unique()->comment('Detected items only');
            $table->string('category', 30);
            $table->string('title', 150);
            $table->date('due_on')->nullable()->comment('Null: not known (see problem)');
            $table->boolean('renews_itself')->default(false);
            $table->string('repeats', 10)->nullable()->comment('monthly, yearly or once (null)');
            $table->unsignedInteger('amount_cents')->nullable();
            $table->char('currency', 3)->default('EUR');
            $table->string('detail', 255)->nullable();
            $table->string('problem', 255)->nullable()->comment('Why the last detection could not read it');
            $table->text('notes')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();

            $table->index('due_on');
        });

        Schema::create('own_renewal_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('own_renewal_id')->constrained()->cascadeOnDelete();
            $table->date('due_on');
            $table->unsignedSmallInteger('days');
            $table->timestamp('sent_at');

            $table->unique(['own_renewal_id', 'due_on', 'days'], 'own_renewal_reminders_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('own_renewal_reminders');
        Schema::dropIfExists('own_renewals');

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropColumn('actor_role');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('staff_role');
        });
    }
};
