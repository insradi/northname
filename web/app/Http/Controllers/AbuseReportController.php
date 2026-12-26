<?php

namespace App\Http\Controllers;

use App\Abuse\AbuseReports;
use App\Enums\AbuseCategory;
use App\Http\Controllers\Concerns\NoticesRobots;
use App\Models\AbuseReport;
use App\Support\AbuseTexts;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The public abuse form, /{locale}/abuse (P48). No captcha: a hidden field only robots fill, a form sent faster than a
 * person can type, and a limit per address (routes/web.php). A robot is thanked like everyone else, and nothing is
 * stored.
 */
class AbuseReportController
{
    use NoticesRobots;

    public function create(): View
    {
        return view('storefront.abuse', [
            'categories' => AbuseTexts::categories(),
            'started' => encrypt(now()->getTimestamp()),
        ]);
    }

    public function store(Request $request, AbuseReports $reports): RedirectResponse
    {
        if ($this->looksAutomated($request, config()->integer('northname.abuse.min_form_seconds'))) {
            return redirect()->route('abuse.create')->with('abuse_sent', '');
        }

        $data = $request->validate([
            'category' => ['required', Rule::enum(AbuseCategory::class)],
            'domain' => ['required', 'string', 'max:2000'],
            'evidence' => ['required', 'string', 'max:5000'],
            'name' => ['nullable', 'string', 'max:150'],
            'email' => ['nullable', 'email', 'max:254'],
            'organisation' => ['nullable', 'string', 'max:150'],
            'authority' => ['nullable', 'boolean'],
        ]);

        $host = AbuseReports::host((string) $data['domain']);

        if ($host === null) {
            throw ValidationException::withMessages(['domain' => __('That is not a domain name or a web address.')]);
        }

        $report = $reports->receive([
            'category' => AbuseCategory::from((string) $data['category']),
            'domain' => $host,
            'evidence' => trim((string) $data['evidence']),
            'name' => self::optional($data['name'] ?? null),
            'email' => self::optional($data['email'] ?? null),
            'organisation' => self::optional($data['organisation'] ?? null),
            'authority' => (bool) ($data['authority'] ?? false),
        ], AbuseReport::SOURCE_WEB, app()->getLocale(), $request->ip());

        return redirect()->route('abuse.create')->with('abuse_sent', $report->reference());
    }

    private static function optional(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : $value;
    }
}
