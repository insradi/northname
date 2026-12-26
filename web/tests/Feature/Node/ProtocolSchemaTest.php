<?php

use App\Node\NodeSecretForwarder;
use App\Registry\Data\Availability;
use App\Registry\Data\ContactData;
use App\Registry\Data\DomainInfo;
use App\Registry\Data\DsData;
use App\Registry\Data\Nameserver;
use App\Registry\Data\TransferInfo;
use App\Registry\Data\TransferState;
use App\Registry\Node\NodeWire;
use Carbon\CarbonImmutable;

/**
 * The JSON Schemas in /protocol are the contract with the EPP worker (P25). They are beside the app in the project, and in it once
 * `northname push` has shipped both.
 *
 * @return array<string, mixed>
 */
function protocolSchema(string $file): array
{
    $folder = base_path(is_dir(base_path('protocol')) ? 'protocol' : '../protocol');

    return json_decode((string) file_get_contents("{$folder}/{$file}"), true, flags: JSON_THROW_ON_ERROR);
}

it('has a valid JSON Schema document for every message', function (string $file) {
    expect(protocolSchema($file))->toHaveKey('$schema')->toHaveKey('title');
})->with([
    'heartbeat.request.schema.json',
    'heartbeat.response.schema.json',
    'lease.request.schema.json',
    'lease.response.schema.json',
    'result.request.schema.json',
    'poll-message.request.schema.json',
    'commands.schema.json',
]);

it('describes the payload and result of every command the server sends', function () {
    $definitions = protocolSchema('commands.schema.json')['$defs'];

    foreach ([...NodeWire::COMMANDS, NodeSecretForwarder::COMMAND] as $command) {
        expect($definitions)->toHaveKey("{$command}.payload")->toHaveKey("{$command}.result");
    }
});

it('encodes messages with every field the schema requires', function () {
    $definitions = protocolSchema('commands.schema.json')['$defs'];
    $now = CarbonImmutable::now();

    $samples = [
        'domain_info' => NodeWire::domainInfoToWire(new DomainInfo('a.fi', 'ID-1', $now, $now->addYear(), [new Nameserver('ns1.northname.example')], true, [new DsData(1, 13, 2, str_repeat('ab', 32))], ['ok'])),
        'transfer_info' => NodeWire::transferInfoToWire(new TransferInfo('a.fi', TransferState::Pending)),
        'availability' => NodeWire::availabilityToWire(['a.fi' => new Availability('a.fi', true)])['results'][0],
        'contact' => NodeWire::contact(new ContactData(null, false, 'Testi', null, null, 'a@example.fi', null, 'Katu 1', null, 'Helsinki', '00100', null, 'FI')),
    ];

    foreach ($samples as $definition => $message) {
        expect(array_keys($message))->toContain(...$definitions[$definition]['required']);
    }
});
