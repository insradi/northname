<?php

namespace App\Health\Dns;

use App\Enums\DnssecValidation;

/**
 * DNS from memory, for tests (P64). A nameserver that was given no answer for a question doesn't reply (a timeout);
 * the resolver answers questions it wasn't given with an empty NOERROR; validation is unknown unless set.
 */
class FakeDnsLookup implements DnsLookup
{
    /** @var array<string, DnsAnswer> */
    private array $servers = [];

    /** @var array<string, DnsAnswer> */
    private array $resolver = [];

    /** @var array<string, DnssecValidation> */
    private array $validations = [];

    /** @var list<string> */
    public array $asked = [];

    public function onServer(string $server, string $name, string $type, DnsAnswer $answer): self
    {
        $this->servers[self::key($server, $name, $type)] = $answer;

        return $this;
    }

    public function onResolver(string $name, string $type, DnsAnswer $answer): self
    {
        $this->resolver[self::key('', $name, $type)] = $answer;

        return $this;
    }

    public function validates(string $name, DnssecValidation $validation): self
    {
        $this->validations[strtolower(rtrim($name, '.'))] = $validation;

        return $this;
    }

    /**
     * Forgets what a nameserver answers, so it stops replying.
     */
    public function silence(string $server): self
    {
        foreach (array_keys($this->servers) as $key) {
            if (str_starts_with($key, strtolower($server).'|')) {
                unset($this->servers[$key]);
            }
        }

        return $this;
    }

    public function ask(string $server, string $name, string $type): DnsAnswer
    {
        $this->asked[] = "@{$server} {$name} {$type}";

        return $this->servers[self::key($server, $name, $type)] ?? DnsAnswer::timeout();
    }

    public function resolve(string $name, string $type): DnsAnswer
    {
        $this->asked[] = "{$name} {$type}";

        return $this->resolver[self::key('', $name, $type)] ?? new DnsAnswer(DnsAnswer::NOERROR);
    }

    public function validation(string $name, string $type): DnssecValidation
    {
        return $this->validations[strtolower(rtrim($name, '.'))] ?? DnssecValidation::Unknown;
    }

    /**
     * An answer with records, all owned by $name: $data per type, such as ['A' => ['192.0.2.1']].
     *
     * @param  array<string, list<string>>  $records
     */
    public static function answer(string $name, array $records, bool $authoritative = true, string $section = 'answer'): DnsAnswer
    {
        $lines = [];

        foreach ($records as $type => $values) {
            foreach ($values as $value) {
                $lines[] = new DnsRecordLine(strtolower(rtrim($name, '.')), $type, 3600, $value);
            }
        }

        return match ($section) {
            'authority' => new DnsAnswer(DnsAnswer::NOERROR, $authoritative, [], $lines),
            default => new DnsAnswer(DnsAnswer::NOERROR, $authoritative, $lines),
        };
    }

    private static function key(string $server, string $name, string $type): string
    {
        return strtolower($server).'|'.strtolower(rtrim($name, '.')).'|'.strtoupper($type);
    }
}
