<?php

namespace Northname\EppWorker\Epp;

/**
 * A byte stream to an EPP server that sends and receives whole frames (RFC 5734).
 */
interface Connection
{
    /**
     * @throws ConnectionFailed
     */
    public function send(string $xml): void;

    /**
     * @throws ConnectionFailed
     */
    public function receive(): string;

    public function close(): void;
}
