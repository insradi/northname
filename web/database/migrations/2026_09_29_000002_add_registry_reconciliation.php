<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reconciliation with the registries (P43): each run against one registry, and each difference it finds between the
 * registry and Northname's record, until staff accept the registry's value or dismiss it, or the two agree again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('registry_checks', function (Blueprint $table) {
            $table->id();
            $table->string('backend', 20)->index();
            $table->string('source', 20)->comment('nightly, poll (a Traficom poll message named the domain) or staff');
            $table->string('status', 20)->index();
            $table->unsignedInteger('domains')->default(0)->comment('Domains of ours the registry was asked about');
            $table->unsignedInteger('checked')->default(0)->comment('Domains the registry answered for');
            $table->unsignedInteger('unreadable')->default(0)->comment('Domains it could not answer for');
            $table->unsignedInteger('differences')->default(0)->comment('Differences found for the first time');
            $table->text('message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('registry_drifts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('backend', 20);
            $table->foreignId('domain_id')->nullable()->comment('Null for a name the registry has and Northname doesn\'t')->constrained()->nullOnDelete();
            $table->string('domain_name', 253);
            $table->string('field', 20);
            $table->json('ours')->nullable();
            $table->json('theirs')->nullable();
            $table->string('status', 20)->index();
            $table->string('detail', 500)->nullable()->comment('What the registry said, where it helps');
            $table->foreignId('registry_check_id')->nullable()->comment('The run that first found it')->constrained()->nullOnDelete();
            $table->timestamp('detected_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 500)->nullable();
            $table->timestamps();

            $table->index(['backend', 'domain_name', 'field']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('registry_drifts');
        Schema::dropIfExists('registry_checks');
    }
};
