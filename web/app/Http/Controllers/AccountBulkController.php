<?php

namespace App\Http\Controllers;

use App\Checkout\PaymentMethods;
use App\ClientArea\ClientAreaProblem;
use App\ClientArea\DomainRenewals;
use App\ClientArea\NameserverInput;
use App\Dns\Templates\Template;
use App\Dns\Templates\TemplateLibrary;
use App\Dns\Templates\TemplateProblem;
use App\Dns\Templates\TemplateTexts;
use App\Enums\BulkAction;
use App\Enums\BulkRunStatus;
use App\Enums\DnsTemplateCategory;
use App\Enums\DomainMoveStatus;
use App\Enums\PaymentGateway;
use App\Enums\PriceAction;
use App\Http\Controllers\Concerns\ReadsPromoCodes;
use App\Http\Controllers\Concerns\SendsToPayment;
use App\Http\Controllers\Concerns\UsesCurrentAccount;
use App\Models\Account;
use App\Models\BulkRun;
use App\Models\BulkRunItem;
use App\Models\Domain;
use App\Models\TldCost;
use App\Payments\Gateways;
use App\Portfolio\BulkRuns;
use App\Portfolio\BulkTexts;
use App\Portfolio\DomainFilter;
use App\Portfolio\DomainMoves;
use App\Pricing\Quote;
use App\Promotions\PricedLine;
use App\Promotions\PromoTexts;
use App\Security\SecurityProblem;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * One thing for many domains (P66): choosing them in the list, saying what is to be done, and seeing how far it has come.
 * One address serves all three, so a page left open and come back to shows where things stand.
 */
class AccountBulkController
{
    use ReadsPromoCodes, SendsToPayment, UsesCurrentAccount;

    /**
     * The domains ticked in the list, or all that the list shows.
     */
    public function store(Request $request, BulkRuns $runs): RedirectResponse
    {
        $account = $this->currentAccount($request);
        $data = $request->validateWithBag('bulk', [
            'action' => ['required', Rule::enum(BulkAction::class)],
            'domains' => ['nullable', 'array', 'max:'.BulkRuns::most()],
            'domains.*' => ['string', 'max:253'],
            'everything' => ['nullable', 'boolean'],
        ], [
            'action.required' => __('Say what is to be done with them.'),
            'domains.max' => __('Choose at most :count domains at a time.', ['count' => BulkRuns::most()]),
        ]);

        $chosen = $request->boolean('everything')
            ? DomainFilter::from($request)->query($account)
            : $account->domains()->whereIn('name', array_values($data['domains'] ?? []));

        try {
            $run = $runs->choose($account, $this->customer($request), BulkAction::from((string) $data['action']), $chosen->orderBy('name')->limit(BulkRuns::most() + 1)->get());
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['domains' => $problem->getMessage()])->errorBag('bulk');
        }

        return redirect()->route('account.bulk.show', $run);
    }

    public function show(Request $request, BulkRun $bulkRun, DomainRenewals $renewals, PaymentMethods $methods, TemplateLibrary $library, DomainMoves $moves): View
    {
        $account = $this->mine($request, $bulkRun);

        if ($bulkRun->status !== BulkRunStatus::Draft) {
            return view('account.bulk-progress', ['run' => $bulkRun, 'title' => BulkTexts::title($bulkRun->action, $bulkRun->items()->count())]);
        }

        return $this->form($request, $bulkRun, match ($bulkRun->action) {
            BulkAction::Renew => $this->renewal($request, $bulkRun, $account, $renewals, $methods),
            BulkAction::Template => $this->services($request, $library),
            BulkAction::Move => $this->giving($bulkRun, $moves),
            default => [],
        });
    }

    public function start(Request $request, BulkRun $bulkRun, BulkRuns $runs, DomainRenewals $renewals, DomainMoves $moves, Gateways $gateways): RedirectResponse
    {
        $account = $this->mine($request, $bulkRun);
        $user = $this->customer($request);

        // Sent twice, or a page left open: show how it is going instead.
        if ($bulkRun->status !== BulkRunStatus::Draft) {
            return redirect()->route('account.bulk.show', $bulkRun);
        }

        $field = 'run';

        try {
            switch ($bulkRun->action) {
                case BulkAction::Renew:
                    $field = 'years';
                    $data = $request->validateWithBag('bulk', [
                        'years' => ['required', 'integer', 'between:1,10'],
                        'total' => ['required', 'integer', 'min:0'],
                        // Nothing to choose when a promo code leaves nothing to pay (P71).
                        'gateway' => [$request->input('total') === '0' ? 'nullable' : 'required', 'string', Rule::enum(PaymentGateway::class)],
                        'start_now' => ['accepted'],
                    ], self::orderMessages(), ['years' => __('Period'), 'gateway' => __('Pay with')]);
                    $domains = self::domains($bulkRun);
                    $promo = $this->promo($request, $account, $domains);

                    if ($promo['problem'] !== null) {
                        throw new ClientAreaProblem($promo['problem']);
                    }

                    $order = $renewals->startMany($account, $user, $domains, (int) $data['years'], PaymentGateway::tryFrom((string) ($data['gateway'] ?? '')), (int) $data['total'], $request->ip(), $promo['codes']);
                    $runs->finish($bulkRun, ['order' => $order->uuid]);

                    return $this->toPayment($order, $gateways);

                case BulkAction::Move:
                    $field = 'email';
                    $data = $request->validateWithBag('bulk', [
                        'email' => ['required', 'string', 'max:255'],
                        'with_mail' => ['nullable', 'boolean'],
                        'password' => ['required', 'string'],
                        'code' => ['nullable', 'string', 'max:20'],
                    ], [], ['email' => __('Email address'), 'password' => __('Password'), 'code' => __('Authenticator code')]);
                    // Asked only when there is something to decide.
                    $withMail = ! $request->has('asked_mail') || $request->boolean('with_mail');
                    $move = $moves->start($account, $user, self::domains($bulkRun), (string) $data['email'], $withMail, (string) $data['password'], isset($data['code']) ? (string) $data['code'] : null);
                    $runs->finish($bulkRun, ['move' => $move->uuid]);

                    $page = redirect()->route('account.moves.show', $move);

                    // One that waits for the owners says so itself, with what it waits for.
                    return $move->status === DomainMoveStatus::Held ? $page : $page->with('status', __('We have sent the offer to :email.', ['email' => (string) $move->to_email]));

                case BulkAction::Nameservers:
                    $field = 'nameservers';
                    $data = $request->validateWithBag('bulk', ['nameservers' => ['required', 'string', 'max:2000']], [], ['nameservers' => __('Nameservers')]);
                    $runs->start($bulkRun, $user, ['nameservers' => NameserverInput::names((string) $data['nameservers'])]);
                    break;

                case BulkAction::Template:
                    $field = 'template';
                    $data = $request->validateWithBag('bulk', [
                        'service' => ['required', 'string', 'max:100'],
                        'host' => ['nullable', 'string', 'max:253'],
                        'values' => ['nullable', 'array'],
                        'values.*' => ['nullable', 'string', 'max:5000'],
                        'shown' => ['required', 'array'],
                        'shown.*' => ['string', 'max:128'],
                    ]);
                    $runs->start($bulkRun, $user, [
                        'service' => $data['service'],
                        'host' => (string) ($data['host'] ?? ''),
                        'values' => array_filter($data['values'] ?? [], is_string(...)),
                        'shown' => $data['shown'],
                    ]);
                    break;

                default:
                    $runs->start($bulkRun, $user);
            }
        } catch (ClientAreaProblem|SecurityProblem $problem) {
            throw ValidationException::withMessages([$field => $problem->getMessage()])->errorBag('bulk')->redirectTo(self::page($request, $bulkRun));
        } catch (ValidationException $invalid) {
            throw $invalid->redirectTo(self::page($request, $bulkRun));
        }

        return redirect()->route('account.bulk.show', $bulkRun);
    }

    /**
     * The page the form came from, by its address: the preview of a template is the answer to a form of its own, which can't
     * be gone back to.
     */
    private static function page(Request $request, BulkRun $run): string
    {
        $shown = array_filter($request->only(['years', 'service', 'code']), fn (mixed $value): bool => is_scalar($value) && (string) $value !== '');

        return route('account.bulk.show', ['bulkRun' => $run, ...$shown]);
    }

    /**
     * What a template would change in each domain. Nothing is saved.
     */
    public function preview(Request $request, BulkRun $bulkRun, BulkRuns $runs, TemplateLibrary $library): View|RedirectResponse
    {
        $this->mine($request, $bulkRun);

        if ($bulkRun->status !== BulkRunStatus::Draft || $bulkRun->action !== BulkAction::Template) {
            return redirect()->route('account.bulk.show', $bulkRun);
        }

        $data = $request->validateWithBag('dnsTemplate', [
            'service' => ['required', 'string', 'max:100'],
            'host' => ['nullable', 'string', 'max:253'],
            'values' => ['nullable', 'array'],
            'values.*' => ['nullable', 'string', 'max:5000'],
        ]);
        $template = $library->find((string) $data['service']);
        abort_unless($template instanceof Template, 404);

        $sent = is_array($data['values'] ?? null) ? $data['values'] : [];
        $values = array_filter(array_intersect_key($sent, $template->variables), is_string(...));
        $host = (string) ($data['host'] ?? '');

        try {
            $plans = $runs->preview($bulkRun, $template, $host, $values);
        } catch (TemplateProblem $problem) {
            $field = match ($problem->field) {
                null => 'template',
                'host' => 'host',
                default => 'values.'.$problem->field,
            };

            throw ValidationException::withMessages([$field => $problem->getMessage()])->errorBag('dnsTemplate')
                ->redirectTo(route('account.bulk.show', ['bulkRun' => $bulkRun, 'service' => $template->serviceId]));
        }

        return $this->form($request, $bulkRun, ['template' => $template, 'input' => ['host' => $host, 'values' => $values], 'plans' => $plans]);
    }

    /**
     * @param  array<string, mixed>  $with  What this action's part of the page needs
     */
    private function form(Request $request, BulkRun $run, array $with): View
    {
        return view('account.bulk', $with + [
            'run' => $run,
            'title' => BulkTexts::title($run->action, $run->items()->count()),
            'items' => $run->items()->with('domain.tld')->get(),
            'allowed' => $run->action->allowedTo($this->customer($request)->roleIn($run->account()->firstOrFail())),
        ]);
    }

    /**
     * What renewing each of them costs for the period in the address, and which periods there are.
     *
     * @return array<string, mixed>
     */
    private function renewal(Request $request, BulkRun $run, Account $account, DomainRenewals $renewals, PaymentMethods $methods): array
    {
        $domains = self::domains($run);
        $periods = TldCost::query()
            ->where('action', PriceAction::Renew->value)
            ->whereIn('tld_id', array_unique(array_map(fn (Domain $domain): int => $domain->tld_id, $domains)))
            ->distinct()
            ->orderBy('years')
            ->pluck('years')
            ->map(fn (mixed $years): int => (int) $years)
            ->all();
        $years = in_array($request->integer('years'), $periods, true) ? $request->integer('years') : ($periods[0] ?? 1);
        $promo = $this->promo($request, $account, $domains);
        $quotes = $renewals->quotes($account, $domains, $years, $promo['codes']);
        $priced = array_filter($quotes, fn (Quote|ClientAreaProblem $quote): bool => $quote instanceof Quote);
        $first = reset($priced);

        // A code that does nothing here is said to do nothing (P71).
        foreach ($first === false ? [] : $promo['codes'] as $code) {
            if (array_all($priced, fn (Quote $quote): bool => ($quote->discount?->by($code) ?? 0) === 0)) {
                $lines = array_map(fn (Domain $domain): PricedLine => $renewals->line($domain, $first), $domains);
                $promo = ['codes' => [], 'problem' => PromoTexts::useless($code, $lines, $account)] + $promo;
                $quotes = $renewals->quotes($account, $domains, $years);
                $priced = array_filter($quotes, fn (Quote|ClientAreaProblem $quote): bool => $quote instanceof Quote);
            }
        }

        $total = array_sum(array_map(fn (Quote $quote): int => $quote->priceCents, $priced));

        return [
            'periods' => $periods,
            'years' => $years,
            'quotes' => array_map(fn (Quote|ClientAreaProblem $quote): Quote|string => $quote instanceof Quote ? $quote : $quote->getMessage(), $quotes),
            'promo' => $promo,
            'orderable' => $priced !== [],
            'total' => $total,
            'methods' => $total === 0 ? [] : $methods->available($account, $total),
            'credit' => $account->creditBalanceCents(),
        ];
    }

    /**
     * The services to choose from, or the chosen one's form.
     *
     * @return array<string, mixed>
     */
    private function services(Request $request, TemplateLibrary $library): array
    {
        $template = $library->find($request->string('service')->toString());

        if ($template !== null) {
            return ['template' => $template, 'input' => ['host' => '', 'values' => []], 'plans' => null];
        }

        $categories = [];

        foreach (DnsTemplateCategory::cases() as $category) {
            $templates = $library->inCategory($category);

            if ($templates !== []) {
                $categories[] = ['category' => $category, 'label' => TemplateTexts::category($category), 'templates' => $templates];
            }
        }

        return ['template' => null, 'categories' => $categories];
    }

    /**
     * What stands in the way of giving each of them away, and whether any has forwarded email.
     *
     * @return array<string, mixed>
     */
    private function giving(BulkRun $run, DomainMoves $moves): array
    {
        $obstacles = [];
        $mail = false;

        foreach (self::domains($run) as $domain) {
            $obstacles[$domain->id] = $moves->obstacle($domain);
            $mail = $mail || $domain->mailAliases()->exists();
        }

        return ['obstacles' => array_filter($obstacles), 'hasMail' => $mail];
    }

    /**
     * @return list<Domain>
     */
    private static function domains(BulkRun $run): array
    {
        return array_values($run->items()->with('domain.tld')->get()
            ->map(fn (BulkRunItem $item): ?Domain => $item->domain)
            ->filter()
            ->all());
    }

    /**
     * For the members of its account only; one of their other accounts becomes the one they work in.
     */
    private function mine(Request $request, BulkRun $run): Account
    {
        return $this->memberOf($request, (int) $run->getAttribute('account_id'));
    }
}
