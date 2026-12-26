<?php

namespace App\Payments;

use App\Enums\PaymentGateway;
use App\Payments\BtcPay\BtcPayRefunds;
use App\Payments\Contracts\Gateway;
use App\Payments\Contracts\RefundsToOriginalMethod;
use App\Payments\PayPal\PayPalRefunds;
use Closure;
use Illuminate\Contracts\Container\Container;
use LogicException;

/**
 * The payment gateways that have an adapter. A method without one is never offered, whatever its settings say.
 */
class Gateways
{
    /** @var array<string, Closure(Container): Gateway> */
    private array $factories = [];

    public function __construct(private readonly Container $container) {}

    /**
     * @param  Closure(Container): Gateway  $factory
     */
    public function extend(PaymentGateway $gateway, Closure $factory): void
    {
        $this->factories[$gateway->value] = $factory;
    }

    /**
     * Takes every other way to pay out of the shop, for a demo (P76).
     */
    public function keepOnly(PaymentGateway ...$gateways): void
    {
        $this->factories = array_intersect_key($this->factories, array_flip(array_map(fn (PaymentGateway $gateway): string => $gateway->value, $gateways)));
    }

    public function has(PaymentGateway $gateway): bool
    {
        return isset($this->factories[$gateway->value]);
    }

    public function for(PaymentGateway $gateway): Gateway
    {
        if (! $this->has($gateway)) {
            throw new LogicException("There is no payment adapter for {$gateway->value} yet.");
        }

        return ($this->factories[$gateway->value])($this->container);
    }

    /**
     * The service that can send money back the way it came, for the gateways that can do it themselves (P32
     * PayPal, P33 BTCPay). Anything else is refunded by hand or to account credit (P36).
     */
    public function refundsFor(PaymentGateway $gateway): ?RefundsToOriginalMethod
    {
        return match ($gateway) {
            PaymentGateway::PayPal => $this->container->make(PayPalRefunds::class),
            PaymentGateway::Btcpay => $this->container->make(BtcPayRefunds::class),
            default => null,
        };
    }
}
