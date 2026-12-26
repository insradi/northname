<?php

use App\Enums\PaymentGateway;
use App\Models\Domain;
use App\Models\Order;
use App\Models\Payment;
use App\Models\RegistryOperation;
use App\Models\User;
use Illuminate\Support\Facades\Route;

function staffWithTwoFactor(): User
{
    return User::factory()->staff()->withAppAuthentication()->create();
}

it('lets staff browse and open domains, orders, payments and registry operations', function () {
    $domain = Domain::factory()->create(['name' => 'lista.fi', 'unicode_name' => 'lista.fi']);
    $order = Order::factory()->create();
    $payment = Payment::factory()->create(['gateway' => PaymentGateway::PayPal]);
    $operation = RegistryOperation::factory()->for($domain)->create();

    $this->actingAs(staffWithTwoFactor());

    $this->get('/admin/domains')->assertOk()->assertSee('lista.fi');
    $this->get("/admin/domains/{$domain->id}")->assertOk()->assertSee('lista.fi');
    $this->get('/admin/orders')->assertOk();
    $this->get("/admin/orders/{$order->id}")->assertOk();
    $this->get('/admin/payments')->assertOk();
    $this->get("/admin/payments/{$payment->id}")->assertOk();
    $this->get('/admin/registry-operations')->assertOk();
    $this->get("/admin/registry-operations/{$operation->id}")->assertOk();
});

it('has no create or edit pages for these resources', function () {
    foreach (['domains', 'orders', 'payments', 'registry-operations'] as $slug) {
        expect(Route::has("filament.admin.resources.{$slug}.index"))->toBeTrue()
            ->and(Route::has("filament.admin.resources.{$slug}.create"))->toBeFalse()
            ->and(Route::has("filament.admin.resources.{$slug}.edit"))->toBeFalse();
    }
});

it('never shows the transfer auth code or the raw payment payload', function () {
    $domain = Domain::factory()->create(['auth_code' => 'Secret-Transfer-Key-123']);
    $payment = Payment::factory()->create(['raw' => ['payer_email' => 'buyer@example.com']]);

    $this->actingAs(staffWithTwoFactor());

    $this->get("/admin/domains/{$domain->id}")->assertOk()->assertDontSee('Secret-Transfer-Key-123');
    $this->get("/admin/payments/{$payment->id}")->assertOk()->assertDontSee('buyer@example.com');
});

it('keeps customers out of the admin resources', function () {
    $this->actingAs(User::factory()->create())->get('/admin/domains')->assertForbidden();
});
