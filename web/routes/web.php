<?php

use App\Forwarding\WebHost;
use App\Guides\Guides;
use App\Http\Controllers\AbuseReportController;
use App\Http\Controllers\AccountApiController;
use App\Http\Controllers\AccountBillingController;
use App\Http\Controllers\AccountBulkController;
use App\Http\Controllers\AccountCreditController;
use App\Http\Controllers\AccountDnsController;
use App\Http\Controllers\AccountDnsHistoryController;
use App\Http\Controllers\AccountDnsTemplateController;
use App\Http\Controllers\AccountDomainConnectController;
use App\Http\Controllers\AccountDomainController;
use App\Http\Controllers\AccountEmailController;
use App\Http\Controllers\AccountHolderChangeController;
use App\Http\Controllers\AccountHolderController;
use App\Http\Controllers\AccountInviteController;
use App\Http\Controllers\AccountInvoiceController;
use App\Http\Controllers\AccountMoveController;
use App\Http\Controllers\AccountNameWatchController;
use App\Http\Controllers\AccountOrderController;
use App\Http\Controllers\AccountOverviewController;
use App\Http\Controllers\AccountPrivacyController;
use App\Http\Controllers\AccountProfileController;
use App\Http\Controllers\AccountSecurityController;
use App\Http\Controllers\AccountSupportController;
use App\Http\Controllers\AccountTeamController;
use App\Http\Controllers\AccountWebController;
use App\Http\Controllers\AccountWebhookController;
use App\Http\Controllers\BtcPayController;
use App\Http\Controllers\DemoController;
use App\Http\Controllers\DeveloperController;
use App\Http\Controllers\ForSaleController;
use App\Http\Controllers\ForwardedMailController;
use App\Http\Controllers\GuideController;
use App\Http\Controllers\HolderLinkController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\NoticeController;
use App\Http\Controllers\PayPalController;
use App\Http\Controllers\PricesController;
use App\Http\Controllers\SecurityLinkController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\StorefrontController;
use App\Http\Controllers\SupportController;
use App\Http\Controllers\ToolController;
use App\Http\Controllers\WithdrawalController;
use App\Http\Middleware\EnsureCustomer;
use App\Http\Middleware\OnlyInDemo;
use App\Http\Middleware\SetLocaleFromUrl;
use App\Http\Middleware\SignInKeepingLink;
use App\Support\Localization\Locales;
use App\Tools\Tool;
use Illuminate\Support\Facades\Route;

// `throttle:10,1` is ten times a minute, counted for each person (or address) and each route by itself
// (App\Http\Middleware\ThrottleEachRoute).

// Public pages carry the language in the URL (/en, /fi, /sv); `/` redirects to the visitor's language (P12).
Route::get('/', [LocaleController::class, 'root'])->name('root');

Route::get('/language/{locale}', [LocaleController::class, 'switch'])
    ->where('locale', Locales::routePattern())
    ->name('locale.switch');

// A customer's link for bringing others (P71). It leads to the front page, which says what there is to get.
Route::get('/r/{code}', InvitationController::class)->where('code', '[A-Za-z0-9]{4,12}')->middleware('throttle:30,1')->name('invitation');

// For search engines (P70).
Route::get('/sitemap.xml', [SitemapController::class, 'sitemap'])->withoutMiddleware('web')->name('sitemap');
Route::get('/robots.txt', [SitemapController::class, 'robots'])->withoutMiddleware('web')->name('robots');

// Storefront (P14).
Route::prefix('{locale}')
    ->where(['locale' => Locales::routePattern()])
    ->middleware(SetLocaleFromUrl::class)
    ->group(function () {
        Route::get('/', [StorefrontController::class, 'home'])->name('home');
        Route::view('/cart', 'storefront.cart')->name('cart');
        Route::view('/checkout', 'storefront.checkout')->middleware(['auth', 'verified', EnsureCustomer::class])->name('checkout');

        // The legal texts (P50, App\Legal\LegalDocuments), and how to reach us and complain.
        Route::view('/terms', 'storefront.legal', ['document' => 'terms'])->name('legal.terms');
        Route::view('/refunds', 'storefront.legal', ['document' => 'refunds'])->name('legal.refunds');
        Route::view('/privacy', 'storefront.legal', ['document' => 'privacy'])->name('legal.privacy');
        Route::view('/cookies', 'storefront.legal', ['document' => 'cookies'])->name('legal.cookies');
        Route::view('/abuse-policy', 'storefront.legal', ['document' => 'abuse-policy'])->name('legal.abuse');
        Route::view('/contact', 'storefront.contact')->name('legal.contact');

        // What there is to try in a demo, and the emails it would have sent (P76).
        Route::middleware(OnlyInDemo::class)->group(function () {
            Route::get('/demo', [DemoController::class, 'about'])->name('demo');
            Route::get('/demo/emails', [DemoController::class, 'emails'])->name('demo.emails');
            Route::get('/demo/emails/{demoEmail}', [DemoController::class, 'email'])->whereNumber('demoEmail')->name('demo.email');
        });

        // A notice to customers (P56), which the email about it links to.
        Route::get('/notices/{notice}', NoticeController::class)->whereUuid('notice')->name('notices.show');

        // The withdrawal function (P50): no sign-in needed, and linked from every page.
        Route::get('/withdraw', [WithdrawalController::class, 'create'])->name('withdraw');
        Route::post('/withdraw', [WithdrawalController::class, 'store'])->middleware('throttle:20,60')->name('withdraw.store');

        // Prices with renewal and restore fees and the reminders (ICANN ERRP), and the rules registrars publish (P53).
        Route::get('/prices', [PricesController::class, 'show'])->name('prices');
        Route::get('/domain-rules', [StorefrontController::class, 'domainRules'])->name('domain-rules');

        // Guides, and a page for every ending with its prices (P70).
        Route::get('/guides', [GuideController::class, 'index'])->name('guides');
        Route::get('/guides/{guide}', [GuideController::class, 'show'])->whereIn('guide', Guides::GENERAL)->name('guides.show');
        Route::get('/domains/{ending}', [GuideController::class, 'ending'])->name('domains.ending');

        // The free tools (P70). Each counts its look-ups itself (App\Tools\LookupLimits), because opening the page costs nobody.
        Route::get('/tools', [ToolController::class, 'index'])->name('tools');

        foreach (Tool::cases() as $tool) {
            Route::get('/tools/'.$tool->value, [ToolController::class, $tool->value])->name($tool->route());
        }

        // The customer API (P74): an introduction in the reader's language, and its description in English.
        Route::get('/developers', [DeveloperController::class, 'show'])->name('developers');
        Route::get('/developers/{section}', [DeveloperController::class, 'section'])->whereIn('section', array_keys(DeveloperController::SECTIONS))->name('developers.section');

        // Reporting abuse (P48): no captcha, so a few reports an hour per address.
        Route::get('/abuse', [AbuseReportController::class, 'create'])->name('abuse.create');
        Route::post('/abuse', [AbuseReportController::class, 'store'])->middleware('throttle:5,60')->name('abuse.store');

        // Support (P58): the public form, for anyone not signed in. No captcha either, so a few an hour per address.
        Route::get('/support', [SupportController::class, 'create'])->name('support.create');
        Route::post('/support', [SupportController::class, 'store'])->middleware('throttle:5,60')->name('support.store');

        // Writing to the owner of a domain that is for sale (P61), from the page the service box shows for it.
        Route::get('/for-sale/{domain}', [ForSaleController::class, 'show'])->where('domain', '[A-Za-z0-9.-]+')->name('for-sale');
        Route::post('/for-sale/{domain}', [ForSaleController::class, 'send'])->where('domain', '[A-Za-z0-9.-]+')->middleware('throttle:5,60')->name('for-sale.send');
    });

// Back from PayPal (P32). No sign-in needed: capturing only pays the request PayPal names, and the order page itself
// asks the customer to sign in.
Route::get('/payments/paypal/return', [PayPalController::class, 'return'])->middleware('throttle:30,1')->name('payments.paypal.return');
Route::get('/payments/paypal/{paymentRequest:uuid}/cancel', [PayPalController::class, 'cancel'])->name('payments.paypal.cancel');

// Back from BTCPay (P33). The invoice is read from BTCPay, so the page needs no sign-in either.
Route::get('/payments/btcpay/{paymentRequest:uuid}/return', [BtcPayController::class, 'return'])->middleware('throttle:30,1')->name('payments.btcpay.return');

// Client area (P40). Authentication routes are registered by Fortify. These pages have no language prefix:
// ResolveLocale picks the language. Every page works in the account the customer is working in (CurrentAccount).
// Staff share the sign-in with the admin panel; EnsureCustomer shows them a page pointing there instead.
Route::middleware(['auth', 'verified', EnsureCustomer::class])->group(function () {
    Route::get('/account', [AccountOverviewController::class, 'show'])->name('account');
    Route::post('/account/switch', [AccountOverviewController::class, 'switch'])->name('account.switch');

    // Domains: every change is a queued registry operation (App\ClientArea\DomainActions).
    Route::get('/account/domains', [AccountDomainController::class, 'index'])->name('account.domains');
    Route::prefix('/account/domains/{domain:name}')->name('account.domains.')->group(function () {
        Route::get('/', [AccountDomainController::class, 'show'])->name('show');
        Route::put('/nameservers', [AccountDomainController::class, 'nameservers'])->middleware('throttle:10,1')->name('nameservers');
        Route::post('/ds', [AccountDomainController::class, 'addDs'])->middleware('throttle:10,1')->name('ds.store');
        Route::delete('/ds/{dsRecord}', [AccountDomainController::class, 'removeDs'])->middleware('throttle:10,1')->name('ds.destroy');
        Route::put('/lock', [AccountDomainController::class, 'lock'])->middleware('throttle:10,1')->name('lock');
        Route::put('/privacy', [AccountDomainController::class, 'privacy'])->middleware('throttle:10,1')->name('privacy');
        Route::post('/transfer-code', [AccountDomainController::class, 'requestTransferCode'])->middleware('throttle:5,1')->name('transfer-code');
        Route::post('/transfer-code/show', [AccountDomainController::class, 'showTransferCode'])->middleware('throttle:5,1')->name('transfer-code.show');
        Route::put('/auto-renew', [AccountDomainController::class, 'autoRenew'])->name('auto-renew');
        Route::post('/renew', [AccountDomainController::class, 'renew'])->middleware('throttle:10,1')->name('renew');
        Route::post('/restore', [AccountDomainController::class, 'restore'])->middleware('throttle:10,1')->name('restore');
        Route::post('/transfers-away/{transferAwayRequest:uuid}/deny', [AccountDomainController::class, 'denyTransferAway'])->middleware('throttle:10,1')->name('transfers-away.deny');

        // Another holder (P66), and the key the registry may want from the present one.
        Route::get('/holder', [AccountHolderChangeController::class, 'show'])->name('holder');
        Route::post('/holder/key', [AccountHolderChangeController::class, 'key'])->middleware('throttle:10,1')->name('holder.key');
        Route::post('/holder/again', [AccountHolderChangeController::class, 'askAgain'])->middleware('throttle:3,60')->name('holder.again');
        Route::post('/holder/cancel', [AccountHolderChangeController::class, 'cancel'])->middleware('throttle:10,1')->name('holder.cancel');

        // Northname DNS (P41): the zone is published by a queued job, nameservers and DS records by registry operations.
        Route::get('/dns', [AccountDnsController::class, 'show'])->name('dns');
        Route::post('/dns', [AccountDnsController::class, 'host'])->middleware('throttle:10,1')->name('dns.host');
        Route::delete('/dns', [AccountDnsController::class, 'destroyZone'])->middleware('throttle:10,1')->name('dns.destroy');
        Route::post('/dns/delegate', [AccountDnsController::class, 'delegate'])->middleware('throttle:10,1')->name('dns.delegate');
        Route::put('/dns/dnssec', [AccountDnsController::class, 'dnssec'])->middleware('throttle:10,1')->name('dns.dnssec');
        Route::post('/dns/records', [AccountDnsController::class, 'store'])->middleware('throttle:60,1')->name('dns.records.store');
        Route::get('/dns/records/{record}/edit', [AccountDnsController::class, 'edit'])->name('dns.records.edit');
        Route::put('/dns/records/{record}', [AccountDnsController::class, 'update'])->middleware('throttle:60,1')->name('dns.records.update');
        Route::delete('/dns/records/{record}', [AccountDnsController::class, 'destroy'])->middleware('throttle:60,1')->name('dns.records.destroy');

        // DNS templates (P63): the records common services need, applied in one go and undone from the DNS page.
        Route::get('/dns/templates', [AccountDnsTemplateController::class, 'index'])->name('dns.templates');
        Route::get('/dns/templates/{template}', [AccountDnsTemplateController::class, 'show'])->where('template', '[a-z0-9-]+')->name('dns.templates.show');
        Route::post('/dns/templates/{template}/preview', [AccountDnsTemplateController::class, 'preview'])->where('template', '[a-z0-9-]+')->middleware('throttle:30,1')->name('dns.templates.preview');
        Route::post('/dns/templates/{template}', [AccountDnsTemplateController::class, 'apply'])->where('template', '[a-z0-9-]+')->middleware('throttle:10,1')->name('dns.templates.apply');
        // The application belongs to the domain through its zone, which the controller checks.
        Route::post('/dns/applications/{application:uuid}/undo', [AccountDnsTemplateController::class, 'undo'])->withoutScopedBindings()->middleware('throttle:10,1')->name('dns.applications.undo');

        // DNS history (P64): every change to the zone, and undoing any of them (itself a change).
        Route::get('/dns/history', [AccountDnsHistoryController::class, 'index'])->name('dns.history');
        Route::post('/dns/history/{change:uuid}/undo', [AccountDnsHistoryController::class, 'undo'])->withoutScopedBindings()->middleware('throttle:20,1')->name('dns.history.undo');

        // Web forwarding and the page a domain without a website shows (P61), done by the service box.
        Route::get('/web', [AccountWebController::class, 'show'])->name('web');
        Route::post('/web/forwards', [AccountWebController::class, 'store'])->middleware('throttle:20,1')->name('web.forwards.store');
        Route::delete('/web/forwards/{forward}', [AccountWebController::class, 'destroy'])->middleware('throttle:20,1')->name('web.forwards.destroy');
        Route::put('/web/page', [AccountWebController::class, 'page'])->middleware('throttle:20,1')->name('web.page');
        Route::get('/web/page/{page}', [AccountWebController::class, 'preview'])->where('page', WebHost::PARKED.'|'.WebHost::SALE)->name('web.preview');

        // Email forwarding (P62), done by the service box too. The controller checks that an address is the domain's.
        Route::withoutScopedBindings()->group(function () {
            Route::get('/email', [AccountEmailController::class, 'show'])->name('email');
            Route::post('/email', [AccountEmailController::class, 'store'])->middleware('throttle:20,1')->name('email.store');
            Route::post('/email/records', [AccountEmailController::class, 'records'])->middleware('throttle:10,1')->name('email.records');
            Route::delete('/email/{alias}', [AccountEmailController::class, 'destroy'])->middleware('throttle:20,1')->name('email.destroy');
            Route::put('/email/{alias}/on', [AccountEmailController::class, 'switch'])->middleware('throttle:20,1')->name('email.switch');
            Route::post('/email/{alias}/resume', [AccountEmailController::class, 'resume'])->middleware('throttle:10,1')->name('email.resume');
            Route::post('/email/{alias}/ask/{destination:uuid}', [AccountEmailController::class, 'ask'])->middleware('throttle:10,1')->name('email.ask');
        });
    });

    // One thing for many domains, domains from other registrars, and moves between accounts here (P66).
    Route::post('/account/bulk', [AccountBulkController::class, 'store'])->middleware('throttle:30,1')->name('account.bulk.store');
    Route::get('/account/bulk/{bulkRun:uuid}', [AccountBulkController::class, 'show'])->whereUuid('bulkRun')->name('account.bulk.show');
    Route::post('/account/bulk/{bulkRun:uuid}', [AccountBulkController::class, 'start'])->whereUuid('bulkRun')->middleware('throttle:10,1')->name('account.bulk.start');
    Route::post('/account/bulk/{bulkRun:uuid}/preview', [AccountBulkController::class, 'preview'])->whereUuid('bulkRun')->middleware('throttle:20,1')->name('account.bulk.preview');
    Route::view('/account/transfer-in', 'account.transfer-in')->name('account.transfer-in');
    Route::get('/account/moves', [AccountMoveController::class, 'index'])->name('account.moves');
    Route::get('/account/moves/{domainMove:uuid}', [AccountMoveController::class, 'show'])->whereUuid('domainMove')->name('account.moves.show');
    Route::post('/account/moves/{domainMove:uuid}/cancel', [AccountMoveController::class, 'cancel'])->whereUuid('domainMove')->middleware('throttle:10,1')->name('account.moves.cancel');
    Route::post('/account/moves/{domainMove:uuid}/decline', [AccountMoveController::class, 'decline'])->whereUuid('domainMove')->middleware('throttle:10,1')->name('account.moves.decline');

    // Names somebody else has, which the account has us watch (P65).
    Route::get('/account/watched-names', [AccountNameWatchController::class, 'index'])->name('account.watched-names');
    Route::post('/account/watched-names', [AccountNameWatchController::class, 'store'])->middleware('throttle:20,1')->name('account.watched-names.store');
    Route::post('/account/watched-names/{watch}/keep', [AccountNameWatchController::class, 'keep'])->middleware('throttle:20,1')->name('account.watched-names.keep');
    Route::delete('/account/watched-names/{watch}', [AccountNameWatchController::class, 'destroy'])->middleware('throttle:20,1')->name('account.watched-names.destroy');

    Route::get('/account/orders', [AccountOrderController::class, 'index'])->name('account.orders');
    Route::get('/account/orders/{order:uuid}', [AccountOrderController::class, 'show'])->name('account.orders.show');

    // Bringing others (P71): the account's link, and what has come of it. A 404 while nothing is offered.
    Route::get('/account/invite', AccountInviteController::class)->name('account.invite');

    Route::get('/account/credit', [AccountCreditController::class, 'index'])->name('account.credit');
    Route::post('/account/credit', [AccountCreditController::class, 'store'])->middleware('throttle:10,1')->name('account.credit.store');

    // The customer's own details (Fortify saves them) and the people in the account.
    Route::get('/account/profile', [AccountProfileController::class, 'edit'])->name('account.profile');
    // Who is in an account can give its domains away, so this asks for the password first, like the security page (P51).
    Route::middleware('password.confirm')->group(function () {
        Route::get('/account/team', [AccountTeamController::class, 'index'])->name('account.team');
        Route::post('/account/team', [AccountTeamController::class, 'store'])->middleware('throttle:10,1')->name('account.team.store');
        Route::put('/account/team/{member}', [AccountTeamController::class, 'update'])->middleware('throttle:20,1')->name('account.team.update');
        Route::delete('/account/team/{member}', [AccountTeamController::class, 'destroy'])->middleware('throttle:20,1')->name('account.team.destroy');
    });

    // Invoices (P35): the list and the PDF, both only for members of the invoice's account.
    Route::get('/account/invoices', [AccountInvoiceController::class, 'index'])->name('account.invoices');
    Route::get('/account/invoices/{invoice}', [AccountInvoiceController::class, 'download'])->name('account.invoices.download');

    // Billing details (P35): the VAT ID, and the e-invoice address while that switch is on.
    Route::get('/account/billing', [AccountBillingController::class, 'edit'])->name('account.billing');
    Route::put('/account/billing', [AccountBillingController::class, 'update'])->name('account.billing.update');

    // Your data (P57): download everything Northname holds about you, or close your account.
    Route::get('/account/privacy', [AccountPrivacyController::class, 'show'])->name('account.privacy');
    Route::post('/account/privacy/export', [AccountPrivacyController::class, 'export'])->middleware('throttle:5,1')->name('account.privacy.export');
    Route::post('/account/privacy/close', [AccountPrivacyController::class, 'close'])->middleware('throttle:5,1')->name('account.privacy.close');

    // Support (P58): the account's requests and their conversations. Everyone in the account sees them.
    Route::get('/account/support', [AccountSupportController::class, 'index'])->name('account.support');
    Route::get('/account/support/new', [AccountSupportController::class, 'create'])->name('account.support.create');
    Route::post('/account/support', [AccountSupportController::class, 'store'])->middleware('throttle:10,1')->name('account.support.store');
    Route::get('/account/support/{ticket:uuid}', [AccountSupportController::class, 'show'])->whereUuid('ticket')->name('account.support.show');
    Route::post('/account/support/{ticket:uuid}/reply', [AccountSupportController::class, 'reply'])->whereUuid('ticket')->middleware('throttle:20,1')->name('account.support.reply');
    Route::post('/account/support/{ticket:uuid}/close', [AccountSupportController::class, 'close'])->whereUuid('ticket')->middleware('throttle:10,1')->name('account.support.close');

    // Holder details (P53): what the registries have, corrected and confirmed by the account's owners.
    Route::get('/account/holders', [AccountHolderController::class, 'index'])->name('account.holders');
    Route::post('/account/holders/confirm', [AccountHolderController::class, 'confirm'])->middleware('throttle:10,1')->name('account.holders.confirm');
    Route::put('/account/holders/{contact}', [AccountHolderController::class, 'update'])->middleware('throttle:10,1')->name('account.holders.update');

    // The customer API (P74): tokens for the customer's own programs, and webhooks to their server.
    Route::get('/account/api', [AccountApiController::class, 'show'])->name('account.api');
    Route::post('/account/api/tokens', [AccountApiController::class, 'store'])->middleware('throttle:10,1')->name('account.api.tokens.store');
    Route::get('/account/webhooks/{webhook:uuid}', [AccountWebhookController::class, 'show'])->whereUuid('webhook')->name('account.webhooks.show');
    Route::middleware('throttle:30,1')->group(function () {
        Route::delete('/account/api/tokens/{token}', [AccountApiController::class, 'destroy'])->whereNumber('token')->name('account.api.tokens.destroy');
        Route::post('/account/webhooks', [AccountWebhookController::class, 'store'])->name('account.webhooks.store');
        Route::prefix('/account/webhooks/{webhook:uuid}')->whereUuid('webhook')->name('account.webhooks.')->group(function () {
            Route::put('/', [AccountWebhookController::class, 'update'])->name('update');
            Route::delete('/', [AccountWebhookController::class, 'destroy'])->name('destroy');
            Route::put('/on', [AccountWebhookController::class, 'switch'])->name('switch');
            Route::post('/secret', [AccountWebhookController::class, 'renewSecret'])->name('secret');
            Route::post('/test', [AccountWebhookController::class, 'test'])->name('test');
            Route::post('/deliveries/{delivery}/resend', [AccountWebhookController::class, 'resend'])->whereUuid('delivery')->name('resend');
        });
    });

    // PayPal (P32): off to PayPal for one payment request.
    Route::get('/payments/paypal/{paymentRequest:uuid}/start', [PayPalController::class, 'start'])->middleware('throttle:20,1')->name('payments.paypal.start');

    // BTCPay (P33): off to BTCPay's checkout for one payment request.
    Route::get('/payments/btcpay/{paymentRequest:uuid}/start', [BtcPayController::class, 'start'])->middleware('throttle:20,1')->name('payments.btcpay.start');

    // The test payment of a demo (P76).
    Route::middleware(OnlyInDemo::class)->group(function () {
        Route::get('/payments/demo/{paymentRequest:uuid}', [DemoController::class, 'pay'])->name('payments.demo.show');
        Route::post('/payments/demo/{paymentRequest:uuid}', [DemoController::class, 'paid'])->name('payments.demo.pay');
    });

    // Password confirmation up front, so the two-factor forms on this page don't bounce through it.
    Route::get('/account/security', [AccountSecurityController::class, 'show'])
        ->middleware('password.confirm')
        ->name('account.security');

    // Hijack protection (P49): the account's change delay, and cancelling a change that waits for the owners.
    Route::put('/account/change-delay', [AccountSecurityController::class, 'changeDelay'])->middleware('throttle:10,1')->name('account.change-delay');
    Route::post('/account/changes/{delayedChange:uuid}/cancel', [AccountSecurityController::class, 'cancelChange'])->middleware('throttle:10,1')->name('account.changes.cancel');
});

// Domain Connect (P63): a service's link to set up its records on the customer's domain, and the customer's answer.
// SignInKeepingLink sends guests to sign in and back to the link exactly as it was: a signature covers its
// parameters in the service's order, which Laravel's own redirect would sort.
Route::middleware([SignInKeepingLink::class, 'auth', 'verified', EnsureCustomer::class, 'throttle:30,1'])
    ->prefix('/account/domain-connect/v2/domainTemplates/providers/{providerId}/services/{serviceId}')
    ->group(function () {
        Route::get('/apply', [AccountDomainConnectController::class, 'show'])->name('domain-connect.apply');
        Route::post('/apply', [AccountDomainConnectController::class, 'store'])->name('domain-connect.apply.store');
    });

// Links in security emails (P49): signed for one person, so they work without signing in. Opening one shows what it
// would do; the button on the page does it (SecurityLinkController checks the signature and answers an expired link).
Route::middleware('throttle:20,1')->group(function () {
    Route::match(['get', 'post'], '/security/transfers-away/{transferAwayRequest:uuid}/{user}', [SecurityLinkController::class, 'transferAway'])
        ->name('security.transfer-away');
    Route::match(['get', 'post'], '/security/changes/{delayedChange:uuid}/{action}/{user}', [SecurityLinkController::class, 'delayedChange'])
        ->where('action', 'confirm|cancel')
        ->name('security.delayed-change');
    Route::match(['get', 'post'], '/security/recoveries/{accountRecovery:uuid}/{user}', [SecurityLinkController::class, 'recovery'])
        ->name('security.recovery');

    // The yearly "confirm your details" email and the holder email check (P53), the same way.
    Route::match(['get', 'post'], '/details/{confirmation:uuid}', [HolderLinkController::class, 'details'])->name('details.show');
    Route::match(['get', 'post'], '/holder-email/{contact}', [HolderLinkController::class, 'email'])->name('holder-email.show');

    // The present holder of a domain enters the key the registry emailed them (P66).
    Route::match(['get', 'post'], '/holder-key/{holderChange:uuid}', [AccountHolderChangeController::class, 'present'])->whereUuid('holderChange')->name('holder-key.show');

    // Whether email may be forwarded to a mailbox (P62): its reader says yes, or no at any time later.
    Route::match(['get', 'post'], '/forwarded-mail/{destination:uuid}', [ForwardedMailController::class, 'show'])->whereUuid('destination')->name('forwarded-mail.show');

    // A support request of someone without an account (P58): the link in its emails, signed, works for a month.
    Route::match(['get', 'post'], '/support/requests/{ticket:uuid}', [SupportController::class, 'request'])->whereUuid('ticket')->name('support.request');
});
