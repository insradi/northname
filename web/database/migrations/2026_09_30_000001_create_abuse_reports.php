<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * P48: abuse reports and domain suspension. A report names a domain (Northname's or not), what it is used for and the
 * evidence. Staff review it by its deadline, may notify the holder, suspend the domain (clientHold) and lift it again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('abuse_reports', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('source', 10)->comment('web: the public form; staff: entered from an email, a call or a registry');
            $table->string('category', 20);
            $table->string('status', 20)->default('new');
            $table->string('domain_name', 253)->comment('ASCII, as reported');
            $table->foreignId('domain_id')->nullable()->constrained()->nullOnDelete();
            $table->text('evidence')->comment('Addresses and description as sent: shown as text, never as links');
            $table->string('reporter_name', 150)->nullable();
            $table->string('reporter_email', 254)->nullable();
            $table->string('reporter_organisation', 150)->nullable();
            $table->boolean('reporter_is_authority')->default(false);
            $table->string('locale', 5)->default('en');
            $table->string('ip', 45)->nullable()->comment('Where a web report came from, against misuse of the form');
            $table->timestamp('respond_by');
            $table->timestamp('acknowledged_at')->nullable()->comment('Receipt emailed to the reporter');
            $table->timestamp('taken_at')->nullable();
            $table->foreignId('taken_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('holder_notified_at')->nullable();
            $table->string('hotline_reference', 100)->nullable()->comment('CSAM: the reference the police or hotline gave');
            $table->string('outcome', 30)->nullable();
            $table->text('closing_note')->nullable()->comment('For staff; never sent');
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'respond_by']);
            $table->index('category');
        });

        Schema::table('domains', function (Blueprint $table) {
            $table->timestamp('suspended_at')->nullable()->after('status')->comment('On hold because of an abuse report');
            $table->foreignId('suspension_report_id')->nullable()->after('suspended_at')->constrained('abuse_reports')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('domains', function (Blueprint $table) {
            $table->dropConstrainedForeignId('suspension_report_id');
            $table->dropColumn('suspended_at');
        });

        Schema::dropIfExists('abuse_reports');
    }
};
