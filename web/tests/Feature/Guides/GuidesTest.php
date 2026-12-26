<?php

use App\Enums\PriceAction;
use App\Enums\RegistryBackend;
use App\Guides\EndingPages;
use App\Guides\Guides;
use App\Models\PriceRule;
use App\Models\Tld;
use App\Models\TldCost;
use App\Tools\Tool;

/*
 * P70: the guides (resources/guides), a page for every ending in the catalogue, and what search engines get.
 */

beforeEach(fn () => storefrontCatalogue());

/**
 * What a page tells search engines about itself (JSON-LD).
 *
 * @return list<array<string, mixed>>
 */
function structuredData(string $html): array
{
    preg_match('~<script type="application/ld\+json">(.*?)</script>~s', $html, $match);

    return json_decode($match[1] ?? '{}', true, flags: JSON_THROW_ON_ERROR)['@graph'] ?? [];
}

it('has every guide in three languages, with the same sections, facts, links, blocks and points', function (string $name) {
    $shape = function (string $locale) use ($name): array {
        $text = (string) file_get_contents(Guides::path($name, $locale));
        preg_match_all('/\{#([a-z0-9-]+)\}/', $text, $sections);
        preg_match_all('/(?<![A-Za-z]):[a-z]+_[a-z_]+/', $text, $facts);
        preg_match_all('/\(route:([^)]+)\)/', $text, $links);
        preg_match_all('/\[\[[a-z-]+\]\]/', $text, $blocks);
        preg_match_all('/`([^`]+)`/', $text, $code);
        sort($links[1]);

        return [
            'head' => preg_match_all('/^(title|summary|who): .+$/m', $text),
            'sections' => $sections[1],
            'facts' => $facts[0],
            'links' => $links[1],
            'blocks' => $blocks[0],
            'code' => $code[1],
            'table rows' => preg_match_all('/^\|/m', $text),
            'points' => preg_match_all('/^(- |\d\. )/m', $text),
        ];
    };

    expect($shape('fi'))->toBe($shape('en'))->and($shape('sv'))->toBe($shape('en'));
})->with(fn () => [...Guides::GENERAL, ...array_map(fn (string $ending): string => "endings/{$ending}", array_map(fn (string $file): string => basename($file, '.md'), glob(dirname(__DIR__, 3).'/resources/guides/en/endings/*.md') ?: []))]);

it('shows every guide in every language, with nothing left unfilled', function (string $locale) {
    foreach (Guides::endings() as $ending) {
        Tld::query()->firstOrCreate(['name' => $ending], Tld::factory()->raw(['name' => $ending]));
    }

    $list = $this->get("/{$locale}/guides")->assertOk();
    $pages = [...array_map(fn (string $guide): string => "/{$locale}/guides/{$guide}", Guides::GENERAL), ...array_map(fn (string $ending): string => "/{$locale}/domains/{$ending}", Guides::endings())];

    foreach ($pages as $page) {
        $list->assertSee('href="'.url($page).'"', false);
        $html = $this->get($page)->assertOk()->content();

        // Domains in examples and `v=…; p=…` have colons and brackets of their own; what is left over from the file hasn't.
        expect(readable($html))->not->toMatch('/(?<![A-Za-z0-9]):[a-z]+_[a-z_]+/')->not->toContain('[[')->not->toContain('{#')->not->toContain('](')
            ->and($html)->not->toContain('href="route:');
    }
})->with(['en', 'fi', 'sv']);

it('gives every ending on sale a page, with the prices of this moment', function () {
    $this->get('/en/domains/fi')->assertOk()->assertSee('€15.99')->assertSee('Register a .fi domain, also from abroad')->assertSee('A .fi name costs €15.99 a year.');
    $this->get('/fi/domains/com')->assertOk()->assertSee('11,99');

    // A cost changes, as it can every night, and so does the page. So it does with a rule.
    $com = Tld::query()->where('name', 'com')->firstOrFail();
    TldCost::query()->where('tld_id', $com->id)->where('action', PriceAction::Register)->update(['cost_cents' => 500]);
    $this->get('/en/domains/com')->assertSee('A .com name costs €6.99 for the first year and €11.99 for each year after that.');

    PriceRule::query()->update(['markup_percent_bp' => 10000]);
    $this->get('/en/domains/com')->assertSee('A .com name costs €10.99 for the first year and €18.99 for each year after that.');

    // Without a rule nothing is on sale, and the page says so instead of naming a price.
    PriceRule::query()->update(['is_active' => false]);
    $page = $this->get('/en/domains/com')->assertOk()->assertSee('New .com names can’t be ordered right now.')->assertDontSee('€');
    expect(array_column(structuredData($page->content()), 'offers'))->toBe([]);

    $com->update(['is_active' => false]);
    $this->get('/en/domains/com')->assertNotFound();
    $this->get('/en/domains/nothing')->assertNotFound();
});

it('says what the catalogue knows about an ending, and is silent about the rest', function () {
    $shown = fn (string $ending): string => readable($this->get("/en/domains/{$ending}")->assertOk()->content());
    $make = fn (array $attributes): Tld => Tld::factory()->create($attributes + ['backend' => RegistryBackend::Dynadot, 'supports_dnssec' => null, 'supports_privacy' => null]);

    $make(['name' => 'photography', 'supports_dnssec' => true, 'supports_privacy' => true, 'grace_period_days' => 30, 'redemption_period_days' => 30, 'allowed_years' => [1]]);
    expect($shown('photography'))
        ->toContain('The registry decides. Most of these endings are open to anyone')
        ->toContain('DNSSEC Yes. On our nameservers you switch it on with one button.')
        ->toContain('You decide whether it shows the holder.')
        ->toContain('for 30 days you can still renew it at the usual price. Then the registry keeps it for another 30 days, and only a restore')
        ->toContain('Dynadot, with Northname as its reseller.')
        ->not->toContain('country ending')
        ->not->toContain('over HTTPS only');

    $make(['name' => 'de', 'grace_period_days' => null, 'redemption_period_days' => 30, 'supports_privacy' => false]);
    expect($shown('de'))
        ->toContain('.de is a country ending: Germany.')
        ->toContain('Some countries want an address or a business there')
        ->toContain('This ending doesn’t allow WHOIS privacy.')
        ->toContain('How long an expired .de name can still be saved isn’t certain, so renew it in time.')
        ->not->toContain('DNSSEC');

    $make(['name' => 'co.uk', 'grace_period_days' => 0, 'redemption_period_days' => 0]);
    expect($shown('co.uk'))
        ->toContain('Names ending in .co.uk are a level below the country ending .uk: United Kingdom.')
        ->toContain('it can’t be renewed at the usual price any more. After that anyone can register it.');

    $make(['name' => 'uk.com']);
    $make(['name' => 'zip']);
    expect($shown('uk.com'))->toContain('given out by the company that owns the domain uk.com, not by the registry of a country')
        ->and($shown('zip'))->toContain('Browsers open .zip sites over HTTPS only')
        ->and($shown('ax'))->toContain('We register it by hand, usually within 24 hours of your payment.')->toContain('DNSSEC Not offered here.')
        ->and($shown('fi'))->toContain('Within minutes of your payment.')->toContain('Northname itself, directly at the registry.')->toContain('digits, hyphens, and å, ä, ö.');
});

it('lists what registering for longer costs', function () {
    $com = Tld::query()->where('name', 'com')->firstOrFail();
    TldCost::factory()->for($com)->create(['action' => PriceAction::Register, 'years' => 2, 'cost_cents' => 1800]);
    TldCost::factory()->for($com)->create(['action' => PriceAction::Register, 'years' => 5, 'cost_cents' => 4500]);

    expect(readable($this->get('/en/domains/com')->content()))->toContain('Registering for longer 1 year: €11.99 2 years: €22.99 5 years: €56.99')->toContain('1, 2 or 5 years at a time.');
});

it('writes an ending with other letters as people do, and keeps it under one address', function () {
    Tld::factory()->create(['name' => 'xn--p1acf']);

    $this->get('/en/domains/xn--p1acf')->assertOk()->assertSee('Register a .рус domain');
    $this->get('/en/domains/рус')->assertRedirect(url('/en/domains/xn--p1acf'))->assertStatus(301);
});

it('has no page for an ending that gives out no new names', function () {
    Tld::factory()->create(['name' => 'ovh', 'backend' => RegistryBackend::Ovh, 'new_registrations' => false]);

    $this->get('/en/domains/ovh')->assertNotFound();
    $this->get('/en')->assertOk()->assertDontSee('/en/domains/ovh');
    $this->get('/en/prices')->assertOk()->assertSee('.ovh')->assertDontSee('/en/domains/ovh');
    expect($this->get('/sitemap.xml')->content())->not->toContain('/domains/ovh');
});

it('searches for a name from the page of an ending, with that ending', function () {
    $page = $this->get('/en/domains/com')->assertSee('<input type="hidden" name="ending" value="com">', false)->assertSee('yourname.com');
    expect($page->content())->toContain('action="'.url('/en').'"');

    // That ending comes first among the results.
    expect(preg_match('~<ul class="results">.*?<span class="dom">uusi<span>(\.[a-z]+)~s', $this->get('/en?q=uusi&ending=com')->assertOk()->content(), $first))->toBe(1)
        ->and($first[1])->toBe('.com');
    // A name written with its ending is taken as it is.
    $this->get('/en?q=uusi.fi&ending=com')->assertOk()->assertSee('uusi.fi')->assertDontSee('uusi.fi.com');
});

it('keeps the front page short however many endings there are, and leads to all of them', function () {
    foreach (range(1, 30) as $number) {
        Tld::factory()->create(['name' => "ending{$number}"]);
    }

    $html = $this->get('/en')->assertOk()->assertSee('All 33 endings')->content();
    expect(substr_count($html, '/en/domains/'))->toBe(10)->and($html)->toContain('/en/domains/fi');

    $this->get('/en/prices')->assertSee('href="'.url('/en/domains/ending7').'"', false);
});

it('tells search engines what a page is: one address, its languages, its content', function () {
    $page = $this->get('/fi/domains/fi?utm_source=example')->assertOk();
    $page->assertSee('<link rel="canonical" href="'.url('/fi/domains/fi').'">', false)
        ->assertSee('<link rel="alternate" hreflang="sv" href="'.url('/sv/domains/fi').'">', false)
        ->assertSee('<link rel="alternate" hreflang="x-default" href="'.url('/en/domains/fi').'">', false)
        ->assertSee('<meta name="description" content=".fi on Suomen oma pääte.', false);

    [$service, $path] = structuredData($page->content());
    expect($service)->toMatchArray(['@type' => 'Service', 'url' => url('/fi/domains/fi')])
        ->and($service['offers'])->toMatchArray(['price' => '15.99', 'priceCurrency' => 'EUR'])
        ->and(array_column($path['itemListElement'], 'item'))->toBe([url('/fi/prices'), url('/fi/domains/fi')]);

    $this->get('/en?q=example')->assertSee('<link rel="canonical" href="'.url('/en').'">', false);
    expect(structuredData($this->get('/en')->content())[0])->toMatchArray(['@type' => 'Organization', 'name' => 'Northname']);
    expect(structuredData($this->get('/sv/guides/email')->content())[0])->toMatchArray(['@type' => 'Article', 'inLanguage' => 'sv']);
    // Pages behind the sign-in say nothing of the kind.
    $this->get('/login')->assertDontSee('rel="canonical"', false)->assertDontSee('ld+json', false);
});

it('lists every guide, ending and tool in the sitemap, in every language', function () {
    $answer = $this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml; charset=utf-8')->assertHeaderMissing('Set-Cookie');
    $xml = simplexml_load_string($answer->content());
    $addresses = array_map(fn ($url): string => (string) $url->loc, iterator_to_array($xml->url, false));

    expect($addresses)->toHaveCount(count(array_unique($addresses)));

    foreach (['en', 'fi', 'sv'] as $locale) {
        $expected = [
            url("/{$locale}"), url("/{$locale}/prices"), url("/{$locale}/guides"), url("/{$locale}/tools"), url("/{$locale}/terms"),
            ...array_map(fn (string $guide): string => url("/{$locale}/guides/{$guide}"), Guides::GENERAL),
            ...array_map(fn (Tool $tool): string => url("/{$locale}/tools/{$tool->value}"), Tool::cases()),
            ...EndingPages::query()->pluck('name')->map(fn (string $ending): string => url("/{$locale}/domains/{$ending}"))->all(),
        ];
        expect(array_diff($expected, $addresses))->toBe([]);
    }

    // Every address in it works, and the page itself names the same translations.
    foreach ($xml->url as $url) {
        $named = [];

        foreach ($url->children('http://www.w3.org/1999/xhtml')->link as $link) {
            $named[] = '<link rel="alternate" hreflang="'.$link->attributes()['hreflang'].'" href="'.$link->attributes()['href'].'">';
        }

        preg_match_all('/<link rel="alternate" hreflang="[^"]+" href="[^"]+">/', $this->get((string) $url->loc)->assertOk()->content(), $links);
        expect($named)->toHaveCount(4)->and($links[0])->toBe($named);
    }
});

it('asks search engines to leave the account and other people’s look-ups alone', function () {
    $this->get('/robots.txt')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=utf-8')
        ->assertSee('Disallow: /account')
        ->assertSee('Disallow: /fi/tools/*?')
        ->assertSee('Sitemap: '.url('/sitemap.xml'));
});

it('names only what the shop does in the guides', function () {
    expect(readable($this->get('/en/guides/transfer')->content()))->toContain('A .fi domain moves within minutes.')->toContain('For .fi and .ax no year is added');

    // Another shop, without .fi, .ax and a service box.
    Tld::query()->whereIn('name', ['fi', 'ax'])->update(['is_active' => false]);
    withServiceBox(false);
    expect(readable($this->get('/en/guides/transfer')->content()))->not->toContain('.fi domain')->not->toContain('.ax')->toContain('Most others take up to five days')
        ->and(readable($this->get('/en/guides/email')->content()))->not->toContain('Forwarding')->toContain('Google Workspace');
    $this->get('/en/domains/fi')->assertNotFound();

    withServiceBox();
    expect(readable($this->get('/en/guides/email')->content()))->toContain('Forwarding. The messages go on to a mailbox you already have')->toContain('Forwarding is set up on the domain’s page');
});
