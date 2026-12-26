<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Promo codes, and credit for customers who bring others (P71).
 *
 * A discount is taken off before anything else is worked out: `order_items.amount_cents` and `orders.total_cents` are what the
 * customer pays, as before, and `discount_cents` beside them says how much was taken off.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promo_codes', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique()->comment('Capital letters, digits and hyphens');
            $table->string('note', 255)->nullable()->comment('For staff');
            $table->unsignedInteger('percent_bp')->nullable()->comment('Basis points off the price (2000 = 20 %), or');
            $table->unsignedInteger('amount_cents')->nullable()->comment('so much off');
            $table->boolean('every_year')->default(false)->comment('Off every year ordered and every renewal after it; otherwise off the first year only');
            $table->json('actions')->comment('What it can be used for: register, transfer, renew');
            $table->json('endings')->nullable()->comment('Names without the dot; null = all endings');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->unsignedInteger('most_uses')->nullable()->comment('Domains, of all customers together');
            $table->unsignedInteger('most_uses_each')->nullable()->comment('Domains of one account');
            $table->boolean('combines')->default(false)->comment('Adds up with other codes that do');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('cart_promo_codes', function (Blueprint $table) {
            $table->foreignId('cart_id')->constrained()->cascadeOnDelete();
            $table->foreignId('promo_code_id')->constrained()->cascadeOnDelete();
            $table->primary(['cart_id', 'promo_code_id']);
        });

        Schema::create('order_item_discounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('promo_code_id')->constrained()->restrictOnDelete();
            $table->string('code', 40);
            $table->unsignedInteger('amount_cents')->comment('Already taken off the item’s amount');
            $table->boolean('is_kept')->default(false)->comment('A renewal that keeps the price of an earlier order: no new use of the code');
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['order_item_id', 'promo_code_id']);
            $table->index(['promo_code_id', 'is_kept']);
        });

        Schema::create('domain_promo_codes', function (Blueprint $table) {
            $table->foreignId('domain_id')->constrained()->cascadeOnDelete();
            $table->foreignId('promo_code_id')->constrained()->restrictOnDelete();
            $table->primary(['domain_id', 'promo_code_id']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedInteger('discount_cents')->default(0)->after('currency')->comment('Already taken off the subtotal and the total');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->unsignedInteger('discount_cents')->default(0)->after('years')->comment('Already taken off amount_cents');
        });

        Schema::table('accounts', function (Blueprint $table) {
            $table->string('invitation_code', 12)->nullable()->unique()->after('name')->comment('The end of its invitation link');
        });

        Schema::create('invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inviter_account_id')->constrained('accounts')->cascadeOnDelete();
            $table->foreignId('invited_account_id')->unique()->constrained('accounts')->cascadeOnDelete();
            $table->string('status', 20)->index();
            $table->unsignedInteger('inviter_cents')->comment('Promised when the invited account was opened');
            $table->unsignedInteger('invited_cents')->comment('The same');
            $table->unsignedInteger('least_order_cents')->comment('What the order that counts must be worth, as promised then');
            $table->foreignId('order_id')->nullable()->comment('The order that counted')->constrained()->nullOnDelete();
            $table->string('reason', 30)->nullable()->comment('Why it waits for a person or came to nothing');
            $table->string('detail', 255)->nullable()->comment('What was seen, for staff');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invitations');
        Schema::table('accounts', fn (Blueprint $table) => $table->dropColumn('invitation_code'));
        Schema::table('order_items', fn (Blueprint $table) => $table->dropColumn('discount_cents'));
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('discount_cents'));
        Schema::dropIfExists('domain_promo_codes');
        Schema::dropIfExists('order_item_discounts');
        Schema::dropIfExists('cart_promo_codes');
        Schema::dropIfExists('promo_codes');
    }
};
