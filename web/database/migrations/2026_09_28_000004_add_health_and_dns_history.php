<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * P64: the domain health check keeps each domain's latest result, and every change to a zone on Northname DNS goes
 * into its history, with what it removed and added so it can be undone. Templates applied before this (P63) get
 * their history entry now, so they can be undone the same way.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('domain_health_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('domain_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('status', 10)->nullable()->comment('The worst finding; null until the first check');
            $table->json('findings')->nullable()->comment('Codes and facts; worded when shown');
            $table->timestamp('checked_at')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamp('requested_at')->nullable()->comment('A customer asked for a check that has not run yet');
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('checked_at');
        });

        Schema::create('dns_zone_changes', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('dns_zone_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 30);
            $table->json('details')->nullable();
            $table->json('before')->comment('The records the change removed');
            $table->json('after')->comment('The records the change added');
            $table->foreignId('undoes_change_id')->nullable()->constrained('dns_zone_changes')->nullOnDelete();
            $table->foreignId('undone_by_change_id')->nullable()->constrained('dns_zone_changes')->nullOnDelete();
            $table->timestamps();

            $table->index(['dns_zone_id', 'created_at']);
        });

        Schema::table('dns_template_applications', function (Blueprint $table) {
            $table->foreignId('dns_zone_change_id')->nullable()->after('dns_zone_id')->constrained()->nullOnDelete();
        });

        foreach (DB::table('dns_template_applications')->orderBy('id')->get() as $application) {
            $id = DB::table('dns_zone_changes')->insertGetId([
                'uuid' => (string) Str::uuid(),
                'dns_zone_id' => $application->dns_zone_id,
                'user_id' => $application->user_id,
                'kind' => 'template_applied',
                'details' => json_encode(['service' => $application->service_name, 'source' => $application->source]),
                'before' => $application->removed,
                'after' => $application->added,
                'created_at' => $application->created_at,
                'updated_at' => $application->created_at,
            ]);

            DB::table('dns_template_applications')->where('id', $application->id)->update(['dns_zone_change_id' => $id]);
        }
    }

    public function down(): void
    {
        Schema::table('dns_template_applications', function (Blueprint $table) {
            $table->dropConstrainedForeignId('dns_zone_change_id');
        });

        Schema::dropIfExists('dns_zone_changes');
        Schema::dropIfExists('domain_health_checks');
    }
};
