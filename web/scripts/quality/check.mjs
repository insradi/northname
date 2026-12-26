#!/usr/bin/env node
/**
 * P72: accessibility (WCAG 2.2 AA) and page-weight checks, run in CI before anything is deployed.
 *
 *   node scripts/quality/check.mjs http://127.0.0.1:8123
 *
 * Every page is opened twice, in light and in dark mode, and checked with axe-core. A serious or critical finding
 * fails the push; smaller ones are printed so they can be fixed. Each page is also weighed: bytes over the wire,
 * number of requests, DOM size, and whether anything was loaded from another host (nothing may be). And nothing on a page may be
 * something our policy for browsers stops (SecurityHeaders, P51): what works without the policy would be dead with it. No page is wider
 * than the narrowest phone, and the menu that a phone has there leads everywhere (P73).
 *
 * Several pages are checked at the same time (QUALITY_LANES, default 4), each in a window of its own. The server
 * needs as many workers (PHP_CLI_SERVER_WORKERS).
 *
 * The browser is Debian's chromium (infra/scripts/17-ci-browser.sh); no browser is ever downloaded. playwright-core
 * steers it: it brings no other packages along, and runs on the Node.js that Debian has.
 */
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { Validator as OpenApiValidator } from '@seriousme/openapi-schema-validator';
import { chromium } from 'playwright-core';
import { defaults, pages, user } from './pages.mjs';

// axe-core is injected into each page: no wrapper package, and no second browser downloaded. Evaluated, not added as a script tag, which
// the page's own policy wouldn't let run.
const axeSource = readFileSync(createRequire(import.meta.url).resolve('axe-core/axe.min.js'), 'utf8');

const base = (process.argv[2] || 'http://127.0.0.1:8123').replace(/\/$/, '');
const executablePath = process.env.CHROMIUM_PATH || '/usr/bin/chromium';
const lanes = Math.max(1, Number(process.env.QUALITY_LANES || 4));
const tags = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];
const DESK = { width: 1280, height: 900 };
const NARROW = 320;
const origin = new URL(base).host;

const browser = await chromium.launch({
    executablePath,
    headless: true,
    args: ['--no-sandbox', '--disable-dev-shm-usage', '--disable-gpu', '--hide-scrollbars'],
});

/** Presses a button and waits until its page has gone somewhere else; false when it stays where it is. */
async function leaves(page, path, button) {
    const gone = page
        .waitForURL((url) => !url.pathname.includes(path), { waitUntil: 'networkidle', timeout: 15000 })
        .then(() => true, () => false);

    await page.click(button);

    return gone;
}

async function signIn(page) {
    await page.goto(`${base}/login`, { waitUntil: 'networkidle' });
    await page.fill('#email', user.email);
    await page.fill('#password', user.password);

    if (!(await leaves(page, '/login', 'button[type=submit]'))) {
        throw new Error('Could not sign in as the seeded check user; run QualitySeeder first.');
    }
}

/**
 * The check user signs in once (P40): signing in for each page would run into the login throttle (five a minute).
 * Every window that needs the session gets its cookies.
 */
async function signedInCookies() {
    const context = await browser.newContext();
    const page = await context.newPage();
    await signIn(page);
    const cookies = await context.cookies();
    await context.close();

    return cookies;
}

/** Confirms the password once, for a page behind Laravel's password confirmation (P40). */
async function confirmPassword(page, url) {
    await page.goto(url, { waitUntil: 'networkidle' });

    if (!page.url().includes('/user/confirm-password')) {
        return;
    }

    await page.fill('#password', user.password);

    if (!(await leaves(page, '/user/confirm-password', 'main button[type=submit]'))) {
        throw new Error('Could not confirm the password of the seeded check user.');
    }
}

/** Writes down what the browser stops because of the page's policy. */
async function noticeWhatIsStopped(context) {
    await context.addInitScript(() => {
        window.stoppedByPolicy = [];
        document.addEventListener('securitypolicyviolation', (event) => {
            window.stoppedByPolicy.push(`${event.effectiveDirective} ${event.blockedURI} ${event.sample}`.trim());
        });
    });
}

const stopped = (page) => page.evaluate(() => [...new Set(window.stoppedByPolicy)]);

function measure(page) {
    return page.evaluate(() => {
        const navigation = performance.getEntriesByType('navigation')[0];
        const resources = performance.getEntriesByType('resource');

        return {
            bytes:
                (navigation?.transferSize || 0) +
                resources.reduce((total, resource) => total + (resource.transferSize || 0), 0),
            requests: resources.length + 1,
            domNodes: document.getElementsByTagName('*').length,
            hosts: [...new Set(resources.map((resource) => new URL(resource.name).host))],
            title: document.title,
            lang: document.documentElement.lang,
        };
    });
}

/** Checks one page and returns its line for the report, its problems and its smaller findings. */
async function check(definition, cookies) {
    const result = { line: null, problems: [], notes: [] };
    const { problems, notes } = result;
    const budget = { ...defaults, ...definition };
    const context = await browser.newContext({ viewport: DESK });
    await noticeWhatIsStopped(context);
    const page = await context.newPage();

    if (definition.auth) {
        await context.addCookies(cookies);
    }

    // Every page is weighed as a first visit, whatever was loaded before it in the same context.
    const network = await context.newCDPSession(page);
    await network.send('Network.enable');
    await network.send('Network.setCacheDisabled', { cacheDisabled: true });

    try {
        if (definition.confirmPassword) {
            await confirmPassword(page, base + definition.path);
        }

        for (const theme of ['light', 'dark']) {
            await page.emulateMedia({ colorScheme: theme });
            let response = await page.goto(base + definition.path, { waitUntil: 'networkidle' });
            const where = `${definition.name} [${theme}]`;

            // A page reached through a link on the first one (an order, whose address isn't known in advance).
            if (definition.follow && response && response.status() < 400) {
                const href = await page.locator(definition.follow).first().evaluate((link) => link.href, null, { timeout: 2000 }).catch(() => null);

                if (!href) {
                    problems.push(`${where}: no link matches ${definition.follow}`);
                    continue;
                }

                response = await page.goto(href, { waitUntil: 'networkidle' });
            }

            if (definition.optional && response?.status() === 404) {
                result.line = `  ${definition.name.padEnd(22)} left out: this installation has no service box`;
                break;
            }

            if (!response || response.status() >= 400) {
                problems.push(`${where}: HTTP ${response ? response.status() : 'no response'}`);
                continue;
            }

            // Sent back to the sign-in page: the check would pass on the wrong page.
            if (definition.auth && new URL(page.url()).pathname === '/login') {
                problems.push(`${where}: asked to sign in again`);
                continue;
            }

            if (!response.headers()['content-security-policy']) {
                problems.push(`${where}: no Content-Security-Policy`);
            }

            problems.push(...(await stopped(page)).map((what) => `${where}: stopped by the page's own policy: ${what}`));

            await page.evaluate(axeSource);
            const results = await page.evaluate(
                async (runTags) => window.axe.run(document, { runOnly: { type: 'tag', values: runTags } }),
                tags
            );

            // Proof the rules really ran. A page with little on it matches fewer rules, so every evaluated rule
            // counts, including the ones that found nothing to check (inapplicable).
            const evaluated =
                results.passes.length + results.violations.length + results.incomplete.length + results.inapplicable.length;

            if (results.testEngine?.name !== 'axe-core' || evaluated < 50) {
                problems.push(`${where}: axe evaluated only ${evaluated} rules; it did not run properly`);
            }

            for (const violation of results.violations) {
                const line = `${where}: ${violation.id} — ${violation.help} (${violation.nodes.length}×, ${violation.nodes[0]?.target.join(' ')})`;
                (['serious', 'critical'].includes(violation.impact) ? problems : notes).push(line);
            }

            // Text in the very colour of its background: axe can't tell whether that is meant, but nobody can read it.
            for (const node of results.incomplete.filter((finding) => finding.id === 'color-contrast').flatMap((finding) => finding.nodes)) {
                if (node.any.some((result) => result.data?.messageKey === 'equalRatio')) {
                    problems.push(`${where}: text in the colour of its background (${node.target.join(' ')})`);
                }
            }

            if (theme !== 'light') {
                continue;
            }

            // Weight and size: measured once, in light mode.
            const metrics = await measure(page);
            const outside = metrics.hosts.filter((host) => host && host !== origin);

            if (metrics.bytes > budget.maxBytes) {
                problems.push(`${definition.name}: ${Math.round(metrics.bytes / 1024)} kB over the wire, budget ${Math.round(budget.maxBytes / 1024)} kB`);
            }

            if (metrics.requests > budget.maxRequests) {
                problems.push(`${definition.name}: ${metrics.requests} requests, budget ${budget.maxRequests}`);
            }

            if (metrics.domNodes > budget.maxDomNodes) {
                problems.push(`${definition.name}: ${metrics.domNodes} elements, budget ${budget.maxDomNodes}`);
            }

            if (!budget.allowThirdParty && outside.length > 0) {
                problems.push(`${definition.name}: loaded from another host: ${outside.join(', ')}`);
            }

            if (!metrics.title) {
                problems.push(`${definition.name}: the page has no title`);
            }

            if (!metrics.lang) {
                problems.push(`${definition.name}: <html> has no lang attribute`);
            }

            // On the narrowest phone nothing makes the page itself scroll sideways (WCAG 1.4.10). What is wide has a frame of its own.
            await page.setViewportSize({ width: NARROW, height: 740 });
            const wide = await page.evaluate(() => document.documentElement.scrollWidth);
            await page.setViewportSize(DESK);

            if (wide > NARROW) {
                problems.push(`${definition.name}: ${wide} px wide on a phone that has ${NARROW}`);
            }

            result.line = `  ${definition.name.padEnd(22)} ${String(Math.round(metrics.bytes / 1024)).padStart(4)} kB  ${String(metrics.requests).padStart(3)} req  ${String(metrics.domNodes).padStart(4)} elements  ${String(results.passes.length).padStart(3)} axe rules passed`;
        }
    } catch (error) {
        problems.push(`${definition.name}: ${error.message}`);
    } finally {
        await context.close();
    }

    return result;
}

/**
 * The customer API's description (P74) has to be valid OpenAPI 3.1, or other people's tools can't read it. Held to the
 * specification's own schema.
 */
async function checkApiDescription() {
    const response = await fetch(`${base}/api/v1/openapi.json`);

    if (response.status !== 200) {
        return [`openapi.json: HTTP ${response.status}`];
    }

    const validator = new OpenApiValidator();
    const result = await validator.validate(await response.json());

    if (!result.valid) {
        return [`openapi.json isn't valid: ${JSON.stringify(result.errors).slice(0, 1500)}`];
    }

    return validator.version === '3.1' ? [] : [`openapi.json was checked as OpenAPI ${validator.version}, not 3.1`];
}

/**
 * The WHOIS lookup (P70) has the reader's browser ask the registry, so its script is tried here, in a browser: against a registry
 * that is made up (QualitySeeder says that it keeps .com), once with a record, once without, and once out of order.
 */
async function checkWhois() {
    const problems = [];
    const context = await browser.newContext({ viewport: { width: 390, height: 844 }, locale: 'fi-FI' });
    await noticeWhatIsStopped(context);
    const page = await context.newPage();
    page.setDefaultTimeout(8000);
    const answer = {
        status: ['client transfer prohibited', 'something new'],
        events: [
            { eventAction: 'registration', eventDate: '1998-09-14T04:00:00.707Z' },
            { eventAction: 'expiration', eventDate: '2028-12-07T17:04:26Z' },
        ],
        entities: [
            { roles: ['registrar'], vcardArray: ['vcard', [['version', {}, 'text', '4.0'], ['fn', {}, 'text', 'Rekisteröijä <i>Oy</i>']]] },
            { roles: ['registrant'], vcardArray: ['vcard', [['fn', {}, 'text', 'REDACTED FOR PRIVACY']]] },
        ],
        nameservers: [{ ldhName: 'NS1.Quality.Example.' }],
        secureDNS: { delegationSigned: false },
        notices: [{ title: 'Terms of Service', links: [{ href: 'javascript:alert(1)' }, { href: 'https://rdap.quality.example/terms' }] }],
    };
    const headers = { 'access-control-allow-origin': '*' };
    const cases = {
        record: (route) => route.fulfill({ status: 200, contentType: 'application/rdap+json', headers, body: JSON.stringify(answer) }),
        free: (route) => route.fulfill({ status: 404, headers, body: '' }),
        silent: (route) => route.abort(),
    };

    try {
        for (const [state, reply] of Object.entries(cases)) {
            await page.unrouteAll();
            const asked = [];
            await page.route('https://rdap.quality.example/**', (route) => { asked.push(route.request().url()); return reply(route); });
            await page.goto(`${base}/fi/tools/whois?name=www.northname-quality.com`, { waitUntil: 'load' });
            await page.locator(`[data-state="${state}"]`).waitFor({ state: 'visible' });

            const shown = await page.locator('[data-state]:visible').evaluateAll((parts) => parts.map((part) => part.dataset.state).join());
            const field = async (name) => (await page.locator(`[data-field="${name}"]`).innerText()).trim();

            if (shown !== state) problems.push(`whois, ${state}: shows ${shown}`);
            if (asked.join() !== 'https://rdap.quality.example/v1/domain/northname-quality.com') problems.push(`whois, ${state}: asked ${asked.join()}`);

            if (state === 'record') {
                const expected = { registrar: 'Rekisteröijä <i>Oy</i>', registered: '14. syyskuuta 1998', expires: '7. joulukuuta 2028', nameservers: 'ns1.quality.example', dnssec: 'Pois' };

                for (const [name, words] of Object.entries(expected)) {
                    if ((await field(name)) !== words) problems.push(`whois: ${name} reads "${await field(name)}", not "${words}"`);
                }

                if (!/^client transfer prohibited Lukittu: .+\nsomething new$/.test(await field('statuses'))) problems.push(`whois: the statuses read "${await field('statuses')}"`);
                if (await page.locator('[data-field="holder"]').isVisible()) problems.push('whois: a hidden holder is shown');
                if ((await page.locator('[data-field="terms"]').getAttribute('href')) !== 'https://rdap.quality.example/terms') problems.push('whois: the terms lead elsewhere');

                problems.push(...(await stopped(page)).map((what) => `whois: stopped by the page's own policy: ${what}`));
                await page.evaluate(axeSource);
                const { violations } = await page.evaluate(async (runTags) => window.axe.run(document, { runOnly: { type: 'tag', values: runTags } }), tags);
                problems.push(...violations.map((violation) => `whois, a record: ${violation.id} (${violation.nodes[0]?.target.join(' ')})`));
            }
        }
    } catch (error) {
        problems.push(`whois: ${error.message.split('\n')[0]}`);
    } finally {
        await context.close();
    }

    return problems;
}

/**
 * A narrow window has room for the shop's name, the cart and a menu (P73). For a while the way to sign in was in neither of them on a
 * phone, and no check of a page can see what isn't there. So the menu is used here as people do, at the widths where links move into it.
 */
async function checkMenu() {
    const problems = [];

    for (const { width, locale, who } of [
        { width: NARROW, locale: 'fi', who: null },
        { width: 390, locale: 'sv', who: cookies },
        { width: 600, locale: 'en', who: null },
        { width: 820, locale: 'fi', who: cookies },
    ]) {
        const where = `menu, ${width} px [${locale}]`;
        const context = await browser.newContext({ viewport: { width, height: 740 }, reducedMotion: 'reduce' });
        await noticeWhatIsStopped(context);
        const page = await context.newPage();
        page.setDefaultTimeout(8000);
        if (who) await context.addCookies(who);

        try {
            await page.goto(`${base}/${locale}`, { waitUntil: 'networkidle' });
            const wide = await page.evaluate(() => document.documentElement.scrollWidth);
            if (wide > width) problems.push(`${where}: the page is ${wide} px wide`);

            const menu = page.locator('header [data-menu]');
            const button = menu.locator('summary');
            const isOpen = () => menu.evaluate((element) => element.open);
            const shown = (path) => page.locator(`header a[href$="${path}"]:visible`).count();
            await button.click();

            // One link to each, wherever it is: beside the name, or in the menu that is open now.
            for (const path of [who ? '/account' : '/login', '#search', '#pricing', '#transfer', '/guides', '/tools']) {
                const times = await shown(path);
                if (times !== 1) problems.push(`${where}: ${times} links to ${path} can be seen, not one`);
            }
            if ((await page.locator('header .langs a:visible').count()) !== 3) problems.push(`${where}: the languages can't be seen`);

            for (const theme of ['light', 'dark']) {
                await page.emulateMedia({ colorScheme: theme });
                await page.evaluate(axeSource);
                const { violations } = await page.evaluate(async (runTags) => window.axe.run(document.querySelector('header'), { runOnly: { type: 'tag', values: runTags } }), tags);
                problems.push(...violations.map((violation) => `${where}, open [${theme}]: ${violation.id} (${violation.nodes[0]?.target.join(' ')})`));
            }

            // It is out of the way again after a link to a part of this very page, after Escape, and when somebody goes on beside it.
            await page.locator('header [data-menu] a[href$="#pricing"]').click();
            if (await isOpen()) problems.push(`${where}: stays open after a link`);
            await button.click();
            await page.keyboard.press('Escape');
            if (await isOpen()) problems.push(`${where}: stays open after Escape`);
            if (!(await button.evaluate((element) => element === document.activeElement))) problems.push(`${where}: Escape loses the place`);
            await button.click();
            await page.mouse.click(8, 700);
            if (await isOpen()) problems.push(`${where}: stays open when somebody goes on beside it`);

            problems.push(...(await stopped(page)).map((what) => `${where}: stopped by the page's own policy: ${what}`));
        } catch (error) {
            problems.push(`${where}: ${error.message.split('\n')[0]}`);
        } finally {
            await context.close();
        }
    }

    return problems;
}

const cookies = await signedInCookies();
const results = new Array(pages.length);

// The page that confirms the password changes the shared session, so it goes last, on its own.
const together = [...pages.keys()].filter((index) => !pages[index].confirmPassword);
const alone = [...pages.keys()].filter((index) => pages[index].confirmPassword);

await Promise.all(
    Array.from({ length: lanes }, async () => {
        for (let index = together.shift(); index !== undefined; index = together.shift()) {
            results[index] = await check(pages[index], cookies);
        }
    })
);

for (const index of alone) {
    results[index] = await check(pages[index], cookies);
}

const [whois, menu] = [await checkWhois(), await checkMenu()];

await browser.close();

const lines = results.map((result) => result.line).filter(Boolean);
const problems = [...results.flatMap((result) => result.problems), ...whois, ...menu, ...(await checkApiDescription())];
const notes = results.flatMap((result) => result.notes);

console.log(lines.join('\n'));

if (notes.length > 0) {
    console.log(`\nSmaller accessibility findings (${notes.length}), worth fixing:`);
    console.log(notes.map((note) => `  ${note}`).join('\n'));
}

if (problems.length === 0 && lines.length !== pages.length) {
    problems.push(`only ${lines.length} of ${pages.length} pages were measured`);
}

if (problems.length > 0) {
    console.error(`\n${problems.length} problem(s):`);
    console.error(problems.map((problem) => `  ${problem}`).join('\n'));
    process.exit(1);
}

console.log(`\nAccessibility (WCAG 2.2 AA) and page budgets: all ${pages.length} pages pass. The WHOIS lookup reads a registry's answer. The menu of a phone leads everywhere. The API's description is valid OpenAPI 3.1.`);
