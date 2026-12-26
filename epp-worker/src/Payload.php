<?php

namespace Northname\EppWorker;

/**
 * Typed access to a job payload. Anything malformed is a server bug, not a registry answer, so it becomes
 * "needs a person" and nothing is sent to Traficom.
 */
final class Payload
{
    /**
     * @param  array<array-key, mixed>  $data
     */
    public function __construct(private readonly string $command, private readonly array $data) {}

    public function domain(string $key = 'domain'): string
    {
        $value = $this->data[$key] ?? null;

        if (! is_string($value) || preg_match('/^(?=.{1,253}$)[a-z0-9-]+(\.[a-z0-9-]+)+$/', $value) !== 1) {
            throw $this->invalid("{$key} is not a lower-case ASCII domain name");
        }

        return $value;
    }

    public function years(): int
    {
        $value = $this->data['years'] ?? null;

        if (! is_int($value) || $value < 1 || $value > 10) {
            throw $this->invalid('years must be 1 to 10');
        }

        return $value;
    }

    public function date(string $key): string
    {
        $value = $this->data[$key] ?? null;

        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            throw $this->invalid("{$key} must be a YYYY-MM-DD date");
        }

        return $value;
    }

    public function bool(string $key): bool
    {
        $value = $this->data[$key] ?? null;

        if (! is_bool($value)) {
            throw $this->invalid("{$key} must be true or false");
        }

        return $value;
    }

    public function secret(string $key): string
    {
        $value = $this->data[$key] ?? null;

        if (! is_string($value) || $value === '') {
            throw $this->invalid("{$key} is missing");
        }

        return $value;
    }

    /**
     * A secret the job may leave out.
     */
    public function optionalSecret(string $key): ?string
    {
        return ($this->data[$key] ?? null) === null ? null : $this->secret($key);
    }

    /**
     * Nameservers the job may leave out: none then.
     *
     * @return list<array{hostname: string, addresses: list<string>}>
     */
    public function optionalNameservers(): array
    {
        return ($this->data['nameservers'] ?? null) === null ? [] : $this->nameservers();
    }

    /**
     * @return list<array{hostname: string, addresses: list<string>}>
     */
    public function nameservers(): array
    {
        $value = $this->data['nameservers'] ?? null;

        if (! is_array($value)) {
            throw $this->invalid('nameservers must be a list');
        }

        $nameservers = [];

        foreach ($value as $entry) {
            $hostname = is_array($entry) ? ($entry['hostname'] ?? null) : null;

            if (! is_string($hostname) || preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)+$/', $hostname) !== 1) {
                throw $this->invalid('a nameserver has no valid hostname');
            }

            $addresses = [];

            foreach (is_array($entry['addresses'] ?? null) ? $entry['addresses'] : [] as $address) {
                if (! is_string($address) || filter_var($address, FILTER_VALIDATE_IP) === false) {
                    throw $this->invalid("{$hostname} has an address that is not an IP address");
                }

                $addresses[] = $address;
            }

            $nameservers[] = ['hostname' => $hostname, 'addresses' => $addresses];
        }

        return $nameservers;
    }

    /**
     * @return array{key_tag: int, algorithm: int, digest_type: int, digest: string}
     */
    public function ds(): array
    {
        $ds = $this->data['ds'] ?? null;

        if (! is_array($ds)
            || ! is_int($ds['key_tag'] ?? null) || ! is_int($ds['algorithm'] ?? null) || ! is_int($ds['digest_type'] ?? null)
            || ! is_string($ds['digest'] ?? null) || preg_match('/^[0-9a-fA-F]+$/', $ds['digest']) !== 1) {
            throw $this->invalid('the DS record is incomplete');
        }

        return ['key_tag' => $ds['key_tag'], 'algorithm' => $ds['algorithm'], 'digest_type' => $ds['digest_type'], 'digest' => strtolower($ds['digest'])];
    }

    /**
     * The registrant of a contact set.
     *
     * @return array<array-key, mixed>
     */
    public function registrant(): array
    {
        $contacts = $this->data['contacts'] ?? null;
        $registrant = is_array($contacts) ? ($contacts['registrant'] ?? null) : null;

        if (! is_array($registrant)) {
            throw $this->invalid('there is no registrant contact');
        }

        return $registrant;
    }

    private function invalid(string $problem): JobFailure
    {
        return JobFailure::needsHuman('invalid_payload', "The {$this->command} job is invalid: {$problem}. Nothing was sent to Traficom.");
    }
}
