<?php

namespace App\Http\Controllers;

use App\ClientArea\ClientAreaProblem;
use App\Dns\DnsZones;
use App\Dns\DomainConnect\DomainConnectProblem;
use App\Dns\DomainConnect\SyncRequests;
use App\Dns\Templates\TemplateApplier;
use App\Http\Controllers\Concerns\UsesCurrentAccount;
use App\Http\Middleware\SecurityHeaders;
use App\Support\Audit;
use App\Support\Localization\LocaleFormat;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Domain Connect's consent page (P63, the synchronous flow): a service sends the customer here to set up its records
 * on their domain. The link is checked first (SyncRequests), then the customer sees exactly what changes and agrees
 * or says no; either way they go back to the service when its link says where. The form posts to the same address,
 * so the link, signature included, is checked again when they agree.
 */
class AccountDomainConnectController
{
    use UsesCurrentAccount;

    public function show(Request $request, string $providerId, string $serviceId, SyncRequests $requests, TemplateApplier $applier): View
    {
        $user = $this->customer($request);

        try {
            $sync = $requests->parse($request, $user, $providerId, $serviceId);
        } catch (DomainConnectProblem $problem) {
            return $this->problem($problem->getMessage(), $problem->returnUrl);
        }

        $this->own($request, $sync->domain);

        try {
            $plan = $applier->plan($sync->zone, $sync->template, $sync->host, $sync->values, $sync->groups);
        } catch (ClientAreaProblem $problem) {
            return $this->problem(
                __(':service asks for changes that can’t be made in the zone of :domain, so nothing was changed.', [
                    'service' => $sync->template->serviceName,
                    'domain' => LocaleFormat::domain($sync->domain->name),
                ]).' '.$problem->getMessage(),
                $sync->errorUrl('invalid_request', 'template_not_applicable'),
            );
        }

        // Either answer leads back to the service.
        SecurityHeaders::allow('form-action', SecurityHeaders::ANYWHERE);

        return view('account.domain-connect', [
            'sync' => $sync,
            'plan' => $plan,
            'onNorthnameDns' => DnsZones::usesNorthnameDns($sync->domain),
            'action' => self::link($request),
        ]);
    }

    public function store(Request $request, string $providerId, string $serviceId, SyncRequests $requests, TemplateApplier $applier): View|RedirectResponse
    {
        $user = $this->customer($request);

        try {
            $sync = $requests->parse($request, $user, $providerId, $serviceId);
        } catch (DomainConnectProblem $problem) {
            return $this->problem($problem->getMessage(), $problem->returnUrl);
        }

        $this->own($request, $sync->domain);
        $words = ['service' => $sync->template->serviceName, 'domain' => LocaleFormat::domain($sync->domain->name)];

        if ($request->input('decision') !== 'apply') {
            Audit::record('dns.domain_connect_declined', $user, ['domain' => $sync->domain->name, 'template' => $sync->template->key()], $sync->domain->account_id);
            $url = $sync->errorUrl('access_denied', 'user_cancel');

            return $url === null
                ? redirect()->route('account.domains.dns', $sync->domain)->with('status', __('Nothing was changed.'))
                : redirect()->away($url);
        }

        try {
            // Already there (the customer came back to the same link): nothing to apply, and the service is told so.
            if (! $applier->plan($sync->zone, $sync->template, $sync->host, $sync->values, $sync->groups)->isEmpty()) {
                $shown = $request->input('fingerprint');
                $applier->apply($sync->zone, $user, $sync->template, $sync->host, $sync->values, $sync->groups, is_string($shown) ? $shown : '');
            }
        } catch (ClientAreaProblem $problem) {
            return redirect()->to(self::link($request))->withErrors(['apply' => $problem->getMessage()], 'domainConnect');
        }

        $url = $sync->doneUrl();

        return $url === null
            ? redirect()->route('account.domains.dns', $sync->domain)->with('status', __(':service is set up on :domain. If this page opened in a window of its own, you can close it.', $words))
            : redirect()->away($url);
    }

    private function problem(string $message, ?string $returnUrl): View
    {
        return view('account.domain-connect-problem', ['message' => $message, 'returnUrl' => $returnUrl]);
    }

    /**
     * This page's address exactly as the service built it: a signature covers the parameters in their own order,
     * which Laravel's URL helpers would sort.
     */
    private static function link(Request $request): string
    {
        $query = $request->server('QUERY_STRING');

        return $request->url().(is_string($query) && $query !== '' ? '?'.$query : '');
    }
}
