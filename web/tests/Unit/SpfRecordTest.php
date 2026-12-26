<?php

use App\Dns\Records\SpfRecord;

it('starts a new SPF record with ~all', function () {
    expect(SpfRecord::merge(null, 'include:_spf.google.com'))->toBe('v=spf1 include:_spf.google.com ~all');
});

it('adds senders after the ones already there, once each, and loosens -all as Domain Connect asks', function () {
    expect(SpfRecord::merge('v=spf1 -all', 'include:_spf.google.com'))->toBe('v=spf1 include:_spf.google.com ~all')
        ->and(SpfRecord::merge('v=spf1 ip4:192.0.2.1 include:old.example.net -all', 'include:_spf.google.com INCLUDE:old.example.net'))
        ->toBe('v=spf1 ip4:192.0.2.1 include:old.example.net include:_spf.google.com ~all')
        ->and(SpfRecord::merge('v=spf1 include:a.example ?all', 'include:b.example'))->toBe('v=spf1 include:a.example include:b.example ?all')
        ->and(SpfRecord::merge('v=spf1 include:a.example ~all', 'include:a.example'))->toBe('v=spf1 include:a.example ~all');
});

it('keeps modifiers at the end and adds no all to a record that redirects', function () {
    expect(SpfRecord::merge('v=spf1 mx redirect=_spf.example.net', 'include:b.example'))->toBe('v=spf1 mx include:b.example redirect=_spf.example.net')
        ->and(SpfRecord::merge('v=spf1 mx -all exp=explain.example.net', 'a'))->toBe('v=spf1 mx a ~all exp=explain.example.net');
});

it('ignores the all and the modifiers of the rules added', function () {
    expect(SpfRecord::merge('v=spf1 mx -all', 'v=spf1 include:b.example -all redirect=x.example'))->toBe('v=spf1 mx include:b.example ~all');
});

it('knows an SPF mechanism a customer may add', function (string $term, bool $valid) {
    expect(SpfRecord::isMechanism($term))->toBe($valid);
})->with([
    ['include:_spf.google.com', true],
    ['-include:spf.example.net', true],
    ['ip4:192.0.2.0/24', true],
    ['ip6:2001:db8::/32', true],
    ['a', true],
    ['mx:mail.example.net/24', true],
    ['exists:%{i}._spf.example.net', true],
    ['all', false],
    ['-all', false],
    ['redirect=_spf.example.net', false],
    ['include:', false],
    ['ip4:not-an-address', false],
    ['hello', false],
]);
