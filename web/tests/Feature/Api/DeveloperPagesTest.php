<?php

use App\Api\Spec\Endpoints;
use App\Api\Spec\Examples;
use App\Api\Spec\FieldList;
use App\Api\Spec\Shapes;
use App\Api\Webhooks\Signature;
use App\Enums\ApiErrorCode;
use App\Enums\ApiScope;
use App\Enums\WebhookEventType;
use App\Http\Controllers\DeveloperController;
use Symfony\Component\Process\Process;

/*
 * P74: /{locale}/developers, drawn from the API's own description: every call, field and code is there, the links lead somewhere,
 * and the code people copy from it is code.
 */

beforeEach(function () {
    storefrontCatalogue();
});

it('introduces the API in three languages, and describes it in English in all of them', function () {
    $this->get('/en/developers')->assertOk()->assertSee('How to start')->assertSee('curl &quot;'.url('/api/v1/account'), false);
    $this->get('/fi/developers')->assertOk()->assertSee('Näin pääset alkuun')->assertDontSee('How to start');
    $this->get('/sv/developers')->assertOk()->assertSee('Så kommer du igång')->assertDontSee('How to start');

    $this->get('/fi/developers/domains')->assertOk()
        ->assertSee('Tämä osa on englanniksi.')
        ->assertSee('<div lang="en">', false)
        ->assertSee('Change the nameservers');
    $this->get('/en/developers/domains')->assertOk()->assertDontSee('This part is in English.');
    // What a scope allows is told in English here, also to somebody who reads the site in Finnish.
    $this->get('/fi/developers/basics')->assertOk()->assertSee('read transfer keys, with which a domain can be moved to another registrar');
    $this->get('/en/developers/muu')->assertNotFound();
});

it('shows every call with its scope, what it takes, examples and reasons to refuse', function (string $group) {
    $page = $this->get("/en/developers/{$group}")->assertOk();
    $html = $page->getContent();

    foreach (Endpoints::in($group) as $endpoint) {
        $page->assertSee("id=\"{$endpoint->id}\"", false)->assertSee($endpoint->uri)->assertSee(Examples::curl($endpoint))->assertSee(Examples::php($endpoint));

        foreach ($endpoint->scopes as $scope) {
            $page->assertSee("<code>{$scope->value}</code>", false);
        }

        foreach ([...array_keys($endpoint->path), ...array_keys($endpoint->query), ...array_column($endpoint->body === null ? [] : FieldList::of($endpoint->body), 'name')] as $field) {
            $page->assertSee($field);
        }

        foreach ($endpoint->refuses as $code) {
            $page->assertSee("#{$code->value}", false);
        }
    }

    // Every link to a place on the page has that place.
    preg_match_all('/href="#([^"]+)"/', $html, $links);

    foreach (array_unique($links[1]) as $anchor) {
        expect($html)->toContain("id=\"{$anchor}\"");
    }

    // No place is there twice, and nothing is left of how it was written.
    preg_match_all('/ id="([^"]+)"/', $html, $ids);
    expect($ids[1])->toBe(array_values(array_unique($ids[1])))
        ->and($html)->not->toContain('`')->not->toContain('#/components');
})->with(array_keys(Endpoints::GROUPS));

it('explains every code, scope and limit', function () {
    $page = $this->get('/en/developers/basics')->assertOk();

    foreach (ApiErrorCode::cases() as $code) {
        $page->assertSee("<tr id=\"{$code->value}\">", false);
    }

    foreach (ApiScope::cases() as $scope) {
        $page->assertSee($scope->value);
    }

    $page->assertSee('A token can make 120 calls a minute, and all tokens of an account together 300.')
        ->assertSee('10 orders, 30 checks of whether names are free, and 5 readings of transfer keys');
});

it('shows every event a webhook can get, with its fields', function () {
    $page = $this->get('/en/developers/webhooks')->assertOk()
        ->assertSee('we try again after a minute, then with longer and longer pauses, 9 times in about a day')
        ->assertSee('on port 443 or 8443');

    foreach (WebhookEventType::cases() as $type) {
        $page->assertSee("<h3 id=\"{$type->value}\">", false);

        foreach (array_keys(Shapes::events()[$type->value]['properties']) as $field) {
            $page->assertSee("<code>{$field}</code>", false);
        }
    }
});

it('has no link between its pages that leads nowhere', function () {
    $pages = [];

    foreach ([null, ...array_keys(DeveloperController::SECTIONS)] as $section) {
        $address = $section === null ? route('developers', ['locale' => 'en']) : route('developers.section', ['locale' => 'en', 'section' => $section]);
        $pages[$address] = $this->get($address)->assertOk()->getContent();
    }

    $followed = 0;

    foreach ($pages as $from => $html) {
        preg_match_all('/href="([^"#]*)#([^"]+)"/', $html, $links, PREG_SET_ORDER);

        foreach ($links as [, $address, $anchor]) {
            $to = $pages[$address === '' ? $from : $address] ?? null;

            if ($to !== null) {
                expect(str_contains($to, "id=\"{$anchor}\""))->toBeTrue("{$from} -> {$address}#{$anchor}");
                $followed++;
            }
        }
    }

    expect($followed)->toBeGreaterThan(150);
});

it('gives PHP that is PHP', function () {
    $code = "<?php\n\$orderKey = 'x';\n";

    foreach (Endpoints::all() as $endpoint) {
        $code .= Examples::php($endpoint)."\n";
    }

    foreach (['basics', 'webhooks'] as $section) {
        preg_match_all('/<pre tabindex="0"><code>(.*?)<\/code><\/pre>/s', $this->get("/en/developers/{$section}")->getContent(), $snippets);

        foreach ($snippets[1] as $snippet) {
            $text = html_entity_decode($snippet, ENT_QUOTES | ENT_HTML5);

            // The others are JSON.
            if (json_decode($text) === null) {
                $code .= "\n{$text}\n";
            } else {
                expect(json_decode($text))->toBeObject();
            }
        }
    }

    expect($code)->toContain('function api(')->toContain('function isFromUs(');
    $check = new Process([PHP_BINARY, '-l'], input: $code);
    $check->run();
    expect($check->getOutput().$check->getErrorOutput())->toContain('No syntax errors');
});

it('checks a webhook’s signature the way it tells others to', function () {
    preg_match('/(function isFromUs\(.*?\n})/s', html_entity_decode($this->get('/en/developers/webhooks')->getContent(), ENT_QUOTES | ENT_HTML5), $found);
    $secret = Signature::newSecret();
    $time = time();
    $server = ['HTTP_WEBHOOK_ID' => 'e1', 'HTTP_WEBHOOK_TIMESTAMP' => (string) $time, 'HTTP_WEBHOOK_SIGNATURE' => 'v1,vanha '.Signature::sign($secret, 'e1', $time, '{"a":1}')];
    $try = function (string $body, array $with = []) use ($found, $server, $secret): string {
        $script = new Process([PHP_BINARY, '-r', $found[1].' $_SERVER = json_decode($argv[1], true); echo isFromUs($argv[2], $argv[3]) ? "yes" : "no";', json_encode($with + $server), $body, $secret]);
        $script->mustRun();

        return $script->getOutput();
    };

    expect($try('{"a":1}'))->toBe('yes')
        ->and($try('{"a":2}'))->toBe('no')
        ->and($try('{"a":1}', ['HTTP_WEBHOOK_ID' => 'e2']))->toBe('no')
        ->and($try('{"a":1}', ['HTTP_WEBHOOK_TIMESTAMP' => (string) ($time - 301), 'HTTP_WEBHOOK_SIGNATURE' => Signature::sign($secret, 'e1', $time - 301, '{"a":1}')]))->toBe('no');
});

it('is linked from every page, and named after whichever shop it is', function () {
    $this->get('/en')->assertSee(route('developers', ['locale' => 'en']));
    asAnotherShop();

    foreach ([null, ...array_keys(DeveloperController::SECTIONS)] as $section) {
        expect(tracesOfNorthname($this->get('/en/developers'.($section === null ? '' : "/{$section}"))->assertOk()->getContent()))->toBe([], (string) $section);
    }

    expect(tracesOfNorthname($this->get('/api/v1/openapi.json')->assertOk()->getContent()))->toBe([]);
});
