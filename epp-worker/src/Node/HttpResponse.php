<?php

namespace Northname\EppWorker\Node;

final readonly class HttpResponse
{
    /** @var array<string, string> Header names in lower case */
    public array $headers;

    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(public int $status, array $headers, public string $body)
    {
        $this->headers = array_change_key_case($headers, CASE_LOWER);
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
