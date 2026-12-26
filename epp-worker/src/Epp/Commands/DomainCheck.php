<?php

namespace Northname\EppWorker\Epp\Commands;

use Northname\EppWorker\Epp\ResultCodes;
use Northname\EppWorker\Epp\Session;
use Northname\EppWorker\Epp\Xml;
use Northname\EppWorker\JobFailure;

/**
 * `domain.check`: RFC 5731 <domain:check>, several names per request.
 */
final class DomainCheck
{
    /** Names per <domain:check>; a storefront search sends one per ending, so this is rarely reached. */
    public const BATCH = 10;

    public function __construct(private readonly Session $session) {}

    /**
     * @param  list<string>  $domains  ASCII, lower case
     * @return array{results: list<array{domain: string, available: bool, premium: bool, reason: string|null}>}
     *
     * @throws JobFailure
     */
    public function run(array $domains): array
    {
        $results = [];

        foreach (array_chunk($domains, self::BATCH) as $batch) {
            $response = $this->session->command(fn (string $transactionId): string => Xml::command(
                '<check><domain:check xmlns:domain="'.Xml::NS_DOMAIN.'">'
                .implode('', array_map(fn (string $name): string => '<domain:name>'.Xml::escape($name).'</domain:name>', $batch))
                .'</domain:check></check>',
                $transactionId,
            ), 'domain:check');

            if (! $response->succeeded()) {
                throw ResultCodes::failure($response, 'domain:check');
            }

            foreach ($response->all('/epp:epp/epp:response/epp:resData/domain:chkData/domain:cd') as $entry) {
                $name = $response->all('domain:name', $entry)[0] ?? null;

                if ($name === null) {
                    continue;
                }

                $reason = trim($response->text('domain:reason', $entry));
                $available = in_array(strtolower($name->getAttribute('avail')), ['1', 'true'], true);

                $results[] = [
                    'domain' => strtolower(trim($name->textContent)),
                    'available' => $available,
                    'premium' => false,
                    'reason' => $reason === '' ? null : mb_substr($reason, 0, 255),
                ];
            }
        }

        return ['results' => $results];
    }
}
