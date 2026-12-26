<?php

namespace Northname\EppWorker\Epp;

/**
 * RFC 5734 framing: every EPP message is preceded by a 4-byte big-endian length that counts itself too.
 */
final class Frame
{
    /** Bigger than any answer Traficom sends; a larger length means the stream is out of step. */
    public const MAX_BYTES = 16 * 1024 * 1024;

    public static function encode(string $xml): string
    {
        return pack('N', strlen($xml) + 4).$xml;
    }

    /**
     * The payload length announced by a 4-byte header.
     *
     * @throws ConnectionFailed When the header is impossible
     */
    public static function payloadLength(string $header): int
    {
        if (strlen($header) !== 4) {
            throw new ConnectionFailed('Incomplete EPP frame header.');
        }

        /** @var array{1: int} $unpacked */
        $unpacked = unpack('N', $header);
        $total = $unpacked[1];

        if ($total < 4 || $total > self::MAX_BYTES) {
            throw new ConnectionFailed("Impossible EPP frame length {$total}.");
        }

        return $total - 4;
    }
}
