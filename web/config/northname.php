<?php

// This installation's own facts: what the shop is called, its domain and country, and the servers' addresses. They are
// kept in one place only, infra/hosts.conf on the PC; the infra tools put a copy on every host, and it is read here
// when a deploy caches the config. A host without IPv6 has only its IPv4 address.
$hostsFile = (string) env('NORTHNAME_HOSTS_FILE', '/etc/northname/hosts.conf');
$hostsFile = str_starts_with($hostsFile, '/') ? $hostsFile : base_path($hostsFile);
$written = is_readable($hostsFile) ? (string) file_get_contents($hostsFile) : '';
preg_match_all("/^([A-Z0-9_]+)='?([^'\r\n]*)'?$/m", $written, $found);
$hosts = array_combine($found[1], $found[2]);
$addressesOf = fn (string $host): array => array_values(array_filter([$hosts[$host.'_V4'] ?? '', $hosts[$host.'_V6'] ?? '']));

// Zones, certificates and links all hang on the domain, so a server that has the file is never left to guess it.
if ($written !== '' && ($hosts['SHOP_DOMAIN'] ?? '') === '') {
    throw new RuntimeException("{$hostsFile} has no SHOP_DOMAIN. Fill in infra/hosts.conf, then run one of the infra scripts on this host.");
}

$shopName = ($hosts['SHOP_NAME'] ?? '') ?: 'Northname';
$shopDomain = strtolower(($hosts['SHOP_DOMAIN'] ?? '') ?: (parse_url((string) env('APP_URL'), PHP_URL_HOST) ?: 'localhost'));
$appUrl = rtrim((string) env('APP_URL', "https://{$shopDomain}"), '/');

// The shop's own nameservers (P02): the registries set them on new domains unless the order says otherwise, and every
// zone on its DNS (P41) lists them. A shop on a single server has none of their own: it answers for both names (P76).
$nameservers = ["ns1.{$shopDomain}", "ns2.{$shopDomain}"];
$hasNameservers = ($hosts['NS1_V4'] ?? '') !== '';

// No name under .test exists anywhere (RFC 6761). It stands for a shop that has no domain yet: people reach it at its
// address, and there is nothing to have a certificate for.
$hasDomain = ! str_ends_with($shopDomain, '.test');

return [

    /*
     * What the shop is called, its domain and the seller's country (P75): SHOP_NAME, SHOP_DOMAIN and SHOP_COUNTRY in
     * infra/hosts.conf. Customers' texts say `:brand` (App\Support\Brand), and nothing else may name the shop or its
     * domain. "Northname" elsewhere in the code is the software.
     */
    'shop' => [
        'name' => $shopName,
        'domain' => $shopDomain,
        'country' => strtoupper(($hosts['SHOP_COUNTRY'] ?? '') ?: 'FI'),
    ],

    /*
     * Trying the shop out (P76, App\Demo\Demo): with DEMO=yes in infra/hosts.conf the registries, the payments and the
     * emails are made up, and every page says so. Production has no demo, whatever that file says.
     */
    'demo' => [
        'on' => ($hosts['DEMO'] ?? '') === 'yes' && env('APP_ENV', 'production') !== 'production',
        'mail_days' => 30,
    ],

    /*
     * Languages of the storefront, client area and customer emails (P12). The key is the URL prefix and the
     * translation file name; `intl` is the ICU locale for money and date formatting (EUR in Finland and Ireland).
     * The admin panel stays in English.
     */
    'locales' => [
        'en' => ['name' => 'English', 'intl' => 'en_IE'],
        'fi' => ['name' => 'Suomi', 'intl' => 'fi_FI'],
        'sv' => ['name' => 'Svenska', 'intl' => 'sv_FI'],
    ],

    /*
     * Dynadot reseller API (P21). The key and the sandbox switch live in Admin → Settings → Registries.
     * The regular account tier allows one request a second on one thread, and refuses more than one domain per
     * search, so availability is checked one name at a time within a short budget.
     */
    'dynadot' => [
        'url' => 'https://api.dynadot.com/api3.json',
        'sandbox_url' => 'https://api-sandbox.dynadot.com/api3.json',
        'timeout_seconds' => 30,
        'min_interval_ms' => 1000,
        'lock_wait_seconds' => 25,
        'search_budget_seconds' => 3,
        'page_size' => 100,
    ],

    /*
     * OVH (P28), the registry for .ovh and a reseller of many other endings. The application key, secret, consumer
     * key and API host live in Admin → Settings → Registries. Ordering goes through OVH's cart, and the registry
     * answers with tasks that finish later, so those operations wait until `registry:poll-ovh-tasks` sees them done.
     */
    'ovh' => [
        'default_host' => 'https://api.eu.ovhcloud.com/v1',
        'timeout_seconds' => 30,
        // How far OVH's quoted price may differ from the catalogue cost before an order is stopped for staff.
        'price_tolerance_cents' => 100,
        // A cart is only a shopping basket; it is thrown away after this and a new one is made.
        'cart_minutes' => 30,
        'task_poll_minutes' => 60,
        // A registration task that has not finished in this many hours is flagged for staff.
        'task_stale_hours' => 24,
        'low_balance_eur' => 50,
    ],

    'registry' => [
        // A transfer still waiting after this many days is flagged for staff (registry:poll-transfers).
        'transfer_stale_days' => 10,
        // The nameservers every backend sets on a new domain unless the order says otherwise.
        'default_nameservers' => $nameservers,
    ],

    /*
     * Reconciliation with the registries (P43, `registry:reconcile` at 01:30, Admin → Registry → Registry drift). Each
     * queue job asks its registry for this long, then hands the rest to the next job (the default queue's jobs have a
     * minute). A .fi domain waits this long for node's answer before it counts as unreadable. Registries that list
     * their whole account are asked even with no domains here, to find ones Northname doesn't know.
     */
    'reconciliation' => [
        'budget_seconds' => 30,
        'node_timeout_seconds' => 20,
        'list_accounts' => ['dynadot', 'ovh'],
    ],

    /*
     * Transactional email (P44). In these environments email only goes to Settings → Email → "Deliver only to" (an
     * empty list delivers nothing); everything else is kept in the mail log as held. Staging holds copies of
     * customers, who must never hear from it.
     */
    'mail' => [
        'restricted_environments' => ['staging'],
        // Amazon SES's mailbox simulator: bounce@, complaint@ and success@ answer as mailboxes do, for tests.
        'simulators' => ['simulator.amazonses.com'],
    ],

    /*
     * DNS hosting (P41): customers' zones on Northname's own nameservers. The records live in this database
     * (dns_records) and a queued job makes the provider match them, so nothing waits on the provider while a page
     * loads. PowerDNS on server is the hidden primary; ns1 and ns2 take every zone from the catalog zone and drop it
     * when it leaves (infra/scripts/05, 06). PDNS_API_KEY is a bootstrap value in the shared .env, written by
     * infra/scripts/21-dns-hosting.sh. The provider is kept per zone, so moving to Bunny DNS later means a new default
     * here and the zones published there.
     */
    'dns' => [
        'provider' => env('DNS_PROVIDER', 'powerdns'),
        'nameservers' => $nameservers,
        // Where the DNSSEC check asks directly whether ns1 and ns2 already serve a zone's key.
        'nameserver_addresses' => array_values(array_filter($hasNameservers ? [$hosts['NS1_V4'], $hosts['NS2_V4'] ?? ''] : [$hosts['SERVER_V4'] ?? ''])),

        'powerdns' => [
            'url' => env('PDNS_API_URL', 'http://127.0.0.1:8081/api/v1'),
            'api_key' => env('PDNS_API_KEY'),
            'server' => 'localhost',
            'catalog' => 'catalog.northname.invalid',
            'tsig_key' => 'northname-xfr',
            // Staging and production share one PowerDNS: each marks its zones and leaves any other zone alone.
            'account' => 'northname-'.env('APP_ENV', 'production'),
            'soa_primary' => $nameservers[0],
            'soa_hostmaster' => "hostmaster.{$shopDomain}",
            'timeout_seconds' => 15,
        ],

        // Never created, changed or deleted by the app, whoever holds the domain: the shop's own zones.
        'reserved_zones' => [$shopDomain, 'catalog.northname.invalid'],

        'default_ttl' => 3600,
        // The choices the record form offers, in seconds.
        'ttls' => [300, 1800, 3600, 14400, 43200, 86400],
        'max_records' => 500,
        // Every change to a zone is kept this long in its history (P64), and can be undone meanwhile.
        'history_months' => 12,

        // What a new zone starts with besides Northname's NS records: the domain sends and receives no email until
        // the customer sets email up (RFC 7505 null MX, SPF, DMARC), so nobody can send mail in its name meanwhile.
        'default_records' => [
            ['name' => '@', 'type' => 'MX', 'value' => '0 .'],
            ['name' => '@', 'type' => 'TXT', 'value' => 'v=spf1 -all'],
            ['name' => '_dmarc', 'type' => 'TXT', 'value' => 'v=DMARC1; p=reject;'],
        ],

        'dnssec' => [
            // After signing, the DS record goes to the registry only once ns1 and ns2 serve the key and this long has
            // passed, so no resolver holds an answer the new chain of trust would call bogus.
            'publish_after_minutes' => 60,
            // After the registry removes the DS record, resolvers may still hold it this long (a day at most at the
            // registries we use); only then is the zone unsigned.
            'unsign_after_hours' => 48,
            // Staff hear about a zone whose key the nameservers still don't serve after this long.
            'stuck_after_hours' => 6,
        ],

        /*
         * Domain Connect (P63): services set up their records in a customer's zone after the customer agrees. Every
         * zone publishes `_domainconnect` with `api_url` (without its scheme), where a service reads a domain's
         * settings and asks whether its template is supported; the customer agrees at `sync_ux_url`, in the client
         * area. Only templates staff have imported and approved (Admin → DNS → Domain Connect templates) are used.
         */
        'domain_connect' => [
            'enabled' => (bool) env('DOMAIN_CONNECT_ENABLED', true),
            'provider_id' => $shopDomain,
            'provider_name' => $shopName,
            'api_url' => $appUrl.'/domainconnect',
            'sync_ux_url' => $appUrl.'/account/domain-connect',
            // Where a service links customers to manage a domain's DNS; Domain Connect fills in %domain%.
            'control_panel_url' => $appUrl.'/account/domains/%domain%/dns',
            // The popup a service opens for the consent page, in pixels.
            'width' => 750,
            'height' => 750,
            // A service's public key, read from its DNS, is used this long before it is read again.
            'key_cache_minutes' => 10,
            // Where staff import templates from: only files at a fixed commit of this repository.
            'template_source' => 'https://raw.githubusercontent.com/Domain-Connect/Templates/',
        ],
    ],

    /*
     * Domain health check (P64): delegation, nameservers, DNSSEC, website, certificate, email records and expiry,
     * every night and when a customer asks. Nameservers are asked directly with dig, DNSSEC is validated by delv from
     * the root's key, and certificates are looked at the way a browser does. Findings are stored as codes and facts
     * and worded when shown (App\Health\HealthTexts).
     */
    'health' => [
        // The nightly run (02:40) spreads the checks over this many minutes, and skips domains checked more recently
        // than `fresh_hours`, such as one a customer just asked about.
        'spread_minutes' => 180,
        'fresh_hours' => 20,
        // One check stays inside a queue job's minute; what it can't get to in time is reported as not checked.
        'budget_seconds' => 45,
        // How often a customer can ask for a check of one domain.
        'on_demand_seconds' => 120,
        'certificate_warning_days' => 14,
        'expiry_warning_days' => 30,
        'expiry_problem_days' => 7,
    ],

    /*
     * The .ax registry (P23) has no API: staff do the work by hand at portal.whois.ax, guided by the task queue in
     * Admin → Registry → .ax tasks. Availability, expiry dates and nameservers are read from the public whois
     * service instead, which is the only thing about .ax that can be asked automatically.
     */
    'ax' => [
        'portal_url' => 'https://portal.whois.ax/',
        'whois_host' => 'whois.ax',
        'whois_port' => 43,
        'whois_timeout_seconds' => 8,

        // The whois service is a courtesy, not an API: one query a second, and a search gives up after the budget.
        'whois_min_interval_ms' => 1000,
        'whois_budget_seconds' => 4,
        'whois_cache_seconds' => 300,

        // How the registrar's name appears in whois for our own domains: the shop's name. A domain held by anyone else
        // counts as "not in our account", so a repeated registration is never mistaken for one that already went
        // through.
        'registrar_name' => $shopName,

        // How long a task may take is set in Admin → Settings → Registries (default 24 h). Once a task is
        // overdue, staff are reminded this often.
        'reminder_every_hours' => 12,
    ],

    'pricing' => [
        // The margin report warns below this share of the price (0.10 = 10 %). The price calculator already keeps
        // each rule's own minimum margin, so this is about margins that are thin, not broken.
        'thin_margin_share' => 0.10,
    ],

    /*
     * Checkout (P30). An unpaid order and its payment request expire after payment_hours (bank transfers use the
     * payment term in Admin → Settings → Payments instead). Agreements: what a customer accepts for an order, by
     * registry. Our own texts (resources/legal) carry their version themselves; change the version here whenever one of
     * the others changes. Acceptances store version and address.
     */
    'checkout' => [
        'payment_hours' => 24,
        // How long an order waits for the registries to say that every name in it is free. Dynadot answers one a second.
        'availability_seconds' => 40,
        // Of that, for asking whether the names that move to us are somebody's at all.
        'transfer_check_seconds' => 10,
        'agreements' => [
            'our_terms' => ['applies_to' => 'all', 'document' => 'terms'],
            'dynadot_terms' => ['applies_to' => 'dynadot', 'url' => 'https://www.dynadot.com/terms-of-use', 'version' => '2026-10-02'],
            'icann_registrant_rights' => ['applies_to' => 'dynadot', 'url' => 'https://www.icann.org/resources/pages/benefits-2013-09-16-en', 'version' => '2013-09-16'],
            'ovh_terms' => ['applies_to' => 'ovh', 'url' => 'https://www.ovhcloud.com/en/terms-and-conditions/contracts/', 'version' => 'as-published-2026-09-24'],
            'traficom_fi' => ['applies_to' => 'fi_epp', 'url' => 'https://traficom.fi/en/regulations/regulation-68-domain-names', 'version' => 'M68-2025-08-18'],
            'ax_regulation' => ['applies_to' => 'ax_manual', 'url' => 'https://whois.ax/app/uploads/2025/05/domain-name-regulation-68.pdf', 'version' => 'M68-whois.ax-2025-05'],
            // We start at once although the 14 days run, and the right of withdrawal ends when the work is done (P50).
            'start_now' => ['applies_to' => 'all', 'document' => 'refunds', 'section' => 'withdrawal'],
        ],
    ],

    /*
     * The legal texts (P50, resources/legal). Until a lawyer has checked them, every page says it is a draft.
     */
    'legal' => [
        'reviewed' => false,
    ],

    /*
     * Promo codes (P71, Admin → Catalogue → Promo codes).
     */
    'promotions' => [
        // Codes can be guessed: so many tries a minute from one address.
        'tries_per_minute' => 10,
    ],

    /*
     * Credit for customers who bring others (P71, App\Invitations). Whether there is any, and how much, is in Admin →
     * Settings → Billing.
     */
    'invitations' => [
        // How long the new customer's order has to stay paid.
        'hold_days' => 30,
        // How long a new account has for an order that counts.
        'months' => 12,
        // From here on a person looks at each further one.
        'most_a_year' => 50,
    ],

    /*
     * Account credit (P31). Customers add credit with a payment method that supports it (bank transfer for now);
     * refunds of failed registrations and overpayments also land here.
     */
    'credit' => [
        'top_up_min_cents' => 1000,
        'top_up_max_cents' => 100000,
    ],

    'storefront' => [
        // Listed first in search results and the price table, in this order.
        'featured_tlds' => ['fi', 'ax', 'com', 'net', 'org', 'eu', 'io', 'dev', 'shop'],
        'searches_per_minute' => 30,
        'availability_cache_seconds' => 60,
        'guest_cart_days' => 7,

        /*
         * Searching a catalogue of several hundred endings (P29). Dynadot answers one name a second, so a search
         * shows a page at a time and fills the answers in as they arrive rather than making the customer wait for
         * the lot. "More endings" asks for the next page.
         */
        'search_page_size' => 12,
        // How many polls a search may make before the endings still unanswered are called "try later".
        'search_max_polls' => 15,
        'endings_cache_seconds' => 300,
    ],

    /*
     * The guides and the page of each ending (P70, App\Guides).
     */
    'guides' => [
        // Endings anybody can register, as their registries say. For the others the page says that the registry decides.
        'open_to_anyone' => ['com', 'net', 'org', 'info', 'biz', 'xyz', 'app', 'dev', 'page', 'new', 'online', 'shop', 'site', 'store', 'io', 'co', 'me', 'tv', 'cc'],
        // Endings browsers open over HTTPS only: in Chromium's preload list with everything below them (read 2026-12-24).
        'https_only' => ['app', 'boo', 'channel', 'dad', 'day', 'dev', 'esq', 'foo', 'ing', 'meme', 'mov', 'new', 'nexus', 'phd', 'prof', 'rsvp', 'zip'],
    ],

    /*
     * The free tools (P70, App\Tools): DNS, DNSSEC, email records and WHOIS, for anyone, without signing in. Each look-up keeps
     * a worker of the website busy and asks other people's servers.
     */
    'tools' => [
        // For one visitor: an IPv4 address, or the network of an IPv6 one.
        'per_minute' => 20,
        'per_day' => 300,
        // For everybody together, at the same moment.
        'at_once' => 5,
        // How long one look-up may go on before it says what it has.
        'budget_seconds' => 12,
        // Questions to a registry that we ask ourselves, for everybody together: [a minute, an hour], for each registry. The
        // name watch asks some of them too, and Traficom takes 60 a minute and 600 an hour.
        'asked_by_us' => [20, 300],
        // Of the RDAP servers for the endings sold here, these don't let a web page ask them (tested 2026-12-24: 132 of 141 do),
        // so we do. None of them is among those left out by the name watch.
        'rdap_by_us' => [
            'rdap.fi', 'rdap.nic.as', 'rdap.kenic.or.ke', 'rdap.nic.cx', 'rdap.nic.cv', 'rdap.nic.ml', 'rdap.nic.net.ng', 'rdap.nic.xn--p1acf',
            'rdap.registry.ec',
        ],
    ],

    /*
     * Watching a taken name (P65, App\NameWatch, `names:look` every minute). Customers have us look at names somebody else
     * has, once a night, and hear when one expires, is given up, is being deleted or is free. How many an account may
     * watch is in Settings → Registries.
     */
    'name_watch' => [
        // A watch ends after so many months unless the customer goes on with it. They are asked this many days before.
        'months' => 12,
        'remind_days' => 14,
        // Names an account may add in a day: each of them is a question to a registry at once.
        'adds_per_day' => 100,

        // The nightly looks are spread over these hours, UTC, when customers search and order least.
        'quiet_from' => 22,
        'quiet_hours' => 6,
        // How long one queue job goes on before it leaves the rest to the next.
        'run_seconds' => 20,

        /*
         * How often each source is asked at most: [questions a minute, questions an hour], evenly spread. Searches, orders
         * and renewals come on top, so each is a small share of what the source allows.
         */
        'budgets' => [
            // Our own connections. Traficom takes 30 EPP messages a minute and the worker sends 25 (a question has several
            // names in it); whois.ax and Dynadot take one request a second from the whole app.
            'fi_epp' => [4, 120],
            'ax_manual' => [10, 300],
            'dynadot' => [15, 600],
            'ovh' => [10, 300],
            // The registries' public RDAP servers, all together and each of them. Traficom's says how much it takes: 60 a
            // minute, 600 an hour. The others only say that it must not be a high volume.
            'rdap' => [20, 600],
            'rdap_server' => [10, 200],
        ],

        // Which RDAP server knows which ending: IANA's list.
        'rdap_servers' => 'https://data.iana.org/rdap/dns.json',

        /*
         * RDAP servers that aren't asked: their terms forbid keeping or using even a single answer. The terms stand in the
         * answers themselves, and those of every server for an ending Dynadot sells were read on 2026-12-23; the others
         * forbid high volume or say nothing. For these endings our own connection says whether a name is free, and
         * customers see no dates.
         */
        'rdap_left_out' => [
            'rdap.centralnic.com', 'rdap.gmoregistry.net', 'rdap.nominet.uk', 'rdap.norid.no', 'rdap.register.si',
            'rdap.nic.ad', 'rdap.nic.bayern', 'rdap.nic.berlin', 'rdap.nic.bzh', 'rdap.nic.cat', 'rdap.nic.eus', 'rdap.nic.gdn',
            'rdap.nic.museum', 'rdap.nic.nrw', 'rdap.nic.ovh', 'rdap.nic.paris', 'rdap.nic.quebec', 'rdap.nic.scot', 'rdap.nic.tel',
            'rdap.nic.tube', 'rdap.nic.xn--80asehdb', 'rdap.nic.xn--80aswg', 'rdap.nic.xn--mgbab2bd',
        ],
    ],

    /*
     * Renewals and expiry (P42, App\Renewals, `domains:renewals` hourly). Reminders go out this many days before a
     * domain expires, and once more in the last week before an expired domain is lost for good. Automatic renewal
     * pays from account credit this many days before expiry, per registry: Traficom and Dynadot renew at once, OVH
     * finishes a renewal later as a task, and an .ax renewal is done by hand, so it starts earliest. The grace and
     * redemption periods come from each ending in the catalogue (tlds.grace_period_days, redemption_period_days).
     */
    'renewals' => [
        'reminder_days' => [60, 30, 7, 1],
        'last_chance_days' => 7,
        'lead_days' => ['fi_epp' => 14, 'dynadot' => 14, 'ovh' => 14, 'ax_manual' => 21],
        'default_lead_days' => 14,
    ],

    /*
     * The client area (P40): where customers manage their domains, orders, credit and team.
     */
    'client_area' => [
        // "Expires soon" on the overview and in the domain list.
        'expiring_days' => 60,
        'per_page' => 25,
        // How far ahead a domain can be renewed: registries stop at ten years from today.
        'max_years_ahead' => 10,
        // What each registry takes. More would be cut off without a word (OVH keeps five, Dynadot thirteen).
        'max_nameservers' => ['fi_epp' => 10, 'ax_manual' => 5, 'dynadot' => 13, 'ovh' => 5],
    ],

    /*
     * Doing one thing to many domains, moving domains between accounts here, changing their holder, and transfers in from
     * other registrars (P66, App\Portfolio).
     */
    'portfolio' => [
        // Domains in one go.
        'bulk_most' => 200,
        // Lines in one pasted list of domains and transfer codes.
        'transfer_most' => 100,
        // An offer of domains to another account is good for so long. Each is an email to whoever the giver names, so there
        // are only so many a day: from one account, and to one address.
        'offer_days' => 14,
        'offers_a_day' => 20,
        'offers_to_one_a_day' => 5,
        // Traficom's key for a change of holder works for a month (registrar guide 1.6). A domain can be on its way to so
        // many new holders in a day.
        'holder_key_days' => 30,
        // Traficom says within seconds whether a key is right, and whoever typed it waits so long to hear it.
        'holder_answer_seconds' => 10,
        'holder_changes_a_day' => 5,
        // A choice of domains nobody did anything with is forgotten after this.
        'draft_days' => 7,
    ],

    /*
     * The customer API (P74, App\Api): /api/v1, with tokens customers make in the client area. What each call takes and gives
     * is in App\Api\Spec\Endpoints; /developers tells customers about these limits.
     */
    'api' => [
        // Calls a minute: with one token, and with all tokens of an account together.
        'calls_per_token' => 120,
        'calls_per_account' => 300,
        // Of those, for an account, what costs more: an order asks every registry again whether its names are free, and each
        // reading of a transfer key is an email to the owners. Checking names has the shop's own search budget
        // (`storefront.searches_per_minute`).
        'budgets' => ['orders' => 10, 'transfer_keys' => 5],
        // Calls with a wrong token from one address before it has to wait.
        'wrong_tokens_per_minute' => 30,
        'page_size' => 25,
        'max_page_size' => 100,
        // The registries are asked about every name of an order while the caller waits (`checkout.availability_seconds`).
        'domains_per_order' => 20,
        // The answer to a write is kept so long for the same Idempotency-Key.
        'idempotency_hours' => 24,
        'tokens_per_account' => 50,
        'addresses_per_token' => 20,
        // Addresses a token was used from that are remembered, and how many new ones the owners hear about in a day.
        'known_addresses' => 50,
        'address_alerts_per_day' => 5,
    ],

    /*
     * Webhooks (P74, App\Api\Webhooks): what happens in an account, told to an address the customer names.
     */
    'webhooks' => [
        'per_account' => 10,
        // How long the other server has to answer.
        'timeout_seconds' => 10,
        // Only these, so that nobody has us knock on other doors.
        'ports' => [443, 8443],
        // Seconds between the tries: nine in just under a day.
        'retry_after' => [60, 300, 900, 3600, 7200, 14400, 28800, 28800],
        // A webhook where nothing has got through for so long is switched off.
        'switch_off_after_days' => 3,
        // After a new secret is made, the old one signs too for so long.
        'old_secret_hours' => 24,
    ],

    /*
     * Hijack protection and account recovery (P49).
     */
    'security' => [
        // Registries whose API reports transfers away and lets us deny them (gTLDs wait five days at the losing
        // registrar). .fi and .ax move only with a transfer key, so revealing the key is their alert.
        'transfer_away_backends' => ['dynadot'],
        // How long the deny link in an alert works: after five days the registry lets the transfer through anyway.
        'deny_link_days' => 5,
        // An account can make sensitive changes wait this long, unless every owner confirms sooner.
        'change_delay_hours' => 24,
        // A staff-guided two-factor recovery waits this long, with notices to every email on the accounts.
        'recovery_wait_hours' => 72,
    ],

    /*
     * Internal API for the EPP worker on node (P24), reachable only through the WireGuard tunnel.
     * NODE_API_SECRET is a bootstrap value in the shared .env, written by infra/scripts/13-node-api.sh.
     * Protocol: docs/node-protocol.md and the JSON Schemas in /protocol.
     */
    'node_api' => [
        'secret' => env('NODE_API_SECRET'),

        // FastCGI parameter that only the internal nginx vhost sets: the public sites can't reach the API.
        'internal_marker' => 'NORTHNAME_NODE_API',

        'max_clock_skew_seconds' => 300,
        'lease_seconds' => 120,
        'max_lease_attempts' => 3,
        'max_long_poll_seconds' => 25,
        // Traficom allows 30 EPP messages a minute and the worker stays at 25, so in a burst a job can wait up to a
        // minute for its turn (seen in the P27 acceptance run). Must stay below RunRegistryOperation::$timeout (80 s).
        'operation_timeout_seconds' => (int) env('NODE_OPERATION_TIMEOUT', 70),
        'check_timeout_seconds' => 8,
        'poll_interval_ms' => 200,
        'heartbeat_stale_minutes' => 5,
        // Only a .fi registrar has node. Without one (no NODE_V4 in infra/hosts.conf) nothing watches or asks for it.
        'in_use' => ($hosts['NODE_V4'] ?? '') !== '',
    ],

    /*
     * The service box (P60): a small server of its own for web forwarding, parked pages and incoming mail, so the app's
     * server never hosts customers' traffic or takes mail. The box calls /internal/box/v1/sync every half minute, through
     * a WireGuard link of its own: it says how it is, and gets its configuration files when they have changed
     * (App\ServiceBox; the agent is service-box/agent.php, installed by infra/scripts/15 and 16). BOX_API_SECRET is a
     * bootstrap value in the shared .env.
     */
    'service_box' => [
        'secret' => env('BOX_API_SECRET'),
        'internal_marker' => 'NORTHNAME_BOX_API',
        'max_clock_skew_seconds' => 300,
        // Optional: without BOX_V4 in infra/hosts.conf there is no box, and nothing offers what it would do.
        'in_use' => ($hosts['BOX_V4'] ?? '') !== '',
        // Where a name must lead before a certificate is asked for. Two boxes while one is being replaced.
        'addresses' => [...$addressesOf('BOX'), ...$addressesOf('BOX_SPARE')],
        // The box in use: where forwarded and parked names are led when their zone is published (P61).
        'published' => $addressesOf('BOX'),
        // The box's own names (05-powerdns-primary.sh publishes them).
        'hosts' => ['forwarding' => "fwd.{$shopDomain}", 'parking' => "park.{$shopDomain}", 'mail' => "mx1.{$shopDomain}"],
        // Without a call for this long, it counts as gone.
        'stale_minutes' => 5,
        // Certificates renew themselves 30 days before they end. This close to it, renewal is broken.
        'certificate_days' => 14,
        // As many messages that wait for over an hour mean that forwarded mail (P62) doesn't leave at all.
        'late_messages' => 10,
    ],

    /*
     * Web forwarding and parked pages (P61, App\Forwarding), served by the service box.
     */
    'forwarding' => [
        // How long resolvers keep where a forwarded or parked name leads, in seconds: a change is seen within minutes.
        'ttl' => 300,
        'max_per_domain' => 25,
        // Characters in the address visitors are sent to.
        'max_target_length' => 1000,
        // "Write to the owner" on the page of a domain for sale: no captcha, so few in a day for each domain and from
        // each address, and nothing that is sent faster than a person writes.
        'messages_per_domain_per_day' => 20,
        'messages_per_email_per_day' => 5,
        'max_message_length' => 2000,
        'min_form_seconds' => 3,
    ],

    /*
     * Email forwarding (P62, App\MailForwarding), done by the service box. How many addresses and messages a domain may
     * have, and which lists the spam filter asks, is in Settings → Email forwarding.
     */
    'mail_forwarding' => [
        // Forwarded messages leave from this name, at the domain of Settings → Email → From address; bounces come back to
        // the other one.
        'sender' => 'forwarded',
        'bounces' => 'bounces',
        // At the shop's own domain, these come to the app: the support queue, and abuse@ to the abuse reports.
        'shop_addresses' => ['support', 'abuse', 'postmaster', 'hostmaster', 'security'],
        // Mailboxes one address may go to.
        'max_destinations' => 5,
        // A new mailbox gets a link to say yes. No stranger is asked more often than this in a day, by whichever customer,
        // and an account can't have more than so many waiting.
        'confirmations_per_day' => 3,
        'max_unconfirmed' => 10,
        // What customers see of what became of their mail.
        'log_days' => 30,
        'log_shown' => 50,
        // Forwarding on what nobody wants harms the delivery of everybody's mail. A mailbox is paused at its first refusal
        // for good, after this many others in a day, or this many marked as spam in a month; an address when, in a day, this
        // many of its messages looked like spam and they were more than this share.
        'bounces_to_pause' => 5,
        'complaints_to_pause' => 3,
        'spam_to_pause' => 30,
        'spam_share_to_pause' => 0.6,
    ],

    /*
     * What Northname itself must renew or pay (P55, Admin → Our renewals). These are found by `own-renewals:check`;
     * staff add the rest (registrar fees, servers, API keys) by hand.
     */
    'own_renewals' => [
        // The shop's own domain, read from its registry's whois.
        'domains' => $hasDomain ? [$shopDomain] : [],
        'whois_servers' => ['fi' => 'whois.fi'],
        // The certificates the web server shows, by host name. An address instead of null skips the lookup.
        'tls_hosts' => $hasDomain ? [$shopDomain => null, "staging.{$shopDomain}" => null] : [],
        // Zones whose signatures ns1 and ns2 must keep serving fresh.
        'dnssec_zones' => $hasDomain && $hasNameservers ? [$shopDomain] : [],
        'dnssec_nameservers' => $nameservers,
        // Public copies of the EPP client certificates uploaded to Traficom (from docs/traficom/certs).
        'epp_certificates' => resource_path('certificates'),
        // Reminders, in days before the due date; 0 is the day itself and after. Things that renew themselves
        // (Let's Encrypt, DNSSEC signatures) warn only once they are late: OwnRenewalCategory::remindDays().
        'remind_days' => [60, 30, 7, 0],
    ],

    /*
     * Abuse reports and suspension (P48, Admin → Abuse).
     */
    'abuse' => [
        // Hours staff have to review a report. 24 for authorities is ICANN's (RAA 3.18.2); the others are Northname's
        // own, since neither Dynadot's reseller agreement nor Traficom's rules set any (P53).
        'review_hours' => [
            'authority' => 24,
            'csam' => 24,
            'phishing' => 24,
            'malware' => 24,
            // The law's limit for answering is 72 hours (Act 917/2014 § 170 point 10): review well inside it.
            'data_request' => 48,
            'default' => 72,
        ],
        // A report nobody has taken by its deadline reminds staff again this often.
        'remind_every_hours' => 6,
        // How long the holder has to answer a notice before the domain is suspended.
        'holder_reply_hours' => 48,
        // A form sent faster than this is a robot's.
        'min_form_seconds' => 3,
        // Where child sexual abuse material is reported: shown on the form and in the receipt.
        'csam_hotlines' => [
            'fi' => 'https://www.nettivihje.fi/',
            'international' => 'https://www.inhope.org/EN/articles/find-your-hotline',
        ],
    ],

    /*
     * The server as a whole (P04). Both environments run on one server; the one that runs the app in production
     * (staging until production's first release) owns what belongs to the server: the backups and the server-wide
     * checks. Settings → Backups of that environment drive the backups.
     */
    'server' => [
        // The address registries see Northname's calls come from (Dynadot must allow it).
        'address' => $hosts['SERVER_V4'] ?? null,
        // Production runs the app once its current release has this file (until then: the placeholder).
        'production_artisan' => env('NORTHNAME_PRODUCTION_ARTISAN', '/srv/northname/production/current/artisan'),
    ],

    /*
     * Off-site backups (P04, Admin → System → Backups). The root timer on server (infra/scripts/22-backups.sh) asks
     * `backup:next-task` every five minutes and does the work; settings live in Settings → Backups.
     */
    'backups' => [
        // A backup older than this, while backups are on, alerts staff.
        'max_age_hours' => 26,
        // How often the restore is checked: the backup's databases imported into scratch databases.
        'restore_check_days' => 30,
        // A run the server took and never reported back on for this long is stuck.
        'stuck_after_hours' => 3,
        // A request staff made that nothing on the server picked up for this long means the timer isn't running.
        'unclaimed_after_minutes' => 20,
    ],

    /*
     * Monitoring (P04, Admin → System → Monitoring): `monitor:check` every five minutes, alerts by email to
     * Settings → Email → "Monitoring alerts to" and in the admin.
     */
    'monitoring' => [
        // It can't notice its own end, so others look from outside (P56, outside/watch.sh): they ask whether it has run this
        // lately, and it wants to be looked at at least this often.
        'pulse_minutes' => 15,
        'outside_silent_minutes' => 30,
        // A problem still there after an alert is emailed again this often; its end is emailed too.
        'remind_hours' => 6,
        // Free space on server's disk (every path's filesystem; on server they are one).
        'disk_paths' => ['/'],
        'disk_warning_percent' => 20,
        'disk_failing_percent' => 10,
        'disk_failing_gb' => 5,
        // The sites and the addresses each is asked at, from server itself. Production on its public addresses;
        // staging only at 127.0.0.1, the one address its password doesn't cover.
        'websites' => $hasDomain ? [
            "https://{$shopDomain}/up" => $addressesOf('SERVER'),
            "https://staging.{$shopDomain}/up" => ['127.0.0.1'],
        ] : ["http://staging.{$shopDomain}/up" => ['127.0.0.1']],
        'timeout_seconds' => 5,
        // The public nameservers, over IPv4 and IPv6. Their IPv6 addresses are reached through the upstream gateway,
        // so this also notices when the gateway pin (infra/scripts/09-ipv6-gateway.sh) stops working.
        'dns_zone' => $shopDomain,
        'nameservers' => $hasNameservers ? [
            $nameservers[0] => $addressesOf('NS1'),
            $nameservers[1] => $addressesOf('NS2'),
        ] : [$nameservers[0] => $addressesOf('SERVER')],
        // The EPP worker may be cut off from Traficom for this long before staff are told.
        'epp_error_minutes' => 60,
        // A job waiting longer than this in any queue means the workers can't keep up or are stuck.
        'queue_wait_seconds' => 900,
        // Days before expiry that need someone: a TLS certificate renews itself at 30, so 14 means renewal is broken;
        // an EPP client certificate is renewed by hand (infra/scripts/14); DNSSEC signatures normally have 7 to 14.
        'certificate_days' => 14,
        'epp_certificate_days' => 30,
        'signature_days' => 5,
        // What root sees on server, written every minute by northname-facts (infra/scripts/22-backups.sh).
        'facts_file' => env('NORTHNAME_FACTS_FILE', '/var/lib/northname/monitor/facts.json'),
        'facts_max_age_minutes' => 10,
        // WireGuard renews its handshake every two minutes while node's keepalive runs.
        'wireguard_handshake_seconds' => 180,
    ],

    /*
     * Admin notifications by email, to each staff member's own address (P56, App\StaffMail): what they haven't seen in the admin
     * within the first of these goes out, all in one email, and not another one within the second unless it is urgent.
     */
    'staff_mail' => [
        'wait_minutes' => 5,
        'every_minutes' => 30,
    ],

    /*
     * Recovery drills (P56, docs/runbooks/drills.md): how often to rebuild the shop from its backup, for practice. Our renewals
     * reminds of it.
     */
    'drills' => [
        'every_months' => 6,
    ],

    /*
     * Support (P58, Admin → Support): requests from the client area, the public form and email, answered by staff.
     */
    'support' => [
        // How soon staff answer: the acknowledgement says so, and a request waiting longer reminds staff.
        'response_hours' => 24,
        // A request past its answer time reminds staff again this often.
        'remind_every_hours' => 6,
        // An answered request nobody writes to for this long closes by itself; writing again opens it.
        'close_after_days' => 14,
        // The public form: sent faster than this is a robot's (routes/web.php limits each address as well).
        'min_form_seconds' => 3,
        // New requests from one email address in a day, through the public form or by email. The form refuses more,
        // and only these many get an acknowledgement, so nobody can flood someone else's mailbox through us.
        'requests_per_email_per_day' => 3,
        // Withdrawals from a contract (P50) are never turned away lightly: the law gives the customer this way.
        'withdrawals_per_email_per_day' => 10,
        // How long the conversation link in an email to someone without an account works.
        'guest_link_days' => 30,
        // Characters in one message.
        'max_message_length' => 10000,
    ],

    /*
     * Notices to every customer (P56, App\Notices, Admin → Support → Notices).
     */
    'notices' => [
        // How many days before the day customers must have it: what the terms promise for a change of theirs (section 15) and for
        // something free that ends (10), and the law for a registrar that closes down (Act 917/2014 § 165; terms, 14).
        'least_days' => ['terms' => 30, 'feature' => 30, 'closing' => 14],
        // Emails a minute: well below what a mail provider takes, because orders and reminders go out beside them.
        'per_minute' => 60,
        // How long one queue job goes on before it leaves the rest to the next.
        'run_seconds' => 45,
        // How many of the latest the client area shows.
        'shown_in_account' => 5,
    ],

    /*
     * How long personal data is kept (P57). `retention:apply` enforces every rule nightly (App\Privacy\RetentionRules),
     * and the privacy policy's table is drawn from the same rules, so the two can't disagree. Each period says why.
     */
    'retention' => [
        // After a customer closes their account: time to finish anything on its way, well inside the month GDPR allows.
        'closed_account_days' => 30,
        // A cart nobody touched this long is abandoned; its prices would be out of date anyway.
        'cart_days' => 30,
        // Names a customer had us watch, once the watch has ended: long enough to see how, and to start it again (P65).
        'ended_watch_days' => 30,
        // Who invited whom, once it is settled (P71): long enough for questions about the credit.
        'invitation_months' => 12,
        // A .fi holder's identity code or birth date, after their last .fi domain left or their order ended. Traficom
        // needs it while the domain is with us; Northname processes it for Traficom (registrar guide 2.8).
        'identity_data_days' => 30,
        // Holder details no domain or order uses any more, except the account's saved holder.
        'unused_holder_months' => 12,
        // IP addresses in the security log, sign-ins and the report form: long enough to look into misuse.
        'ip_months' => 12,
        // The address terms were accepted from and why an order was checked for fraud: the claims period (3 years,
        // Act on the limitation of debts 728/2003).
        'order_evidence_years' => 3,
        // The security log: the claims period.
        'audit_log_years' => 3,
        // Registry work, the registries' notices, reconciliation and the yearly holder-details checks: the claims
        // period, and proof that the checks were made (ICANN's WDRP).
        'domain_record_years' => 3,
        // Closed abuse reports, with the reporter's details: ICANN asks registrars for two years (RAA 3.18.3).
        'abuse_report_years' => 2,
        // Support conversations, after they closed: what was asked and answered, for the claims period (P58).
        'support_request_years' => 3,
        // Two-factor recoveries, changes that waited for the owners, transfers away, after they ended.
        'security_record_years' => 2,
        // The mail log and addresses that bounce: proof of the notices the rules require (ERRP, WDRP).
        'email_record_years' => 2,
        // Which account was told a notice to every customer, and at which address (P56): proof that a change of the terms was
        // announced in time, for the claims period.
        'notice_record_years' => 3,
        // Failed background tasks, payment-gateway notifications and staff alerts.
        'technical_record_days' => 90,
        // nginx's log, pages and addresses only: Debian's logrotate keeps fourteen days beside today's.
        'web_log_days' => 15,
        // What webhooks were told, with whether it arrived (P74): long enough to find out why something is missing.
        'webhook_log_days' => 30,
        // Invoices, payments and the rest of the bookkeeping: 10 years after the end of the year, the longest the
        // Accounting Act (1336/1997, 2:10) asks for (proposed: vouchers alone need 6; ask the accountant).
        'billing_years' => 10,
    ],

];
