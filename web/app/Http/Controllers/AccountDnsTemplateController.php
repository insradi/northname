<?php

namespace App\Http\Controllers;

use App\ClientArea\ClientAreaProblem;
use App\Dns\DnsZones;
use App\Dns\Templates\Template;
use App\Dns\Templates\TemplateApplier;
use App\Dns\Templates\TemplateLibrary;
use App\Dns\Templates\TemplatePlan;
use App\Dns\Templates\TemplatePlanner;
use App\Dns\Templates\TemplateProblem;
use App\Dns\Templates\TemplateTexts;
use App\Enums\DnsTemplateCategory;
use App\Enums\DnsZoneStatus;
use App\Enums\DomainStatus;
use App\Http\Controllers\Concerns\UsesCurrentAccount;
use App\Models\DnsTemplateApplication;
use App\Models\DnsZone;
use App\Models\Domain;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The built-in DNS templates in the client area (P63): pick a service, fill in what it gave you, see exactly what
 * changes, apply it, and undo it from the DNS page. A domain whose DNS is hosted elsewhere gets the same page, and the
 * records to copy to its DNS host instead of an apply button.
 */
class AccountDnsTemplateController
{
    use UsesCurrentAccount;

    public function index(Request $request, Domain $domain, TemplateLibrary $library): View
    {
        $this->own($request, $domain);

        $categories = [];

        foreach (DnsTemplateCategory::cases() as $category) {
            $templates = $library->inCategory($category);

            if ($templates !== []) {
                $categories[] = ['category' => $category, 'label' => TemplateTexts::category($category), 'templates' => $templates];
            }
        }

        return view('account.dns-templates', [
            'domain' => $domain,
            'zone' => $this->hostedZone($domain),
            'categories' => $categories,
        ]);
    }

    public function show(Request $request, Domain $domain, string $template, TemplateLibrary $library): View
    {
        $this->own($request, $domain);

        return $this->page($request, $domain, $this->template($library, $template));
    }

    /**
     * What the template would change, shown under the form. Nothing is saved.
     */
    public function preview(Request $request, Domain $domain, string $template, TemplateLibrary $library, TemplatePlanner $planner, TemplateApplier $applier): View
    {
        $this->own($request, $domain);
        $found = $this->template($library, $template);
        [$host, $values] = $this->input($request, $found);
        $zone = $this->hostedZone($domain);

        try {
            $plan = $zone === null
                ? $planner->plan($found, $domain->name, [], $host, $values)
                : $applier->plan($zone, $found, $host, $values);
        } catch (ClientAreaProblem $problem) {
            throw $this->invalid($problem);
        }

        return $this->page($request, $domain, $found, $plan, ['host' => $host, 'values' => $values]);
    }

    public function apply(Request $request, Domain $domain, string $template, TemplateLibrary $library, TemplateApplier $applier): RedirectResponse
    {
        $this->own($request, $domain);
        $found = $this->template($library, $template);
        $zone = $this->hostedZone($domain);

        abort_unless($zone instanceof DnsZone, 404);

        [$host, $values] = $this->input($request, $found);
        $shown = $request->input('fingerprint');

        try {
            $applier->apply($zone, $this->customer($request), $found, $host, $values, null, is_string($shown) ? $shown : '');
        } catch (ClientAreaProblem $problem) {
            throw $this->invalid($problem);
        }

        return redirect()->route('account.domains.dns', $domain)->with('status', __(':service is set up. The nameservers publish the records within a minute or two, and you can undo it on this page.', [
            'service' => $found->serviceName,
        ]));
    }

    public function undo(Request $request, Domain $domain, DnsTemplateApplication $application, TemplateApplier $applier): RedirectResponse
    {
        $this->own($request, $domain);
        $zone = $domain->dnsZone()->first();

        // Another zone's application is not found at all, like another account's domain.
        abort_unless($zone instanceof DnsZone && $application->getAttribute('dns_zone_id') === $zone->id, 404);

        try {
            $applier->undo($application, $this->customer($request));
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['undo' => $problem->getMessage()])->errorBag('dnsUndo');
        }

        return redirect()->route('account.domains.dns', $domain)->with('status', __('Undone: the records :service added are gone, and the ones it replaced are back.', [
            'service' => (string) $application->getAttribute('service_name'),
        ]));
    }

    /**
     * @param  array{host: string, values: array<string, string>}|null  $input  What was sent, for the form after a preview
     */
    private function page(Request $request, Domain $domain, Template $template, ?TemplatePlan $plan = null, ?array $input = null): View
    {
        $account = $this->own($request, $domain);
        $zone = $this->hostedZone($domain);

        return view('account.dns-template', [
            'domain' => $domain,
            'template' => $template,
            'zone' => $zone,
            'onNorthnameDns' => DnsZones::usesNorthnameDns($domain),
            'canApply' => $zone !== null
                && $this->customer($request)->roleIn($account)?->managesDomains() === true
                && $domain->status === DomainStatus::Active,
            'plan' => $plan,
            'input' => $input ?? ['host' => '', 'values' => []],
        ]);
    }

    /**
     * The host and the variables as sent; only the template's own variables are taken.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private function input(Request $request, Template $template): array
    {
        $data = $request->validateWithBag('dnsTemplate', [
            'host' => ['nullable', 'string', 'max:253'],
            'values' => ['nullable', 'array'],
            'values.*' => ['nullable', 'string', 'max:5000'],
        ]);

        $sent = is_array($data['values'] ?? null) ? $data['values'] : [];
        $values = [];

        foreach (array_keys($template->variables) as $name) {
            if (is_string($sent[$name] ?? null)) {
                $values[$name] = $sent[$name];
            }
        }

        return [is_string($data['host'] ?? null) ? $data['host'] : '', $values];
    }

    /**
     * The problem next to the field it is about: the name, one of the variables, or the template as a whole.
     */
    private function invalid(ClientAreaProblem $problem): ValidationException
    {
        $field = 'template';

        if ($problem instanceof TemplateProblem && $problem->field !== null) {
            $field = $problem->field === 'host' ? 'host' : 'values.'.$problem->field;
        }

        return ValidationException::withMessages([$field => $problem->getMessage()])->errorBag('dnsTemplate');
    }

    private function template(TemplateLibrary $library, string $serviceId): Template
    {
        $template = $library->find($serviceId);

        abort_unless($template instanceof Template, 404);

        return $template;
    }

    private function hostedZone(Domain $domain): ?DnsZone
    {
        $zone = $domain->dnsZone()->where('status', DnsZoneStatus::Active->value)->first();

        return $zone instanceof DnsZone ? $zone : null;
    }
}
