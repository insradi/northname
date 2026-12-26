<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * P66: ordering a transfer in, changing the holder of a domain, moving domains between accounts, and doing one thing to
 * many domains at once.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['cart_items', 'order_items'] as $items) {
            Schema::table($items, function (Blueprint $table) {
                $table->text('transfer_code')->nullable()->comment('Encrypted: the code a domain moves to us with, until its order is carried out or over');
            });
        }

        Schema::table('contacts', function (Blueprint $table) {
            $table->boolean('came_with_domain')->default(false)->comment('The holder of a domain that was moved here from another account; never offered for new orders');
        });

        Schema::table('dns_zone_changes', function (Blueprint $table) {
            $table->boolean('before_move')->default(false)->comment('Made while the domain was in another account, whose people the history no longer names');
        });

        Schema::create('bulk_runs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 30);
            // What to do to each domain: nameservers, or a template with its values. Never a secret.
            $table->json('details')->nullable();
            $table->string('status', 20);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'status']);
        });

        Schema::create('bulk_run_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bulk_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('domain_id')->nullable()->constrained()->nullOnDelete();
            $table->string('domain_name', 253);
            // The registry's part of it, if it has one; its state is the item's state.
            $table->foreignId('registry_operation_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('done_at')->nullable();
            $table->string('problem', 500)->nullable()->comment('Why nothing was done, in the language of whoever asked');
            $table->timestamps();

            $table->unique(['bulk_run_id', 'domain_name']);
        });

        Schema::create('domain_moves', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('from_account_id')->constrained('accounts')->cascadeOnDelete();
            $table->foreignId('to_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('answered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('to_email', 255)->nullable()->comment('Who may accept: the customer who signs in with this address');
            $table->boolean('with_mail')->default(true)->comment('Its forwarded addresses go along, with the mailboxes they go to');
            $table->boolean('new_holder')->nullable()->comment('The receiver named a holder of their own');
            $table->json('agreements')->nullable()->comment('What the receiver accepted: document => version');
            $table->string('status', 20);
            $table->timestamp('offered_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamp('keys_told_at')->nullable()->comment('When the present holders heard that the registry sends them keys');
            $table->timestamps();

            $table->index(['status', 'expires_at']);
            $table->index('to_email');
        });

        Schema::create('domain_move_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('domain_move_id')->constrained()->cascadeOnDelete();
            $table->foreignId('domain_id')->nullable()->constrained()->nullOnDelete();
            $table->string('domain_name', 253);
            $table->timestamps();

            $table->unique(['domain_move_id', 'domain_name']);
        });

        Schema::create('holder_changes', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('domain_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->comment('The new holder')->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('domain_move_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 20);
            $table->text('holder_key')->nullable()->comment('Encrypted, only until the registry has answered');
            $table->timestamp('key_sent_at')->nullable()->comment('When the registry emailed the present holder a key');
            $table->string('problem', 500)->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            $table->index(['domain_id', 'status']);
            $table->index(['status', 'key_sent_at']);
        });

        // Neither registry takes anything for a change of registrar (CatalogueSeeder says the same to a new installation).
        foreach (DB::table('tlds')->whereIn('backend', ['fi_epp', 'ax_manual'])->pluck('id') as $tld) {
            if (DB::table('tld_costs')->where('tld_id', $tld)->where('action', 'transfer')->doesntExist()) {
                DB::table('tld_costs')->insert([
                    'tld_id' => $tld, 'action' => 'transfer', 'years' => 1, 'cost_cents' => 0, 'currency' => 'EUR', 'source' => 'manual',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        foreach (['holder_changes', 'domain_move_items', 'domain_moves', 'bulk_run_items', 'bulk_runs'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::table('dns_zone_changes', fn (Blueprint $table) => $table->dropColumn('before_move'));
        Schema::table('contacts', fn (Blueprint $table) => $table->dropColumn('came_with_domain'));

        foreach (['cart_items', 'order_items'] as $items) {
            Schema::table($items, fn (Blueprint $table) => $table->dropColumn('transfer_code'));
        }
    }
};
