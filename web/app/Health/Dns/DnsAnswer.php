<?php

namespace App\Health\Dns;

/**
 * An answer to one DNS question (P64): the response code, whether the server answered with authority, and the
 * records of each section. TIMEOUT and ERROR are ours: nothing came back, or the question could not be sent.
 */
final readonly class DnsAnswer
{
    public const NOERROR = 'NOERROR';

    public const NXDOMAIN = 'NXDOMAIN';

    public const SERVFAIL = 'SERVFAIL';

    public const REFUSED = 'REFUSED';

    public const TIMEOUT = 'TIMEOUT';

    public const ERROR = 'ERROR';

    /**
     * @param  list<DnsRecordLine>  $answer
     * @param  list<DnsRecordLine>  $authority
     * @param  list<DnsRecordLine>  $additional
     */
    public function __construct(
        public string $status,
        public bool $authoritative = false,
        public array $answer = [],
        public array $authority = [],
        public array $additional = [],
    ) {}

    public static function timeout(): self
    {
        return new self(self::TIMEOUT);
    }

    /**
     * Whether a server answered at all, whatever it said.
     */
    public function reached(): bool
    {
        return $this->status !== self::TIMEOUT && $this->status !== self::ERROR;
    }

    /**
     * The data of the records of one type in a section, optionally only those owned by $name.
     *
     * @param  'answer'|'authority'|'additional'  $section
     * @return list<string>
     */
    public function data(string $type, ?string $name = null, string $section = 'answer'): array
    {
        $data = [];
        $records = match ($section) {
            'answer' => $this->answer,
            'authority' => $this->authority,
            'additional' => $this->additional,
        };

        foreach ($records as $record) {
            if ($record->type === $type && ($name === null || $record->name === $name)) {
                $data[] = $record->data;
            }
        }

        return $data;
    }
}
