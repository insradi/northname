<?php

namespace Northname\EppWorker;

use DateTimeImmutable;
use Northname\EppWorker\Epp\Commands\Contacts;
use Northname\EppWorker\Epp\Commands\DomainCheck;
use Northname\EppWorker\Epp\Commands\Domains;
use stdClass;
use Throwable;

/**
 * Runs one leased job and turns the outcome into the result body server expects (node protocol §4, §6).
 */
final class JobRunner
{
    /** Every command server may send (commands.schema.json). */
    public const KNOWN_COMMANDS = [
        'config.set_secret',
        'domain.check',
        'domain.create',
        'domain.renew',
        'domain.transfer',
        'domain.transfer_status',
        'domain.info',
        'domain.update_nameservers',
        'domain.update_contacts',
        'domain.change_holder',
        'domain.add_ds',
        'domain.remove_ds',
        'domain.set_lock',
        'domain.auth_code',
        'domain.list',
    ];

    public function __construct(
        private readonly EppGateway $epp,
        private readonly StateStore $state,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  array<string, mixed>  $job
     * @return array{status: string, result?: array<string, mixed>|stdClass, error?: array{kind: string, code: string, message: string, retry_after: int|null}}
     */
    public function run(array $job): array
    {
        $command = is_string($job['command'] ?? null) ? $job['command'] : '';
        $data = is_array($job['payload'] ?? null) ? $job['payload'] : [];
        $payload = new Payload($command, $data);

        try {
            $result = match ($command) {
                'config.set_secret' => $this->setSecret($data),
                'domain.check' => (new DomainCheck($this->epp->session()))->run($this->domains($data)),
                'domain.list' => throw JobFailure::needsHuman('command_not_supported', "Traficom's EPP interface has no command that lists a registrar's domains; check them one by one with domain.info."),
                default => in_array($command, self::KNOWN_COMMANDS, true)
                    ? $this->domainCommand($command, $payload)
                    : throw JobFailure::needsHuman('unknown_command', 'The worker does not know the command '.mb_substr($command, 0, 50).'.'),
            };

            // Commands without data answer {} (an empty JSON object, not a list).
            return ['status' => 'succeeded', 'result' => $result === [] ? new stdClass : $result];
        } catch (JobFailure $failure) {
            return ['status' => 'failed', 'error' => $failure->toArray()];
        } catch (Throwable $exception) {
            // A bug in the worker, not an answer from the registry: never a refund, never a blind retry.
            return ['status' => 'failed', 'error' => JobFailure::needsHuman('worker_error', 'The worker failed unexpectedly ('.$exception::class.'); see the worker log on node.')->toArray()];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function domainCommand(string $command, Payload $payload): array
    {
        // Payload problems are found before the session is touched.
        $domain = $payload->domain();
        $session = $this->epp->session();
        $domains = new Domains($session, new Contacts($session, $this->state));

        return match ($command) {
            'domain.create' => $domains->create($payload),
            'domain.renew' => $domains->renew($domain, $payload->years(), $payload->date('current_expiry')),
            'domain.transfer' => $domains->transfer($domain, $payload->secret('auth_code'), $payload->optionalNameservers()),
            'domain.transfer_status' => $domains->transferStatus($domain),
            'domain.info' => $domains->info($domain),
            'domain.update_nameservers' => $this->done(fn () => $domains->updateNameservers($domain, $payload->nameservers())),
            'domain.update_contacts' => $domains->updateContacts($domain, $payload),
            'domain.change_holder' => $domains->changeHolder($domain, $payload),
            'domain.add_ds' => $this->done(fn () => $domains->addDs($domain, $payload->ds())),
            'domain.remove_ds' => $this->done(fn () => $domains->removeDs($domain, $payload->ds())),
            'domain.set_lock' => $this->done(fn () => $domains->setLock($domain, $payload->bool('locked'))),
            'domain.auth_code' => $domains->authCode($domain),
            default => throw JobFailure::needsHuman('unknown_command', 'The worker does not know the command '.mb_substr($command, 0, 50).'.'),
        };
    }

    /**
     * @param  callable(): void  $change
     * @return array{}
     */
    private function done(callable $change): array
    {
        $change();

        return [];
    }

    /**
     * @param  array<array-key, mixed>  $payload
     * @return array{key: string, fingerprint: string, applied_at: string}
     */
    private function setSecret(array $payload): array
    {
        $key = $payload['key'] ?? null;
        $salt = $payload['salt'] ?? null;
        $sealed = $payload['sealed'] ?? null;

        if ($key !== 'fi_epp_password' || ! is_string($salt) || preg_match('/^[0-9a-f]{32}$/', $salt) !== 1 || ! is_string($sealed)) {
            throw JobFailure::needsHuman('invalid_payload', 'The config.set_secret job is incomplete.');
        }

        $value = $this->state->openSealed($sealed);
        $this->state->savePassword($value);
        $this->epp->passwordChanged();

        return [
            'key' => $key,
            // Server compares this with its own sha256(salt ∥ value) to know the right password arrived.
            'fingerprint' => substr(hash('sha256', $salt.$value), 0, 16),
            'applied_at' => (new DateTimeImmutable('@'.(int) $this->clock->now()))->format(DATE_ATOM),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $payload
     * @return list<string>
     */
    private function domains(array $payload): array
    {
        $domains = [];

        foreach (is_array($payload['domains'] ?? null) ? $payload['domains'] : [] as $domain) {
            if (! is_string($domain) || preg_match('/^[a-z0-9.-]{1,253}$/', $domain) !== 1) {
                throw JobFailure::needsHuman('invalid_payload', 'The domain.check job has a name that is not a lower-case ASCII domain.');
            }

            $domains[] = $domain;
        }

        if ($domains === []) {
            throw JobFailure::needsHuman('invalid_payload', 'The domain.check job has no names.');
        }

        return $domains;
    }
}
