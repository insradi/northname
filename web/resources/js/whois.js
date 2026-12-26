// The WHOIS lookup (P70, storefront/tools/whois.blade.php): asks the registry from the reader's own browser and fills in the
// record. App\Tools\Whois\WhoisRecord reads the same out of the answers our server gets; keep the two alike.

/** The name of whoever has a role, from their business card (jCard, RFC 7095); nothing where the registry hides it. */
function nameOf(answer, role) {
    const entity = (answer.entities ?? []).find((one) => one?.roles?.includes(role));
    const card = Array.isArray(entity?.vcardArray?.[1]) ? entity.vcardArray[1] : [];

    for (const wanted of ['org', 'fn']) {
        const value = card.find((property) => property?.[0] === wanted && typeof property[3] === 'string' && property[3].trim() !== '')?.[3];

        if (value && !/redacted/i.test(value)) {
            return value.trim();
        }
    }

    return '';
}

/** The day of an event such as "expiration", in the reader's language. */
function dayOf(answer, action, locale) {
    const date = new Date((answer.events ?? []).find((event) => event?.eventAction?.toLowerCase() === action)?.eventDate ?? NaN);

    return Number.isNaN(date.getTime()) ? '' : new Intl.DateTimeFormat(locale.replace('_', '-'), { dateStyle: 'long', timeZone: 'UTC' }).format(date);
}

function line(field, name, meaning) {
    const code = document.createElement('span');
    code.className = 'dom-name';
    code.textContent = name;
    field.append(code);

    if (meaning) {
        const words = document.createElement('span');
        words.className = 'muted';
        words.textContent = ` ${meaning}`;
        field.append(words);
    }

    field.append(document.createElement('br'));
}

function fill(box, answer, words) {
    const field = (name) => box.querySelector(`[data-field="${name}"]`);
    const signed = answer.secureDNS?.delegationSigned;

    field('registrar').textContent = nameOf(answer, 'registrar');
    field('holder').textContent = nameOf(answer, 'registrant');
    field('registered').textContent = dayOf(answer, 'registration', words.locale);
    field('changed').textContent = dayOf(answer, 'last changed', words.locale);
    field('expires').textContent = dayOf(answer, 'expiration', words.locale);
    field('dnssec').textContent = signed === true ? words.signed : signed === false ? words.unsigned : '';

    for (const status of (answer.status ?? []).filter((one) => typeof one === 'string').map((one) => one.trim().toLowerCase())) {
        line(field('statuses'), status, words.statuses[status]);
    }

    for (const server of (answer.nameservers ?? []).map((one) => one?.ldhName).filter((one) => typeof one === 'string')) {
        line(field('nameservers'), server.toLowerCase().replace(/\.$/, ''));
    }

    // The registry's own terms, where the answer names them. Only a web address may become a link.
    const terms = (answer.notices ?? []).find((notice) => /terms/i.test(notice?.title ?? ''))?.links?.find((link) => /^https:\/\//.test(link?.href ?? ''))?.href;

    if (terms) {
        field('terms').href = terms;
        field('terms').hidden = false;
    }
}

async function ask(box) {
    const show = (state) => box.querySelectorAll('[data-state]').forEach((part) => { part.hidden = part.dataset.state !== state; });

    try {
        const response = await fetch(box.dataset.rdap, {
            headers: { Accept: 'application/rdap+json' },
            credentials: 'omit',
            referrerPolicy: 'no-referrer',
            signal: AbortSignal.timeout(12000),
        });
        const answer = response.ok ? await response.json() : null;
        const says = (answer?.status ?? []).map((status) => String(status).toLowerCase());

        // "Not found" is how a registry says that nobody has the name. A few answer that it is free instead.
        if (response.status === 404 || says.includes('free') || says.includes('available')) {
            show('free');
        } else if (answer !== null && (answer.status || answer.events)) {
            fill(box, answer, JSON.parse(box.querySelector('[data-words]').textContent));
            show('record');
        } else {
            show('silent');
        }
    } catch {
        // No answer, or one we may not read.
        show('silent');
    }

    tidy(box);
}

/** What the record doesn't say isn't shown. */
function tidy(box) {
    box.querySelectorAll('[data-record] > div').forEach((pair) => { pair.hidden = pair.querySelector('dd').textContent.trim() === ''; });
}

const record = document.querySelector('[data-rdap]');

if (record) {
    ask(record);
}
