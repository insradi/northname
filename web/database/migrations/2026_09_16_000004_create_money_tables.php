<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * All amounts are integer cents in `currency` (EUR at launch).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('carts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('session_id', 100)->nullable()->index();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        Schema::create('cart_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cart_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            $table->foreignId('tld_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('domain_name', 253)->nullable();
            $table->unsignedTinyInteger('years')->nullable();
            $table->unsignedInteger('price_cents')->comment('Price shown when added, to detect changes');
            $table->char('currency', 3)->default('EUR');
            $table->timestamps();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 20)->index();
            $table->char('currency', 3)->default('EUR');
            $table->unsignedInteger('subtotal_cents');
            $table->unsignedInteger('vat_cents')->default(0);
            $table->unsignedInteger('total_cents');
            $table->timestamp('placed_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            $table->foreignId('tld_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('domain_id')->nullable()->constrained()->nullOnDelete();
            $table->string('domain_name', 253)->nullable();
            $table->unsignedTinyInteger('years')->nullable();
            $table->unsignedInteger('amount_cents')->comment('Price snapshot for this item');
            $table->unsignedInteger('cost_cents')->nullable()->comment('Wholesale cost snapshot');
            $table->string('status', 20)->index();
            $table->timestamps();
        });

        Schema::create('payment_requests', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('gateway', 20);
            $table->string('status', 20)->index();
            $table->unsignedInteger('amount_cents');
            $table->char('currency', 3)->default('EUR');
            $table->char('gateway_currency', 3)->nullable()->comment('e.g. USD for WebMoney WMZ');
            $table->unsignedBigInteger('gateway_amount_minor')->nullable();
            $table->decimal('exchange_rate', 18, 8)->nullable()->comment('Snapshot, e.g. ECB EUR→USD');
            $table->string('reference', 64)->nullable()->index()->comment('RF reference or gateway invoice ID');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->foreignId('payment_request_id')->nullable()->constrained()->nullOnDelete();
            $table->string('gateway', 20);
            $table->string('gateway_reference', 128)->nullable();
            $table->string('status', 20)->index();
            $table->unsignedInteger('amount_cents');
            $table->char('currency', 3)->default('EUR');
            $table->char('gateway_currency', 3)->nullable();
            $table->unsignedBigInteger('gateway_amount_minor')->nullable();
            $table->text('raw')->nullable()->comment('Encrypted gateway payload');
            $table->timestamp('received_at')->nullable();
            $table->timestamps();

            $table->unique(['gateway', 'gateway_reference']);
        });

        Schema::create('refunds', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->foreignId('payment_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('order_item_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('method', 20);
            $table->string('status', 20)->index();
            $table->unsignedInteger('amount_cents');
            $table->char('currency', 3)->default('EUR');
            $table->string('reason', 255)->nullable();
            $table->string('gateway_reference', 128)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->string('type', 20);
            $table->bigInteger('amount_cents')->comment('Positive = credit added, negative = credit used');
            $table->bigInteger('balance_after_cents');
            $table->char('currency', 3)->default('EUR');
            $table->foreignId('payment_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('refund_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('description', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['account_id', 'id']);
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $table->string('series', 10)->default('NN');
            $table->unsignedInteger('number');
            $table->string('full_number', 30)->unique();
            $table->string('status', 20);
            $table->char('currency', 3)->default('EUR');
            $table->unsignedInteger('subtotal_cents');
            $table->unsignedInteger('vat_cents')->default(0);
            $table->unsignedInteger('total_cents');
            $table->string('vat_scheme', 20)->default('none');
            $table->json('vat_evidence')->nullable();
            $table->json('seller')->comment('Snapshot of seller details at issue time');
            $table->json('buyer')->comment('Snapshot of buyer details at issue time');
            $table->string('locale', 5)->default('en');
            $table->timestamp('issued_at');
            $table->timestamps();

            $table->unique(['series', 'number']);
        });

        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_item_id')->nullable()->constrained()->nullOnDelete();
            $table->string('description', 255);
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->unsignedInteger('unit_price_cents');
            $table->unsignedSmallInteger('vat_rate_bp')->default(0)->comment('Basis points: 2550 = 25.5%');
            $table->unsignedInteger('vat_cents')->default(0);
            $table->unsignedInteger('total_cents');
            $table->timestamps();
        });

        Schema::create('credit_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->foreignId('refund_id')->nullable()->constrained()->nullOnDelete();
            $table->string('series', 10)->default('CN');
            $table->unsignedInteger('number');
            $table->string('full_number', 30)->unique();
            $table->unsignedInteger('amount_cents');
            $table->unsignedInteger('vat_cents')->default(0);
            $table->string('reason', 255);
            $table->timestamp('issued_at');
            $table->timestamps();

            $table->unique(['series', 'number']);
        });

        Schema::create('vat_rates', function (Blueprint $table) {
            $table->id();
            $table->char('country_code', 2);
            $table->unsignedSmallInteger('rate_bp')->comment('Basis points: 2550 = 25.5%');
            $table->string('type', 20)->default('standard');
            $table->date('valid_from');
            $table->date('valid_to')->nullable();
            $table->timestamps();

            $table->index(['country_code', 'valid_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vat_rates');
        Schema::dropIfExists('credit_notes');
        Schema::dropIfExists('invoice_lines');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('ledger_entries');
        Schema::dropIfExists('refunds');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('payment_requests');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('cart_items');
        Schema::dropIfExists('carts');
    }
};
