<?php

use App\Models\Tld;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Renewals and expiry (P42): the notices sent about each domain's expiry, one per kind and expiry date so none goes
 * twice, and the expiry rules for .fi and .ax, which the law sets (Act 917/2014 §§ 163, 169): the registry removes a
 * domain when it expires, it can be renewed in the month after, and then anyone may register it. No redemption.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('domain_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('domain_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 30)->comment('before_60 … before_1, credit_short, auto_renewed, expired, redemption, last_chance, deleted, or a staff notice');
            $table->date('expires_on')->comment('The expiry date the notice was about');
            $table->unsignedSmallInteger('recipients')->default(0);
            $table->timestamps();

            $table->unique(['domain_id', 'kind', 'expires_on']);
        });

        // Through the model, so CatalogueObserver audits the change like any other catalogue edit. Only empty values
        // are filled: staff may already have set their own.
        foreach (Tld::query()->whereIn('name', ['fi', 'ax'])->get() as $tld) {
            $changes = array_filter([
                'grace_period_days' => $tld->getAttribute('grace_period_days') === null ? 30 : null,
                'redemption_period_days' => $tld->getAttribute('redemption_period_days') === null ? 0 : null,
            ], fn (?int $value): bool => $value !== null);

            if ($changes !== []) {
                $tld->update($changes);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('domain_notices');
    }
};
