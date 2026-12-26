<?php

use App\Api\Webhooks\Deliveries;
use App\Billing\Income\IncomeWatch;
use App\Checkout\OrderExpiry;
use App\Demo\Demo;
use App\Demo\DemoShop;
use App\Dns\DnsHistory;
use App\Dns\DnssecProgress;
use App\Dns\ZonePublisher;
use App\Drills\Drills;
use App\Enums\BulkRunStatus;
use App\Enums\DriftStatus;
use App\Enums\DrillKind;
use App\Enums\DrillResult;
use App\Enums\PaymentGateway;
use App\Enums\ReconciliationStatus;
use App\Enums\RegistryBackend;
use App\Enums\RegistryCheckStatus;
use App\Health\HealthChecks;
use App\Invitations\InvitationRewards;
use App\Jobs\LookAtWatchedNames;
use App\Jobs\PublishDnsZone;
use App\Jobs\SendCustomerNotices;
use App\Jobs\WorkThroughBulkRun;
use App\Mail\MailRecorder;
use App\Mail\SmtpProbe;
use App\Models\BulkRun;
use App\Models\Domain;
use App\Models\MailLog;
use App\Models\RegistryCheck;
use App\Models\RegistryDrift;
use App\Models\Tld;
use App\Monitoring\PackageAdvisories;
use App\NameWatch\NameLookup;
use App\NameWatch\WatchReminders;
use App\NameWatch\WatchRun;
use App\Node\NodeMaintenance;
use App\Notices\NoticeSender;
use App\Notifications\TestEmail;
use App\Payments\Bank\BankImport;
use App\Payments\Reconciliation;
use App\Portfolio\DomainMoves;
use App\Portfolio\HolderChanges;
use App\Pricing\MarginAlerts;
use App\Privacy\Retention;
use App\Registry\Ax\AxReminders;
use App\Registry\Dynadot\DynadotBalance;
use App\Registry\Dynadot\DynadotCatalogueImport;
use App\Registry\Dynadot\DynadotPriceSync;
use App\Registry\Dynadot\EndingDnssec;
use App\Registry\Node\FiAcceptance;
use App\Registry\Ovh\OvhApi;
use App\Registry\Ovh\OvhBalance;
use App\Registry\Ovh\OvhCredentialCheck;
use App\Registry\Ovh\OvhPriceSync;
use App\Registry\Ovh\OvhTasks;
use App\Registry\Pipeline\OperationSweeper;
use App\Registry\Pipeline\TransferPoller;
use App\Registry\Reconciliation\DriftText;
use App\Registry\Reconciliation\RegistryReconciliation;
use App\Registry\RegistryError;
use App\Renewals\Renewals;
use App\Security\ChangeDelay;
use App\Security\TransfersAwayWatch;
use App\Settings\Groups\EmailSettings;
use App\Settings\MissingSettingException;
use App\StaffMail\StaffMail;
use App\Support\Localization\LocaleFormat;
use App\Support\Localization\Locales;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Inspiring;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('demo:start', function (DemoShop $shop) {
    $problem = $shop->cannotStart();

    if ($problem !== null) {
        $this->error($problem);

        return 1;
    }

    $shop->start();
    $this->info('The demo has endings with example prices, and a customer with domains. Its page "What you can try" says the rest.');

    return 0;
})->purpose('Fill a demo with something to look at (P76)');

Artisan::command('demo:end {--yes : Without this it only says what it would do}', function (DemoShop $shop) {
    $problem = $shop->cannotEnd();

    if ($problem !== null) {
        $this->error($problem);

        return 1;
    }

    if (! $this->option('yes')) {
        $this->warn('This deletes every customer, order, domain, setting and email of the demo. Staff keep their sign-in. Add --yes to do it.');

        return 1;
    }

    $shop->end();
    $this->info('The demo is gone. The shop is empty: its catalogue has the endings, without prices.');

    return 0;
})->purpose('Delete everything in a demo, so that the shop can start for real (P76)');

Artisan::command('demo:tick', function (DemoShop $shop) {
    $did = $shop->tick();
    $this->info("Demo: {$did['asked']} domain(s) on their way here asked about, {$did['forgotten']} old email(s) deleted.");
})->purpose('Let the domains that are being moved into a demo arrive, and forget its old emails (P76)');

if (Demo::on()) {
    Schedule::command('demo:tick')->everyMinute()->withoutOverlapping();
}

Artisan::command('registry:sweep', function (OperationSweeper $sweeper) {
    $result = $sweeper->sweep();
    $this->info("Registry operations: {$result['recovered']} recovered, {$result['dispatched']} dispatched.");
})->purpose('Dispatch due registry operation retries and recover operations whose worker stopped');

Schedule::command('registry:sweep')->everyMinute()->withoutOverlapping();

Artisan::command('node:maintenance', function (NodeMaintenance $maintenance) {
    $result = $maintenance->run();
    $this->info(sprintf(
        'Node: offline alert %s, %d jobs expired, %d payloads removed, %d old jobs deleted.',
        $result['alerted'] ? 'sent' : 'not needed',
        $result['expired'],
        $result['scrubbed'],
        $result['deleted'],
    ));
})->purpose('Alert when the EPP worker on node stops sending heartbeats, and clean up node jobs');

Schedule::command('node:maintenance')->everyMinute()->withoutOverlapping();

Artisan::command('pricing:check-margins', function (MarginAlerts $alerts) {
    $problems = $alerts->check();
    $this->info($problems === []
        ? 'Every active ending is priced with a healthy margin.'
        : count($problems).' pricing problem(s) found; staff have been notified.');
})->purpose('Warn when an ending has no price, too small a margin, or would be sold below cost');

Schedule::command('pricing:check-margins')->dailyAt('06:30');

Artisan::command('invitations:reward', function (InvitationRewards $rewards) {
    $changed = $rewards->run();
    $this->info($changed === [] ? 'No invitation has come to anything today.' : 'Invitations: '.implode(', ', array_map(fn (string $status, int $count): string => "{$count} {$status}", array_keys($changed), $changed)).'.');
})->purpose('Give credit for customers whom others brought, once their order has been kept long enough');

Schedule::command('invitations:reward')->dailyAt('06:45')->withoutOverlapping();

Artisan::command('dynadot:sync-prices', function (DynadotPriceSync $sync) {
    try {
        $result = $sync->run();
    } catch (MissingSettingException) {
        $this->line('Dynadot is not set up yet; there is nothing to sync.');

        return 0;
    } catch (RegistryError $exception) {
        $this->error('Dynadot price sync failed: '.$exception->getMessage());

        return 1;
    }

    $this->info(sprintf(
        'Dynadot: %d ending(s) priced, %d cost row(s) written.%s',
        $result['endings'],
        $result['costs'],
        $result['missing'] === [] ? '' : ' Not offered by Dynadot: '.implode(', ', $result['missing']).'.',
    ));

    return 0;
})->purpose('Sync wholesale costs for Dynadot endings and check margins afterwards');

Schedule::command('dynadot:sync-prices')->dailyAt('03:30')->withoutOverlapping();

Artisan::command('dynadot:learn-dnssec', function (EndingDnssec $dnssec) {
    $found = $dnssec->learn();
    $this->info(sprintf('DNSSEC: %d more ending(s) support it, %d don’t so far%s, %d gave no answer.', count($found['signed']), count($found['unsigned']), $found['unsigned'] === [] ? '' : ' ('.implode(', ', $found['unsigned']).')', count($found['unanswered'])));
})->purpose('Find out from the DNS which of Dynadot’s endings support DNSSEC, where nobody has said and it wasn’t so until now');

Schedule::command('dynadot:learn-dnssec')->dailyAt('03:40')->withoutOverlapping();

Artisan::command('dynadot:import-tlds', function (DynadotCatalogueImport $import) {
    try {
        $result = $import->run();
    } catch (MissingSettingException|RegistryError $exception) {
        $this->error('Could not read Dynadot\'s ending list: '.$exception->getMessage());

        return 1;
    }

    $this->info(sprintf(
        'Dynadot offers %d ending(s): %d added, %d filled in, %d left alone. Run dynadot:sync-prices next.',
        count($result['endings']),
        $result['added'],
        $result['updated'],
        $result['unchanged'],
    ));

    return 0;
})->purpose('Bring every ending Dynadot sells into the catalogue, active and unpriced');

Artisan::command('dynadot:check-balance', function (DynadotBalance $balance) {
    try {
        $result = $balance->check();
    } catch (MissingSettingException) {
        $this->line('Dynadot is not set up yet; there is nothing to check.');

        return 0;
    } catch (RegistryError $exception) {
        $this->error('Could not read the Dynadot balance: '.$exception->getMessage());

        return 1;
    }

    $this->info($result['balance_cents'] === null
        ? 'Dynadot reported no euro balance.'
        : sprintf('Dynadot balance: %s%s.', LocaleFormat::money($result['balance_cents'], 'EUR', 'en'), $result['low'] ? ' - below the warning limit, staff notified' : ''));

    return 0;
})->purpose('Warn when the prepaid Dynadot balance is running out');

Schedule::command('dynadot:check-balance')->dailyAt('07:00');

// Northname's own renewals (P55): after the Dynadot balance has been read, so its runway is today's.
Schedule::command('own-renewals:check')->dailyAt('07:30')->withoutOverlapping();

// Abuse reports nobody has taken by their deadline (P48).
Schedule::command('abuse:remind')->hourly()->withoutOverlapping();

// Support requests waiting past their answer time, and answered ones gone quiet (P58).
Schedule::command('support:remind')->hourly()->withoutOverlapping();

// Monitoring (P04): backups, disk, sites, nameservers, certificates, node, the queue, email. Not queued, so a stopped
// queue is still noticed; the lock expires after 15 minutes so a hung run doesn't silence it for a day.
Schedule::command('monitor:check --scheduled')->everyFiveMinutes()->withoutOverlapping(15);

Artisan::command('packages:check', function (PackageAdvisories $advisories) {
    $problem = $advisories->look();

    if ($problem !== null) {
        $this->error($problem);

        return 1;
    }

    $found = PackageAdvisories::last()['found'] ?? [];

    foreach ($found as $one) {
        $this->line("{$one['package']}: {$one['id']} {$one['title']}");
    }

    $this->info(count($found).' known security problem(s) in the packages this release runs on.');

    return 0;
})->purpose('Look up whether a security problem has been published in the packages the app runs on (P56)');

Schedule::command('packages:check')->dailyAt('05:45')->withoutOverlapping();

Artisan::command('staff:mail', function (StaffMail $mail) {
    $this->info(sprintf('%d staff member(s) told what waits in the admin.', $mail->run()));
})->purpose('Email staff the headlines of what they haven’t seen in the admin yet (P56)');

Schedule::command('staff:mail')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('drill:record {kind : rebuild, move, alerts, tabletop or other} {result : worked, trouble or failed} {summary : What was done, in one line} {--notes= : What was learned} {--minutes= : How long it took} {--on= : The day, if not today} {--encoded : The two texts are base64, as ./northname sends them}', function (Drills $drills) {
    $kind = DrillKind::tryFrom((string) $this->argument('kind'));
    $result = DrillResult::tryFrom((string) $this->argument('result'));
    [$summary, $notes] = array_map(fn (mixed $text): string => (string) ($this->option('encoded') ? base64_decode((string) $text, true) : $text), [$this->argument('summary'), $this->option('notes')]);

    if ($kind === null || $result === null || trim($summary) === '' || ! mb_check_encoding($summary.$notes, 'UTF-8')) {
        $this->error('Which drill, and how did it go? See drill:record --help.');

        return 1;
    }

    $drill = $drills->record($kind, $result, $summary, $notes, is_numeric($this->option('minutes')) ? (int) $this->option('minutes') : null, $this->option('on') === null ? null : CarbonImmutable::parse((string) $this->option('on'), 'UTC'));
    $this->info("Written down as drill {$drill->id}: Admin → System → Drills.");

    return 0;
})->purpose('Write down a recovery drill, or a recovery for real (P56)');

// The yearly "confirm your details" email (P53: ICANN's WDRP, M68 § 3.4), a few hundred accounts a day.
Schedule::command('details:yearly')->dailyAt('09:00')->withoutOverlapping();

Artisan::command('orders:expire', function (OrderExpiry $expiry) {
    $this->info(sprintf('%d unpaid order(s) expired.', $expiry->run()));
})->purpose('Cancel unpaid orders whose payment deadline has passed, and tell the customers');

Schedule::command('orders:expire')->everyFifteenMinutes()->withoutOverlapping();

Artisan::command('registry:fi-acceptance {--report= : Where to write the Markdown report}', function (FiAcceptance $acceptance) {
    try {
        $acceptance->guard();
    } catch (LogicException $exception) {
        $this->error($exception->getMessage());

        return 2;
    }

    $this->info('Running the .fi acceptance steps against Traficom\'s test registry through node. This takes a few minutes.');
    $steps = $acceptance->run();
    $failed = array_values(array_filter($steps, fn (array $step): bool => ! $step['passed']));

    $report = (string) ($this->option('report') ?: storage_path('app/traficom-acceptance/'.now()->format('Y-m-d-His').'.md'));
    File::ensureDirectoryExists(dirname($report));
    File::put($report, FiAcceptance::markdown($steps, '.fi acceptance run, '.now()->toDateTimeString().' UTC'));

    foreach ($steps as $step) {
        $this->line(sprintf('%s  %-62s %s', $step['passed'] ? 'pass' : 'FAIL', mb_strimwidth($step['step'], 0, 62), $step['passed'] ? '' : "expected {$step['expected']}, got {$step['actual']}"));
    }

    $this->newLine();
    $this->info(sprintf('%d of %d steps behaved as expected. Report: %s', count($steps) - count($failed), count($steps), $report));

    return $failed === [] ? 0 : 1;
})->purpose('Run every .fi registry command against Traficom\'s TEST registry and write a report (P27)');

Artisan::command('ax:remind', function (AxReminders $reminders) {
    $result = $reminders->run();
    $this->info($result['overdue'] === 0
        ? 'No .ax task is overdue.'
        : sprintf('.ax tasks: %d overdue, %d reminder(s) sent.', $result['overdue'], $result['reminded']));
})->purpose('Remind staff about manual .ax tasks that have been waiting too long');

Schedule::command('ax:remind')->hourly();

Artisan::command('payments:reconcile {--date= : The day to check, default yesterday} {--gateway= : paypal or btcpay} {--scheduled : A day that differs is no fault of this run: staff hear of it another way}', function (Reconciliation $reconciliation) {
    $date = CarbonImmutable::parse((string) ($this->option('date') ?: 'yesterday'));
    $gateway = $this->option('gateway') === null ? null : PaymentGateway::tryFrom((string) $this->option('gateway'));

    if ($this->option('gateway') !== null && $gateway === null) {
        $this->error('Unknown gateway. Use paypal or btcpay.');

        return 1;
    }

    $failed = false;

    foreach ($reconciliation->run($date, $gateway) as $run) {
        $failed = $failed || $run->status !== ReconciliationStatus::Balanced;
        $this->line(sprintf(
            '%-14s %s  %-11s gateway %d / %s, recorded %d / %s%s',
            $run->gateway->value,
            $run->for_date->toDateString(),
            $run->status->value,
            $run->gateway_count,
            LocaleFormat::money($run->gateway_cents, 'EUR', 'en'),
            $run->recorded_count,
            LocaleFormat::money($run->recorded_cents, 'EUR', 'en'),
            $run->message === null ? '' : ' - '.$run->message,
        ));
    }

    return $failed && ! $this->option('scheduled') ? 1 : 0;
})->purpose('Compare a day of PayPal and BTCPay transactions with the payments recorded here');

Schedule::command('payments:reconcile --scheduled')->dailyAt('05:15')->withoutOverlapping();

Artisan::command('billing:income-watch', function (IncomeWatch $watch) {
    $warned = $watch->check();
    $status = $watch->status((int) now()->year);

    if (! $status['applies']) {
        $this->info('VAT is charged, so the VAT registration threshold no longer applies.');

        return 0;
    }

    $this->info(sprintf(
        'Sales in %d so far: %s, %d %% of the %s VAT registration threshold.%s',
        $status['year'],
        LocaleFormat::money($status['sales_cents'], 'EUR', 'en'),
        $status['percent'],
        LocaleFormat::money($status['threshold_cents'], 'EUR', 'en'),
        $warned === null ? '' : " Staff have been warned ({$warned} %).",
    ));

    return 0;
})->purpose('Compare this year\'s sales with the VAT registration threshold; warn staff at 75 %, 90 % and when it is passed');

Schedule::command('billing:income-watch')->hourly()->withoutOverlapping();

Artisan::command('bank:import {file : A camt.053 XML file}', function (BankImport $import) {
    $path = (string) $this->argument('file');

    if (! File::isFile($path)) {
        $this->error("No such file: {$path}");

        return 1;
    }

    try {
        $statement = $import->import(File::get($path), basename($path));
    } catch (RuntimeException $exception) {
        $this->error($exception->getMessage());

        return 1;
    }

    $this->info(sprintf(
        'Imported %s: %d line(s), %d booked, %d still unplaced.',
        $statement->file_name,
        $statement->entry_count,
        $statement->matched_count,
        $statement->unmatched_count,
    ));

    return 0;
})->purpose('Import a camt.053 bank statement and match its payments by reference');

Artisan::command('registry:ovh-check', function (OvhCredentialCheck $check) {
    $result = $check->run();

    if ($result['error'] !== null) {
        $this->error($result['error']);

        return 1;
    }

    $this->info(sprintf('OVH account %s, %d right(s) on the consumer key.', $result['account'] ?? 'unknown', count($result['rights'])));

    foreach ($result['rights'] as $right) {
        $this->line(sprintf('  %-7s %s', $right['method'], $right['path']));
    }

    if ($result['missing'] === []) {
        $this->info('Every right the adapter needs is there.');

        return 0;
    }

    $this->newLine();
    $this->error('Missing rights (create a new consumer key with these):');

    foreach ($result['missing'] as $missing) {
        $this->line('  '.$missing);
    }

    return 1;
})->purpose('Show what the OVH consumer key is allowed to do, and what the adapter still needs');

Artisan::command('registry:poll-ovh-tasks', function (OvhTasks $tasks) {
    $result = $tasks->poll();

    $this->info(sprintf(
        'OVH tasks: %d checked, %d finished, %d failed, %d taking too long.',
        $result['checked'],
        $result['finished'],
        $result['failed'],
        $result['stale'],
    ));
})->purpose('Finish the operations waiting for OVH to complete a registration, transfer or change');

Schedule::command('registry:poll-ovh-tasks')->hourly()->withoutOverlapping();

Artisan::command('ovh:sync-prices', function (OvhPriceSync $sync, OvhApi $api) {
    if (! $api->isConfigured()) {
        $this->line('OVH is not set up yet; there is nothing to sync.');

        return 0;
    }

    try {
        $result = $sync->run();
    } catch (RegistryError $exception) {
        $this->error('OVH price sync failed: '.$exception->getMessage());

        return 1;
    }

    $this->info(sprintf(
        'OVH: %d ending(s) priced, %d cost row(s) written.%s',
        $result['endings'],
        $result['costs'],
        $result['missing'] === [] ? '' : ' Not offered by OVH: '.implode(', ', $result['missing']).'.',
    ));

    return 0;
})->purpose('Sync wholesale costs for OVH endings and check margins afterwards');

Schedule::command('ovh:sync-prices')->dailyAt('03:45')->withoutOverlapping();

Artisan::command('ovh:check-balance', function (OvhBalance $balance) {
    try {
        $result = $balance->check();
    } catch (MissingSettingException|RegistryError $exception) {
        $this->error('Could not check the OVH account: '.$exception->getMessage());

        return 1;
    }

    if (! $result['checked']) {
        $this->line('OVH is not set up yet; nothing to check.');

        return 0;
    }

    if ($result['problem'] !== null) {
        $this->error('OVH did not answer about its payment methods: '.$result['problem']);

        return 1;
    }

    $this->info(sprintf(
        'OVH: %s prepaid, %d valid payment method(s)%s.%s',
        $result['balance_cents'] === null ? 'no' : LocaleFormat::money($result['balance_cents'], 'EUR', 'en'),
        $result['payment_methods'],
        $result['expires_on'] === null ? '' : ', the first expiring '.$result['expires_on'],
        $result['low'] ? ' Staff have been warned: OVH cannot pay for orders.' : '',
    ));

    return 0;
})->purpose('Warn when the OVH account can no longer pay for registrations');

Schedule::command('ovh:check-balance')->dailyAt('07:15');

Artisan::command('registry:poll-transfers', function (TransferPoller $poller) {
    $result = $poller->poll();
    $this->info(sprintf('Transfers: %d checked, %d waiting too long.', $result['checked'], $result['stale']));
})->purpose('Ask the registries about domains that are still transferring');

Schedule::command('registry:poll-transfers')->hourly()->withoutOverlapping();

Artisan::command('registry:poll-transfers-away', function (TransfersAwayWatch $watch) {
    $result = $watch->poll();
    $this->info(sprintf('Transfers away: %d domain(s) asked about.', $result['checked']));
})->purpose('Ask the registries whether anyone wants to move an unlocked domain away, and alert its owners (P49)');

Schedule::command('registry:poll-transfers-away')->hourly()->withoutOverlapping();

Artisan::command('security:apply-delayed-changes', function (ChangeDelay $delay) {
    $this->info(sprintf('Delayed changes: %d whose time had come.', $delay->applyDue()));
})->purpose('Make the changes an account\'s change delay held back, once their time has come (P49)');

Schedule::command('security:apply-delayed-changes')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('dns:publish', function (ZonePublisher $publisher) {
    $zones = $publisher->behind();

    foreach ($zones as $id) {
        PublishDnsZone::dispatch($id);
    }

    $this->info(sprintf('Northname DNS: %d zone(s) queued for publishing.', count($zones)));
})->purpose('Queue the zones whose latest records the DNS provider does not have yet, and zones being deleted (P41)');

Schedule::command('dns:publish')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('dns:dnssec', function (DnssecProgress $progress) {
    $this->info(sprintf('DNSSEC: %d zone(s) on their way on or off.', $progress->run()));
})->purpose('Take the next DNSSEC step for zones on Northname DNS: sign, send the DS record, remove it, unsign (P41)');

Schedule::command('dns:dnssec')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('domains:check-health {domain? : Check this one domain now and print what was found}', function (HealthChecks $checks) {
    $name = $this->argument('domain');

    if (! is_string($name) || $name === '') {
        $this->info(sprintf('Health: %d domain(s) queued for their check.', $checks->queueDue()));

        return 0;
    }

    $domain = Domain::query()->where('name', mb_strtolower($name))->first();

    if (! $domain instanceof Domain) {
        $this->error("{$name} is not a domain in this environment.");

        return 1;
    }

    $check = $checks->run($domain);

    foreach ($check->report()?->sorted() ?? [] as $finding) {
        $this->line(sprintf('%-8s %-28s %s', $finding->severity->value, $finding->code, json_encode($finding->params, JSON_UNESCAPED_SLASHES)));
    }

    $this->info(sprintf('%s: %s, in %d ms.', $domain->name, $check->status->value ?? '-', (int) $check->getAttribute('duration_ms')));

    return 0;
})->purpose('Queue the nightly domain health checks, or check one domain now (P64)');

Schedule::command('domains:check-health')->dailyAt('02:40')->withoutOverlapping();

Artisan::command('registry:reconcile {--domain= : Check this one domain now and print what differs} {--backend= : Only this registry: fi_epp, ax_manual, dynadot or ovh}', function (RegistryReconciliation $reconciliation) {
    $name = $this->option('domain');

    if (is_string($name) && $name !== '') {
        $domain = Domain::query()->where('name', mb_strtolower($name))->first();

        if (! $domain instanceof Domain) {
            $this->error("{$name} is not a domain in this environment.");

            return 1;
        }

        // Straight away, not through the queue, so the answer can be printed.
        $check = $reconciliation->checkDomain($domain, RegistryCheck::STAFF, now: true)->refresh();

        foreach (RegistryDrift::query()->where('domain_name', $domain->name)->where('status', DriftStatus::Open->value)->get() as $drift) {
            $this->line(sprintf('%-12s Northname: %s | registry: %s', $drift->field->value, DriftText::ours($drift), DriftText::theirs($drift)));
        }

        $this->info(sprintf('%s at %s: %s, %d checked, %d new difference(s)%s', $domain->name, RegistryReconciliation::registryName($check->backend), $check->status->value, $check->checked, $check->differences, $check->message === null ? '' : ' - '.$check->message));

        return $check->status === RegistryCheckStatus::Failed ? 1 : 0;
    }

    $backend = $this->option('backend') === null ? null : RegistryBackend::tryFrom((string) $this->option('backend'));

    if ($this->option('backend') !== null && $backend === null) {
        $this->error('Unknown registry. Use fi_epp, ax_manual, dynadot or ovh.');

        return 1;
    }

    $checks = $reconciliation->start(RegistryCheck::NIGHTLY, $backend);
    $this->info(sprintf('Registry checks started: %s.', $checks === [] ? 'none, nothing to check' : implode(', ', array_map(fn (RegistryCheck $check): string => RegistryReconciliation::registryName($check->backend).' ('.$check->domains.' domains)', $checks))));

    return 0;
})->purpose('Compare what the registries say about our domains with Northname\'s records; differences go to Admin → Registry → Registry drift (P43)');

Schedule::command('registry:reconcile')->dailyAt('01:30')->withoutOverlapping();

Artisan::command('domains:renewals', function (Renewals $renewals) {
    $result = $renewals->run();

    $this->info(sprintf(
        'Renewals: %d expired, %d into redemption, %d deleted; %d renewed automatically, %d short of credit; %d notice(s) sent.',
        $result['expired'],
        $result['redemption'],
        $result['deleted'],
        $result['renewed'],
        $result['short'],
        $result['notices'],
    ));
})->purpose('Move expired domains along their grace and redemption periods, renew the ones due from credit, and send the reminders (P42)');

Schedule::command('domains:renewals')->hourly()->withoutOverlapping();

Artisan::command('names:look {name? : Look at this one name now, watched or not, and print what was seen}', function (NameLookup $lookup) {
    $typed = $this->argument('name');

    if (! is_string($typed) || $typed === '') {
        $due = WatchRun::due()->distinct()->count('domain');

        if ($due > 0) {
            LookAtWatchedNames::dispatch();
        }

        $this->info("Watched names: {$due} due.");

        return 0;
    }

    $name = LocaleFormat::domainToAscii($typed);
    $tld = $name === null ? null : Tld::query()->where('name', Str::after($name, '.'))->first();

    if ($name === null || $tld === null) {
        $this->error("{$typed} is not a name with an ending in the catalogue.");

        return 1;
    }

    $seen = $lookup->look($tld, [$name => false])[$name];

    if (is_string($seen)) {
        $this->error("Nothing learned about {$name}: {$seen}");

        return 1;
    }

    $this->info(implode(', ', array_filter([
        "{$name}: {$seen->stage->value}",
        $seen->vague ? 'and no more than that can be seen' : null,
        $seen->sure ? null : 'to be confirmed by another look',
        $seen->premium ? 'at a premium price' : null,
        $seen->expiresAt === null ? null : 'expires '.$seen->expiresAt->toDateTimeString().' UTC',
        $seen->freeFrom === null ? null : 'free from '.$seen->freeFrom->toDateTimeString().' UTC',
    ])).'.');

    return 0;
})->purpose('Start looking at the watched names that are due, or look at one name now and print what was seen (P65)');

Schedule::command('names:look')->everyMinute()->withoutOverlapping();

Artisan::command('names:remind', function (WatchReminders $reminders) {
    $result = $reminders->run();
    $this->info(sprintf('Watched names: %d ended, somebody was asked about %d that end soon.', $result['ended'], $result['reminded']));
})->purpose('End the watches whose year is over, and ask customers about those that end soon (P65)');

Schedule::command('names:remind')->dailyAt('08:00')->withoutOverlapping();

Artisan::command('notices:send', function () {
    $work = NoticeSender::hasWork();

    if ($work) {
        SendCustomerNotices::dispatch();
    }

    $this->info($work ? 'Notices: going on.' : 'Notices: nobody is waiting for one.');
})->purpose('Go on sending notices to customers, also to accounts opened since where a notice is about a day to come (P56)');

Schedule::command('notices:send')->everyMinute()->withoutOverlapping();

Artisan::command('webhooks:deliver', function (Deliveries $deliveries) {
    $this->info(sprintf('Webhooks: %d deliveries due.', $deliveries->startDue()));
})->purpose('Try the webhook deliveries again whose next try is due (P74)');

Schedule::command('webhooks:deliver')->everyMinute()->withoutOverlapping();

Artisan::command('portfolio:close', function (DomainMoves $moves, HolderChanges $holders) {
    // A job that died left domains waiting: the run goes on where it stopped.
    $stuck = BulkRun::query()->where('status', BulkRunStatus::Running->value)->where('updated_at', '<', now()->subMinutes(10))->pluck('id');

    foreach ($stuck as $run) {
        WorkThroughBulkRun::dispatch((int) $run);
    }

    $this->info(sprintf('%d offer(s) of domains ran out, %d change(s) of holder ended without a key, %d bulk run(s) go on.', $moves->closeOld(), $holders->closeOld(), $stuck->count()));
})->purpose('End offers of domains nobody answered and changes of holder whose key nobody passed on; restart bulk runs that stopped (P66)');

Schedule::command('portfolio:close')->hourly()->withoutOverlapping();

// Nightly through retention:apply (its zone_history rule); this runs it on its own.
Artisan::command('dns:prune-history', function (DnsHistory $history) {
    $this->info(sprintf('DNS history: %d change(s) past the %d months kept were removed.', $history->prune(), config()->integer('northname.dns.history_months')));
})->purpose('Forget zone changes older than the history keeps (P64)');

Artisan::command('retention:apply {--dry-run : Show what would change, and change nothing}', function (Retention $retention) {
    $dryRun = (bool) $this->option('dry-run');
    $counts = $retention->apply($dryRun);

    foreach ($counts as $rule => $count) {
        $this->line(sprintf('%-18s %d', $rule, $count));
    }

    $this->info(sprintf('%s: %d record(s) %s.', $dryRun ? 'Dry run' : 'Retention', array_sum($counts), $dryRun ? 'would be deleted or anonymised' : 'deleted or anonymised'));
})->purpose('Delete or anonymise personal data past its time, by the rules the privacy policy lists (P57)');

Schedule::command('retention:apply')->dailyAt('04:20')->withoutOverlapping();

Artisan::command('mail:check', function (EmailSettings $email, SmtpProbe $probe) {
    if ($email->mailer() !== 'smtp') {
        $this->warn('Delivery is set to the log only (Settings → Email), so no email leaves this server and there is no SMTP server to check.');

        return 0;
    }

    try {
        foreach ($probe->check($email->smtpHost(), $email->smtpPort(), $email->smtpEncryption(), $email->smtpUsername(), $email->smtpPassword()) as $step) {
            $this->line($step);
        }
    } catch (RuntimeException $exception) {
        $this->error($exception->getMessage());

        return 1;
    }

    $this->info('SMTP works. Nothing was sent.');

    return 0;
})->purpose('Connect to the SMTP server in Settings → Email, start TLS and sign in, without sending anything (P44)');

Artisan::command('mail:test {address} {--locale=en : en, fi or sv}', function (string $address) {
    $locale = Locales::supportedOrNull($this->option('locale')) ?? Locales::default();
    $address = mb_strtolower(trim($address));

    try {
        (new AnonymousNotifiable)->route('mail', $address)->notifyNow((new TestEmail('the command line', (string) app()->environment()))->locale($locale));
    } catch (Throwable $error) {
        $this->error('Not sent: '.MailRecorder::safeError($error));

        return 1;
    }

    $log = MailLog::query()->where('recipient', $address)->latest('id')->first();
    $status = $log === null ? 'not logged' : $log->status->value;
    $id = $log === null || $log->message_id === null ? '' : ', message ID '.$log->message_id;
    $this->info(sprintf('Test email to %s: %s%s.', $address, $status, $id));

    return 0;
})->purpose('Send the test email to an address now, through the delivery in Settings → Email (P44)');
