<?php

namespace App\Abuse;

use App\Enums\AbuseCategory;
use App\Enums\AbuseOutcome;
use App\Enums\AbuseReportStatus;
use App\Models\AbuseReport;
use App\Models\Domain;
use App\Models\User;
use App\Notifications\AbuseReportClosed;
use App\Notifications\AbuseReportedToHolder;
use App\Notifications\AbuseReportReceived;
use App\Support\Audit;
use App\Support\Localization\LocaleFormat;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Abuse reports (P48), from arriving to being closed. The reporter gets a receipt at once and hears when it is closed,
 * in general terms; the holder is never told who reported. Every step is audited under the report's UUID, and the
 * domain's name, so it shows on both admin pages.
 */
class AbuseReports
{
    public function __construct(
        private readonly AbuseStaffAlerts $staff,
        private readonly HolderNotices $holders,
    ) {}

    /**
     * A new report, from the public form or entered by staff. $data holds the checked input: the domain as an ASCII
     * host name (a subdomain finds its registered domain), the evidence as text.
     *
     * @param  array{category: AbuseCategory, domain: string, evidence: string, name?: ?string, email?: ?string, organisation?: ?string, authority?: bool}  $data
     * @param  bool  $receipt  Off for an email whose sender may be made up: a receipt would reach a stranger
     */
    public function receive(array $data, string $source, string $locale, ?string $ip = null, ?User $by = null, bool $receipt = true): AbuseReport
    {
        $domain = $this->findDomain($data['domain']);
        $authority = $data['authority'] ?? false;

        $report = DB::transaction(function () use ($data, $source, $locale, $ip, $by, $domain, $authority): AbuseReport {
            $report = AbuseReport::create([
                'source' => $source,
                'category' => $data['category'],
                'status' => AbuseReportStatus::New,
                'domain_name' => $data['domain'],
                'domain_id' => $domain?->id,
                'evidence' => $data['evidence'],
                'reporter_name' => $data['name'] ?? null,
                'reporter_email' => isset($data['email']) ? mb_strtolower(trim($data['email'])) : null,
                'reporter_organisation' => $data['organisation'] ?? null,
                'reporter_is_authority' => $authority,
                'locale' => $locale,
                'ip' => $ip,
                'respond_by' => self::respondBy($data['category'], $authority, now()),
            ]);

            Audit::record('abuse.report_received', $by, [
                'abuse_report' => $report->uuid,
                'domain' => $domain->name ?? $report->domain_name,
                'category' => $report->category->value,
                'source' => $source,
            ], $domain?->account_id);

            return $report;
        });

        // The receipt goes at once (queued), as ICANN asks registrars to confirm a report (RAA 3.18.1).
        if ($report->reporter_email !== null && $receipt) {
            Notification::route('mail', $report->reporter_email)->notify((new AbuseReportReceived(
                $report->reference(),
                $report->domain_name,
                $report->category,
                $report->respond_by->toIso8601String(),
            ))->locale($report->locale));
            $report->update(['acknowledged_at' => now()]);
        }

        $this->staff->received($report);

        return $report;
    }

    /**
     * The host of what a reporter typed, a name ("example.com") or an address ("https://login.example.com/x"), as
     * ASCII; null when it is neither.
     */
    public static function host(string $input): ?string
    {
        $input = trim($input);
        $input = str_contains($input, '://')
            ? (string) parse_url($input, PHP_URL_HOST)
            : (string) preg_replace('~[/?#].*$~s', '', $input);

        return LocaleFormat::domainToAscii($input);
    }

    /**
     * When staff must have reviewed it: 24 hours for authorities (RAA 3.18.2), otherwise per category
     * (`northname.abuse.review_hours`).
     */
    public static function respondBy(AbuseCategory $category, bool $authority, CarbonInterface $receivedAt): CarbonImmutable
    {
        $hours = (array) config('northname.abuse.review_hours', []);
        $key = $authority ? 'authority' : $category->value;

        return CarbonImmutable::instance($receivedAt)->addHours((int) ($hours[$key] ?? $hours['default'] ?? 72));
    }

    public function take(AbuseReport $report, User $staff): void
    {
        if ($report->status !== AbuseReportStatus::New) {
            throw new AbuseProblem('Someone has taken this report already.');
        }

        $report->update(['status' => AbuseReportStatus::Investigating, 'taken_at' => now(), 'taken_by' => $staff->id]);
        $this->audit('abuse.report_taken', $report, $staff);
    }

    /**
     * Asks the people behind the domain to put it right (App\Notifications\AbuseReportedToHolder), without saying who
     * reported it. Never for child sexual abuse material: a warning would help the holder hide it.
     */
    public function notifyHolder(AbuseReport $report, User $staff): int
    {
        if ($report->isRestricted()) {
            throw new AbuseProblem('A report of child sexual abuse material is never sent to the holder: it would warn them. Suspend the domain and tell the police or the hotline.');
        }

        if ($report->status === AbuseReportStatus::Closed) {
            throw new AbuseProblem('The report is closed.');
        }

        $domain = $this->domainOf($report);
        $replyBy = now()->addHours(config()->integer('northname.abuse.holder_reply_hours'));
        $sent = $this->holders->send($domain, new AbuseReportedToHolder($domain->name, $report->category, $replyBy->toIso8601String()));

        $report->update([
            'holder_notified_at' => now(),
            'status' => AbuseReportStatus::Investigating,
            'taken_at' => $report->getAttribute('taken_at') ?? now(),
            'taken_by' => $report->getAttribute('taken_by') ?? $staff->id,
        ]);
        $this->audit('abuse.holder_notified', $report, $staff, ['recipients' => $sent]);

        return $sent;
    }

    /**
     * What the police or the hotline gave when a report of child sexual abuse material was passed on to them.
     */
    public function recordHotline(AbuseReport $report, string $reference, User $staff): void
    {
        $report->update(['hotline_reference' => $reference]);
        $this->audit('abuse.hotline_reported', $report, $staff);
    }

    public function close(AbuseReport $report, AbuseOutcome $outcome, ?string $note, bool $tellReporter, User $staff): void
    {
        if ($report->status === AbuseReportStatus::Closed) {
            throw new AbuseProblem('The report is closed already.');
        }

        $report->update([
            'status' => AbuseReportStatus::Closed,
            'outcome' => $outcome,
            'closing_note' => $note === null || trim($note) === '' ? null : trim($note),
            'closed_at' => now(),
            'closed_by' => $staff->id,
            'taken_at' => $report->getAttribute('taken_at') ?? now(),
            'taken_by' => $report->getAttribute('taken_by') ?? $staff->id,
        ]);
        $this->audit('abuse.report_closed', $report, $staff, ['outcome' => $outcome->value, 'reporter_told' => $tellReporter && $report->reporter_email !== null]);

        if ($tellReporter && $report->reporter_email !== null) {
            Notification::route('mail', $report->reporter_email)
                ->notify((new AbuseReportClosed($report->reference(), $report->domain_name, $outcome))->locale($report->locale));
        }
    }

    /**
     * Reminds staff of every report nobody has taken by its deadline, again every `remind_every_hours`.
     */
    public function remindOverdue(?CarbonInterface $now = null): int
    {
        $now = CarbonImmutable::instance($now ?? now());
        $again = $now->subHours(config()->integer('northname.abuse.remind_every_hours'));
        $reminded = 0;

        $overdue = AbuseReport::query()
            ->where('status', AbuseReportStatus::New->value)
            ->where('respond_by', '<=', $now)
            ->where(fn ($query) => $query->whereNull('reminded_at')->orWhere('reminded_at', '<=', $again))
            ->get();

        foreach ($overdue as $report) {
            $this->staff->overdue($report);
            $report->update(['reminded_at' => $now]);
            $reminded++;
        }

        return $reminded;
    }

    public function domainOf(AbuseReport $report): Domain
    {
        $domain = $report->domain()->first();

        if ($domain === null) {
            throw new AbuseProblem('The report names no domain registered through Northname.');
        }

        return $domain;
    }

    /**
     * The Northname domain a reported host belongs to: the host itself, or the nearest parent that is registered here
     * ("login.example.com" → "example.com").
     */
    /**
     * The domain of ours a host belongs to.
     */
    public function findDomain(string $host): ?Domain
    {
        $labels = explode('.', $host);

        while (count($labels) >= 2) {
            $domain = Domain::query()->where('name', implode('.', $labels))->first();

            if ($domain !== null) {
                return $domain;
            }

            array_shift($labels);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function audit(string $event, AbuseReport $report, User $staff, array $context = []): void
    {
        $domain = $report->domain()->first();

        Audit::record($event, $staff, [
            'abuse_report' => $report->uuid,
            'domain' => $domain->name ?? $report->domain_name,
            ...$context,
        ], $domain?->account_id);
    }
}
