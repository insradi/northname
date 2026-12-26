<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * P04: off-site backups and monitoring. The root timer on server asks the app for work and reports each run back here
 * (backup, storage test, restore check); `monitor:check` keeps the latest result of every check, which the alerts work
 * from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_runs', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20)->comment('backup, storage_test or restore_check');
            $table->string('status', 20)->default('requested');
            $table->string('trigger', 10)->comment('schedule or staff');
            $table->foreignId('requested_by')->nullable()->comment('The staff member who asked')->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable()->comment('When the server took it');
            $table->timestamp('finished_at')->nullable();
            $table->string('snapshot', 64)->nullable()->comment('The restic snapshot ID');
            $table->unsignedBigInteger('bytes')->nullable()->comment('Size of what was backed up');
            $table->unsignedInteger('files')->nullable();
            $table->unsignedInteger('seconds')->nullable();
            $table->json('details')->nullable()->comment('What a restore check found, or a test\'s answer');
            $table->text('error')->nullable()->comment('What went wrong, from the server; never credentials');
            $table->timestamps();

            $table->index(['kind', 'status']);
        });

        Schema::create('monitor_checks', function (Blueprint $table) {
            $table->id();
            $table->string('key', 40)->unique();
            $table->string('status', 10)->comment('ok, warning, failing or unknown');
            $table->text('message')->nullable();
            $table->timestamp('failing_since')->nullable()->comment('Start of the current failure');
            $table->timestamp('alerted_at')->nullable()->comment('Last alert or reminder for the current failure');
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('monitor_checks');
        Schema::dropIfExists('backup_runs');
    }
};
