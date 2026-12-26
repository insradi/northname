<?php

namespace App\Http\Controllers;

use App\Checkout\PaymentMethods;
use App\ClientArea\ClientAreaProblem;
use App\ClientArea\DomainActions;
use App\ClientArea\DomainRenewals;
use App\ClientArea\DomainRestores;
use App\ClientArea\NameserverInput;
use App\Dns\DnsZones;
use App\Enums\AccountRole;
use App\Enums\BulkAction;
use App\Enums\DelayedChangeStatus;
use App\Enums\DomainContactRole;
use App\Enums\DomainStatus;
use App\Enums\PaymentGateway;
use App\Enums\RegistryOperationType;
use App\Enums\TransferAwayStatus;
use App\Forwarding\WebForwards;
use App\Forwarding\WebHosts;
use App\Http\Controllers\Concerns\ReadsPromoCodes;
use App\Http\Controllers\Concerns\SendsToPayment;
use App\Http\Controllers\Concerns\UsesCurrentAccount;
use App\MailForwarding\EmailForwards;
use App\Models\DelayedChange;
use App\Models\Domain;
use App\Models\DomainDsRecord;
use App\Models\RegistryOperation;
use App\Models\Tld;
use App\Models\TransferAwayRequest;
use App\Payments\Gateways;
use App\Portfolio\BulkRuns;
use App\Portfolio\DomainFilter;
use App\Portfolio\DomainMoves;
use App\Portfolio\HolderChanges;
use App\Pricing\Quote;
use App\Promotions\PromoTexts;
use App\Registry\Data\DsData;
use App\Renewals\ExpiryDates;
use App\Security\ChangeDelay;
use App\Security\SecurityProblem;
use App\Security\TransfersAwayWatch;
use App\Whois\WhoisPrivacy;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The customer's domains (P40): the list, the page of one domain, and every change a customer makes to it. Changes
 * go through App\ClientArea (DomainActions, DomainRenewals), which queue registry operations; nothing here talks to a
 * registry. Each form reports its problems in its own error bag, so they show next to the right form.
 */
class AccountDomainController
{
    use ReadsPromoCodes, SendsToPayment, UsesCurrentAccount;

    /** The domains the list shows unless a filter says otherwise: everything not gone for good. */
    public const CURRENT = [
        DomainStatus::PendingPayment->value,
        DomainStatus::Provisioning->value,
        DomainStatus::Active->value,
        DomainStatus::TransferPending->value,
        DomainStatus::Expired->value,
        DomainStatus::Redemption->value,
    ];

    /** DNSSEC algorithms a DS record may name: the ones registries accept and resolvers validate. */
    public const DS_ALGORITHMS = [
        8 => 'RSA/SHA-256',
        10 => 'RSA/SHA-512',
        13 => 'ECDSA P-256/SHA-256',
        14 => 'ECDSA P-384/SHA-384',
        15 => 'Ed25519',
        16 => 'Ed448',
    ];

    /** Digest types, with the length of their digest in hexadecimal characters. */
    public const DS_DIGESTS = [
        2 => ['SHA-256', 64],
        4 => ['SHA-384', 96],
    ];

    public function index(Request $request): View
    {
        $account = $this->currentAccount($request);
        $user = $this->customer($request);
        $filter = DomainFilter::from($request);
        $role = $user->roleIn($account);

        $domains = $filter->query($account)
            ->with(['tld', 'healthCheck'])
            ->orderByRaw('expires_at is null')
            ->orderBy('expires_at')
            ->orderBy('name')
            ->paginate(config()->integer('northname.client_area.per_page'))
            ->withQueryString();

        return view('account.domains', [
            'account' => $account,
            'domains' => $domains,
            'filter' => $filter->status,
            'search' => $filter->search,
            'total' => $account->domains()->count(),
            // One thing for many of them (P66), as far as this member may do it. Domains that have left can't be helped.
            'actions' => $filter->status === 'gone' ? [] : array_values(array_filter(BulkAction::cases(), fn (BulkAction $action): bool => $action->allowedTo($role))),
            'most' => BulkRuns::most(),
            'canOrder' => $role?->managesMoney() === true,
            'offers' => DomainMoves::offeredTo($user)->count(),
        ]);
    }

    public function show(Request $request, Domain $domain, DomainActions $actions, DomainRenewals $renewals, DomainRestores $restores, PaymentMethods $methods): View
    {
        $account = $this->own($request, $domain);
        $user = $this->customer($request);
        $role = $user->roleIn($account);
        $tld = $this->tld($domain);
        $promo = $this->promo($request, $account, [$domain]);
        $options = $renewals->options($domain, $promo['codes']);
        $restoreQuote = $restores->quote($domain);

        $first = reset($options);

        // A code that does nothing here is said to do nothing (P71).
        foreach ($first === false ? [] : $promo['codes'] as $code) {
            if (array_all($options, fn (Quote $quote): bool => ($quote->discount?->by($code) ?? 0) === 0)) {
                $promo = ['codes' => [], 'problem' => PromoTexts::useless($code, [$renewals->line($domain, $first)], $account)] + $promo;
                $options = $renewals->options($domain);
            }
        }

        // A link in a reminder email chooses the payment method in advance (P42).
        $pay = PaymentGateway::tryFrom($request->string('pay')->toString());

        $domain->load(['nameservers', 'dsRecords']);

        $operations = $domain->registryOperations()
            ->whereNotIn('type', [
                RegistryOperationType::Check->value,
                RegistryOperationType::Info->value,
                RegistryOperationType::Sync->value,
                RegistryOperationType::TransferStatus->value,
                RegistryOperationType::TransferAwayStatus->value,
            ])
            ->latest('id')
            ->limit(10)
            ->get();

        return view('account.domain', [
            'account' => $account,
            'domain' => $domain,
            'tld' => $tld,
            'holder' => $domain->contacts()->wherePivot('role', DomainContactRole::Registrant->value)->first(),
            'canManageDomain' => $role?->managesDomains() === true,
            'canManageMoney' => $role?->managesMoney() === true,
            'isOwner' => $role === AccountRole::Owner,
            'changeable' => $domain->status === DomainStatus::Active,
            'maxNameservers' => $this->maxNameservers($tld),
            'nameserverText' => NameserverInput::format($domain),
            'nameserversPending' => $actions->pending($domain, [RegistryOperationType::SetNameservers]),
            'dsPending' => $actions->pending($domain, [RegistryOperationType::AddDs, RegistryOperationType::RemoveDs]),
            'lockPending' => $actions->pending($domain, [RegistryOperationType::SetLock, RegistryOperationType::AuthCode]),
            'transferCode' => $actions->transferCode($domain),
            'operations' => $operations,
            'transferIn' => $domain->registryOperations()->where('type', RegistryOperationType::Transfer->value)->latest('id')->first(),
            'transferChecked' => $domain->registryOperations()
                ->where('type', RegistryOperationType::TransferStatus->value)
                ->whereNotNull('finished_at')
                ->latest('id')
                ->value('finished_at'),
            'renewOptions' => $options,
            'promo' => $promo,
            // A discount the domain has on every renewal (P71).
            'keptCodes' => $domain->promoCodes()->get(),
            'renewWaiting' => $renewals->waitingOrder($domain),
            'renewPending' => $actions->pending($domain, [RegistryOperationType::Renew]),
            'renewable' => $renewals->renewable($domain),
            'paymentMethods' => $options === [] ? [] : $methods->available($account, min(array_map(fn ($quote): int => $quote->priceCents, $options))),
            'preselectedGateway' => $pay?->value,
            // Expiry and automatic renewal (P42): the calendar, a year's price and the credit that pays for it.
            'dates' => ExpiryDates::for($domain),
            // Without the code somebody has typed: an automatic renewal has only what the domain keeps (P71).
            'yearPrice' => (($promo['codes'] === [] ? $options : $renewals->options($domain))[1] ?? null)?->priceCents,
            'credit' => $account->creditBalanceCents(),
            'restorable' => $restores->restorable($domain),
            'restoreQuote' => $restoreQuote,
            'restorePending' => $actions->pending($domain, [RegistryOperationType::Restore]),
            'restoreMethods' => $restoreQuote === null ? [] : $methods->available($account, $restoreQuote->priceCents),
            'algorithms' => self::DS_ALGORITHMS,
            'digests' => self::DS_DIGESTS,
            // Hijack protection (P49): requests to move the domain away, and changes waiting for the owners.
            'transfersAway' => $domain->transferAwayRequests()
                ->whereIn('status', [TransferAwayStatus::Pending->value, TransferAwayStatus::Denying->value])
                ->latest('id')
                ->get(),
            'waitingChanges' => $domain->delayedChanges()->where('status', DelayedChangeStatus::Waiting->value)->latest('id')->get(),
            // Northname DNS (P41): the zone, if the domain has one there, and whether the registry points at it.
            'zone' => $domain->dnsZone()->first(),
            'onNorthnameDns' => DnsZones::usesNorthnameDns($domain),
            // Web forwarding and the parked page (P61): null where nothing of the kind is offered.
            'web' => WebForwards::offered() ? app(WebHosts::class)->of($domain) : null,
            // Email forwarding (P62), the same.
            'mail' => EmailForwards::offered() ? $domain->mailAliases()->with('destinations')->get() : null,
            // A new holder on the way (P66).
            'holderChange' => HolderChanges::open($domain),
            // What the public record shows about the holder (P67).
            'privacyOffered' => WhoisPrivacy::offered($tld),
            'privacyPending' => $actions->pending($domain, [RegistryOperationType::SetPrivacy]),
        ]);
    }

    public function nameservers(Request $request, Domain $domain, DomainActions $actions): RedirectResponse
    {
        $this->own($request, $domain);

        $data = $request->validateWithBag('nameservers', [
            'nameservers' => ['required', 'string', 'max:2000'],
        ], [], ['nameservers' => __('Nameservers')]);

        try {
            $nameservers = NameserverInput::parse((string) $data['nameservers'], $domain, $this->maxNameservers($this->tld($domain)));
            $result = $actions->setNameservers($domain, $this->customer($request), $nameservers);
        } catch (ClientAreaProblem|SecurityProblem $problem) {
            throw ValidationException::withMessages(['nameservers' => $problem->getMessage()])->errorBag('nameservers');
        }

        return $this->queued($domain, $result);
    }

    public function addDs(Request $request, Domain $domain, DomainActions $actions): RedirectResponse
    {
        $this->own($request, $domain);

        $data = $request->validateWithBag('ds', [
            'key_tag' => ['required', 'integer', 'between:0,65535'],
            'algorithm' => ['required', 'integer', Rule::in(array_keys(self::DS_ALGORITHMS))],
            'digest_type' => ['required', 'integer', Rule::in(array_keys(self::DS_DIGESTS))],
            'digest' => ['required', 'string', 'max:200', 'regex:/^[0-9a-fA-F\s]+$/'],
        ], [
            'digest.regex' => __('The digest is written in hexadecimal: the digits 0–9 and the letters a–f.'),
        ], [
            'key_tag' => __('Key tag'),
            'algorithm' => __('Algorithm'),
            'digest_type' => __('Digest type'),
            'digest' => __('Digest'),
        ]);

        $digest = strtolower((string) preg_replace('/\s+/', '', (string) $data['digest']));
        // Validation allows only the digest types listed in DS_DIGESTS.
        $length = (int) $data['digest_type'] === 4 ? self::DS_DIGESTS[4][1] : self::DS_DIGESTS[2][1];

        if (strlen($digest) !== $length) {
            throw ValidationException::withMessages([
                'digest' => __('A digest of this type is :count hexadecimal characters long.', ['count' => $length]),
            ])->errorBag('ds');
        }

        try {
            $operation = $actions->addDs($domain, $this->customer($request), new DsData((int) $data['key_tag'], (int) $data['algorithm'], (int) $data['digest_type'], $digest));
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['digest' => $problem->getMessage()])->errorBag('ds');
        }

        return $this->queued($domain, $operation);
    }

    public function removeDs(Request $request, Domain $domain, DomainDsRecord $dsRecord, DomainActions $actions): RedirectResponse
    {
        $this->own($request, $domain);

        try {
            $operation = $actions->removeDs($domain, $this->customer($request), $dsRecord);
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['ds' => $problem->getMessage()])->errorBag('dsRemove');
        }

        return $this->queued($domain, $operation);
    }

    public function lock(Request $request, Domain $domain, DomainActions $actions): RedirectResponse
    {
        $this->own($request, $domain);
        $data = $request->validateWithBag('lock', ['locked' => ['required', 'boolean']]);

        try {
            $result = $actions->setLock($domain, $this->customer($request), (bool) $data['locked']);
        } catch (ClientAreaProblem|SecurityProblem $problem) {
            throw ValidationException::withMessages(['locked' => $problem->getMessage()])->errorBag('lock');
        }

        return $this->queued($domain, $result);
    }

    /**
     * Hides the holder in the public record, or shows them there (P67).
     */
    public function privacy(Request $request, Domain $domain, DomainActions $actions): RedirectResponse
    {
        $this->own($request, $domain);
        $data = $request->validateWithBag('privacy', ['hidden' => ['required', 'boolean']]);

        try {
            $operation = $actions->setPrivacy($domain, $this->customer($request), (bool) $data['hidden'], $request->boolean('holder_agrees'));
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['hidden' => $problem->getMessage()])->errorBag('privacy');
        }

        return $this->queued($domain, $operation);
    }

    public function requestTransferCode(Request $request, Domain $domain, DomainActions $actions): RedirectResponse
    {
        $this->own($request, $domain);

        try {
            $result = $actions->requestTransferCode($domain, $this->customer($request));
        } catch (ClientAreaProblem|SecurityProblem $problem) {
            throw ValidationException::withMessages(['request' => $problem->getMessage()])->errorBag('transferCode');
        }

        return redirect()->route('account.domains.show', $domain)->with('status', $result instanceof DelayedChange
            ? ChangeDelay::heldMessage($result)
            : __('We asked the registry for a transfer code. This page says when it has arrived.'));
    }

    /**
     * Denies a request to move the domain to another registrar (P49), like the link in the alert does.
     */
    public function denyTransferAway(Request $request, Domain $domain, TransferAwayRequest $transferAwayRequest, TransfersAwayWatch $watch): RedirectResponse
    {
        $this->own($request, $domain);
        abort_unless($transferAwayRequest->domain_id === $domain->id, 404);

        try {
            $watch->deny($transferAwayRequest, $this->customer($request));
        } catch (SecurityProblem $problem) {
            throw ValidationException::withMessages(['deny' => $problem->getMessage()])->errorBag('transferAway');
        }

        return redirect()->route('account.domains.show', $domain)
            ->with('status', __('We asked the registry to deny the transfer, and the domain is being locked again.'));
    }

    /**
     * The transfer code, shown once on a page of its own after the customer confirms who they are. It is never put in
     * the session or a redirect, and the page is not cached.
     */
    public function showTransferCode(Request $request, Domain $domain, DomainActions $actions): Response
    {
        $this->own($request, $domain);

        $data = $request->validateWithBag('transferCode', [
            'password' => ['required', 'string'],
            'code' => ['nullable', 'string', 'max:20'],
        ], [], ['password' => __('Password'), 'code' => __('Authenticator code')]);

        try {
            $code = $actions->revealTransferCode($domain, $this->customer($request), (string) $data['password'], isset($data['code']) ? (string) $data['code'] : null, $request->ip());
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['password' => $problem->getMessage()])->errorBag('transferCode');
        }

        return response()
            ->view('account.domain-transfer-code', [
                'domain' => $domain,
                'tld' => $this->tld($domain),
                'code' => $code,
            ])
            ->header('Cache-Control', 'no-store, private');
    }

    public function autoRenew(Request $request, Domain $domain, DomainActions $actions): RedirectResponse
    {
        $this->own($request, $domain);
        $data = $request->validateWithBag('autoRenew', ['auto_renew' => ['required', 'boolean']]);
        $on = (bool) $data['auto_renew'];

        try {
            $actions->setAutoRenew($domain, $this->customer($request), $on);
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['auto_renew' => $problem->getMessage()])->errorBag('autoRenew');
        }

        return redirect()->route('account.domains.show', $domain)
            ->with('status', $on ? __('Automatic renewal is on.') : __('Automatic renewal is off.'));
    }

    public function renew(Request $request, Domain $domain, DomainRenewals $renewals, Gateways $gateways): RedirectResponse
    {
        $account = $this->own($request, $domain);
        // Nothing to choose when a promo code leaves nothing to pay (P71).
        $free = $request->filled('code') || array_all($renewals->options($domain), fn (Quote $quote): bool => $quote->priceCents === 0);

        $data = $request->validateWithBag('renew', [
            'years' => ['required', 'integer', 'between:1,10'],
            'gateway' => [$free ? 'nullable' : 'required', 'string', Rule::enum(PaymentGateway::class)],
            'start_now' => ['accepted'],
        ], self::orderMessages(), ['years' => __('Period'), 'gateway' => __('Pay with')]);

        try {
            $promo = $this->promo($request, $account, [$domain]);

            if ($promo['problem'] !== null) {
                throw new ClientAreaProblem($promo['problem']);
            }

            $order = $renewals->start($domain, $this->customer($request), (int) $data['years'], PaymentGateway::tryFrom((string) ($data['gateway'] ?? '')), $request->ip(), $promo['codes']);
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['years' => $problem->getMessage()])->errorBag('renew');
        }

        return $this->toPayment($order, $gateways);
    }

    /**
     * Brings a domain back from redemption (P42): the registry's restore fee and a year's renewal, paid like any order.
     */
    public function restore(Request $request, Domain $domain, DomainRestores $restores, Gateways $gateways): RedirectResponse
    {
        $this->own($request, $domain);

        $data = $request->validateWithBag('restore', [
            'gateway' => ['required', 'string', Rule::enum(PaymentGateway::class)],
            'start_now' => ['accepted'],
        ], self::orderMessages(), ['gateway' => __('Pay with')]);

        try {
            $order = $restores->start($domain, $this->customer($request), PaymentGateway::from((string) $data['gateway']), $request->ip());
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['gateway' => $problem->getMessage()])->errorBag('restore');
        }

        return $this->toPayment($order, $gateways);
    }

    private function tld(Domain $domain): Tld
    {
        return $domain->tld()->firstOrFail();
    }

    private function maxNameservers(Tld $tld): int
    {
        return NameserverInput::most($tld);
    }

    /**
     * On its way to the registry, or held for the owners by the account's change delay (P49).
     */
    private function queued(Domain $domain, RegistryOperation|DelayedChange $result): RedirectResponse
    {
        return redirect()->route('account.domains.show', $domain)->with('status', $result instanceof DelayedChange
            ? ChangeDelay::heldMessage($result)
            : __('Your change is on its way to the registry. This page shows it as done once the registry has made it.'));
    }
}
