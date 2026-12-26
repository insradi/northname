<?php

namespace App\Providers;

use App\Api\ApiCall;
use App\Api\Webhooks\CurlTransport;
use App\Api\Webhooks\WebhookTransport;
use App\Billing\Contracts\IssuesInvoices;
use App\Billing\Contracts\RefundsFailedOrderItems;
use App\Billing\CreditRefunds;
use App\Billing\Invoices\InvoiceIssuer;
use App\Dns\Bunny\BunnyDnsProvider;
use App\Dns\DnsProviders;
use App\Dns\DomainConnect\SystemTxtLookup;
use App\Dns\DomainConnect\TxtLookup;
use App\Dns\PowerDns\PowerDnsProvider;
use App\Dns\Templates\TemplateLibrary;
use App\Enums\PaymentGateway;
use App\Enums\RegistryBackend as BackendName;
use App\Health\Dns\DigLookup;
use App\Health\Dns\DnsLookup;
use App\Health\Tls\StreamTlsProbe;
use App\Health\Tls\TlsProbe;
use App\Listeners\MergeGuestCart;
use App\Mail\RecordMailContext;
use App\Models\ApiToken;
use App\Models\RegistryOperation;
use App\Monitoring\ScheduledRuns;
use App\Node\Sleeper;
use App\Node\UsleepSleeper;
use App\Observers\RegistryOperationObserver;
use App\Observers\WebhookObserver;
use App\Payments\Gateways;
use App\Payments\Gateways\AccountCreditGateway;
use App\Payments\Gateways\BankTransferGateway;
use App\Payments\Gateways\BtcPayGateway;
use App\Payments\Gateways\PayPalGateway;
use App\Pricing\PriceQuoter;
use App\Pricing\RulePriceQuoter;
use App\Registry\Ax\AxManualBackend;
use App\Registry\Ax\AxWhoisTransport;
use App\Registry\Ax\SocketAxWhois;
use App\Registry\BackendManager;
use App\Registry\Dynadot\DynadotBackend;
use App\Registry\Node\FiEppBackend;
use App\Registry\Ovh\OvhBackend;
use App\Registry\Pipeline\CurrentOperation;
use App\Support\Brand;
use App\Support\Localization\BrandTranslator;
use App\Support\Localization\LocaleFormat;
use Illuminate\Auth\Events\Login;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Contracts\Container\Container;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Translation\Translator;
use Laravel\Sanctum\Sanctum;
use LogicException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The shop's name is written in one place (P75). Packages (Fortify, the mail layout) read it as app.name.
        config(['app.name' => Brand::name()]);
        $this->app->extend('translator', fn (Translator $translator): Translator => BrandTranslator::from($translator));

        // Registry adapters register themselves with BackendManager::extend() (P21 Dynadot, P23 .ax, P24 .fi via node).
        $this->app->singleton(BackendManager::class);

        // DNS providers for Northname DNS (P41): PowerDNS, and the Bunny DNS stub.
        $this->app->singleton(DnsProviders::class);

        // DNS templates (P63): the built-in files are read once; Domain Connect keys come from public DNS.
        $this->app->singleton(TemplateLibrary::class);
        $this->app->bind(TxtLookup::class, SystemTxtLookup::class);

        // The domain health check (P64) asks the real DNS with dig and delv, and looks at certificates itself.
        $this->app->bind(DnsLookup::class, DigLookup::class);
        $this->app->bind(TlsProbe::class, StreamTlsProbe::class);

        // A paid item that can't be delivered goes back as account credit (P31); a paid order gets an invoice and a
        // refund to the original method a credit note (P35).
        $this->app->bind(RefundsFailedOrderItems::class, CreditRefunds::class);
        $this->app->bind(IssuesInvoices::class, InvoiceIssuer::class);

        // Payment adapters register themselves with Gateways::extend() (P31 bank transfer and credit, P32–P34 others).
        $this->app->singleton(Gateways::class);

        // The operation a job is running, so the .ax queue can attach its manual task to it (P23).
        $this->app->singleton(CurrentOperation::class);

        $this->app->bind(AxWhoisTransport::class, SocketAxWhois::class);

        $this->app->bind(Sleeper::class, UsleepSleeper::class);

        $this->app->bind(PriceQuoter::class, RulePriceQuoter::class);

        // The call a controller of the customer API answers (P74), as the middleware has checked it.
        $this->app->bind(ApiCall::class, fn (): ApiCall => ApiCall::current() ?? throw new LogicException('This isn’t a call to the customer API.'));
        $this->app->bind(WebhookTransport::class, fn (): CurlTransport => new CurlTransport);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(Login::class, MergeGuestCart::class);
        Sanctum::usePersonalAccessTokenModel(ApiToken::class);

        // Emails are made from Markdown, and most name somebody: a name must not become a link (P66). What we mean as Markdown
        // is an HtmlString.
        Markdown::withSecuredEncoding();

        // Links carry the shop's own address, whatever name a request came in under (P51). Otherwise somebody could ask for a
        // customer's new password under a name of their own, and the link in that email would lead there.
        URL::forceRootUrl(config()->string('app.url'));
        URL::forceScheme(str_starts_with(config()->string('app.url'), 'https://') ? 'https' : 'http');

        // The mail log (P44) wants each email's notification and language, which only Laravel knows.
        Event::listen(MessageSending::class, RecordMailContext::class);

        // How scheduled commands end, for monitoring (P56).
        Event::listen(ScheduledTaskFinished::class, ScheduledRuns::finished(...));
        Event::listen(ScheduledTaskFailed::class, ScheduledRuns::failed(...));

        // Locale-aware output in views (P12).
        $format = '\\'.LocaleFormat::class;
        Blade::directive('money', fn (string $expression): string => "<?php echo e({$format}::money({$expression})); ?>");
        Blade::directive('date', fn (string $expression): string => "<?php echo e({$format}::date({$expression})); ?>");
        Blade::directive('dateTime', fn (string $expression): string => "<?php echo e({$format}::dateTime({$expression})); ?>");
        Blade::directive('domain', fn (string $expression): string => "<?php echo e({$format}::domain({$expression})); ?>");

        // An operation that ends elsewhere (staff cancel it) must not leave manual work in the .ax queue.
        RegistryOperation::observe(RegistryOperationObserver::class);

        // What customers' webhooks hear about (P74) is noticed at the records themselves.
        foreach (WebhookObserver::MODELS as $model) {
            $model::observe(WebhookObserver::class);
        }

        $backends = $this->app->make(BackendManager::class);
        $backends->extend(BackendName::FiEpp, fn (Container $app): FiEppBackend => $app->make(FiEppBackend::class));
        $backends->extend(BackendName::Dynadot, fn (Container $app): DynadotBackend => $app->make(DynadotBackend::class));
        $backends->extend(BackendName::AxManual, fn (Container $app): AxManualBackend => $app->make(AxManualBackend::class));
        $backends->extend(BackendName::Ovh, fn (Container $app): OvhBackend => $app->make(OvhBackend::class));

        $dns = $this->app->make(DnsProviders::class);
        $dns->extend('powerdns', fn (Container $app): PowerDnsProvider => $app->make(PowerDnsProvider::class));
        $dns->extend('bunny', fn (Container $app): BunnyDnsProvider => $app->make(BunnyDnsProvider::class));

        $gateways = $this->app->make(Gateways::class);
        $gateways->extend(PaymentGateway::BankTransfer, fn (Container $app): BankTransferGateway => $app->make(BankTransferGateway::class));
        $gateways->extend(PaymentGateway::AccountCredit, fn (Container $app): AccountCreditGateway => $app->make(AccountCreditGateway::class));
        $gateways->extend(PaymentGateway::PayPal, fn (Container $app): PayPalGateway => $app->make(PayPalGateway::class));
        $gateways->extend(PaymentGateway::Btcpay, fn (Container $app): BtcPayGateway => $app->make(BtcPayGateway::class));
    }
}
