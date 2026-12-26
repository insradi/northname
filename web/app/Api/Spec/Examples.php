<?php

namespace App\Api\Spec;

/**
 * Examples for the documentation (P74), made from the descriptions, so that they can't show something the API doesn't do. The
 * tests hold them to the descriptions too.
 */
final class Examples
{
    private const JSON = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /**
     * An example of what a shape describes.
     *
     * @param  array<string, mixed>  $shape
     */
    public static function of(array $shape): mixed
    {
        return self::value(Shapes::writtenOut($shape));
    }

    /**
     * @param  array<string, mixed>  $shape
     */
    public static function json(array $shape): string
    {
        return (string) json_encode(self::of($shape), self::JSON);
    }

    /**
     * The call from a command line, with the token in $TOKEN.
     */
    public static function curl(Endpoint $endpoint): string
    {
        $lines = [];

        if ($endpoint->method !== 'GET' && ! ($endpoint->method === 'POST' && $endpoint->sample !== null)) {
            $lines[] = "-X {$endpoint->method}";
        }

        $lines[] = '-H "Authorization: Bearer $TOKEN"';

        if ($endpoint->buys) {
            $lines[] = '-H "Idempotency-Key: $(uuidgen)"';
        }

        if ($endpoint->sample !== null) {
            $lines[] = '-H "Content-Type: application/json"';
            $lines[] = "-d '".json_encode($endpoint->sample, self::JSON & ~JSON_PRETTY_PRINT)."'";
        }

        if ($endpoint->pdf) {
            $lines[] = '-o invoice.pdf';
        }

        return 'curl "'.url('/api/v1').self::address($endpoint)."\" \\\n  ".implode(" \\\n  ", $lines);
    }

    /**
     * The same in PHP, with the function `api()` that the documentation starts with.
     */
    public static function php(Endpoint $endpoint): string
    {
        $arguments = ["'{$endpoint->method}'", "'".self::address($endpoint)."'"];

        if ($endpoint->sample !== null) {
            $arguments[] = self::literal($endpoint->sample);
        }

        if ($endpoint->buys) {
            $arguments[] = 'key: $orderKey';
        }

        return ($endpoint->pdf ? '$pdf' : '$answer').' = api('.implode(', ', $arguments).');';
    }

    /**
     * The address with its examples filled in, and the parameters it can't do without.
     */
    public static function address(Endpoint $endpoint): string
    {
        $uri = $endpoint->uri;

        foreach ($endpoint->path as $name => $schema) {
            $uri = str_replace('{'.$name.'}', (string) self::value($schema), $uri);
        }

        $query = [];

        foreach ($endpoint->needs as $name) {
            $query[] = $name.'='.self::value($endpoint->query[$name]);
        }

        return $uri.($query === [] ? '' : '?'.implode('&', $query));
    }

    /**
     * @param  array<string, mixed>  $shape
     */
    private static function value(array $shape): mixed
    {
        if (isset($shape['examples'][0])) {
            return $shape['examples'][0];
        }

        if (isset($shape['anyOf'][0])) {
            return self::value($shape['anyOf'][0]);
        }

        $type = is_array($shape['type'] ?? null) ? $shape['type'][0] : ($shape['type'] ?? null);

        return match ($type) {
            'object' => (object) array_map(self::value(...), $shape['properties'] ?? []),
            'array' => [self::value($shape['items'])],
            default => null,
        };
    }

    /**
     * A PHP array as people write it.
     */
    private static function literal(mixed $value, int $depth = 1): string
    {
        if (! is_array($value)) {
            return var_export($value, true);
        }

        $isList = array_is_list($value);
        $parts = [];

        foreach ($value as $key => $part) {
            $parts[] = ($isList ? '' : var_export($key, true).' => ').self::literal($part, $depth + 1);
        }

        $line = '['.implode(', ', $parts).']';

        // Broken over lines once it gets long.
        return strlen($line) <= 70
            ? $line
            : "[\n".implode('', array_map(fn (string $part): string => str_repeat('    ', $depth).$part.",\n", $parts)).str_repeat('    ', $depth - 1).']';
    }
}
