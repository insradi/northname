<?php

namespace App\Tools\Whois;

/**
 * What the WHOIS lookup can say about a domain (P70, App\Tools\Whois\WhoisTool).
 */
final readonly class WhoisAnswer
{
    /** The reader's browser asks the registry itself, at `$address`. */
    public const ASK = 'ask';

    public const RECORD = 'record';

    /** The registry says nobody has it. */
    public const FREE = 'free';

    /** Its registry has no public record in a form a program can read. */
    public const ELSEWHERE = 'elsewhere';

    /** The registry gave no usable answer. */
    public const SILENT = 'silent';

    /** The registry has been asked enough for now, by everybody together. */
    public const LATER = 'later';

    /**
     * @param  string  $domain  The part of the name that is registered
     * @param  string  $ending  Its ending, without the dot
     * @param  bool  $sold  Whether the ending is on sale here
     * @param  bool  $sure  Whether "no such domain" from the registry means that nobody has it
     * @param  string|null  $source  Who answered, or who is asked: "rdap.example"
     */
    public function __construct(
        public string $kind,
        public string $domain,
        public string $ending,
        public bool $sold,
        public bool $sure = true,
        public ?string $source = null,
        public ?string $address = null,
        public ?WhoisRecord $record = null,
    ) {}
}
