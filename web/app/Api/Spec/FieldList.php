<?php

namespace App\Api\Spec;

/**
 * A description as the documentation's tables show it (P74): a row for each field, those inside others too, such as
 * `domains[].name`.
 *
 * @phpstan-type Field array{name: string, type: string, shape: ?string, needed: bool, about: string, values: list<string>}
 */
final class FieldList
{
    /**
     * @param  array<string, mixed>  $shape  An object
     * @return list<Field>
     */
    public static function of(array $shape, string $inside = ''): array
    {
        $needed = $shape['required'] ?? [];
        $rows = [];

        foreach ($shape['properties'] ?? [] as $name => $field) {
            $row = self::row($inside.$name, $field, in_array($name, $needed, true));
            $rows[] = $row;

            // What a shared shape holds is told once, under its own name.
            $within = $field['items'] ?? $field;

            if (isset($within['properties'])) {
                array_push($rows, ...self::of($within, $inside.$name.(isset($field['items']) ? '[].' : '.')));
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $field
     * @return Field
     */
    public static function row(string $name, array $field, bool $needed): array
    {
        $isList = ($field['type'] ?? null) === 'array' || (is_array($field['type'] ?? null) && in_array('array', $field['type'], true));
        $item = $isList ? $field['items'] : $field;
        $orNull = isset($field['anyOf']) || (is_array($field['type'] ?? null) && in_array('null', $field['type'], true));
        $ref = $item['$ref'] ?? $item['anyOf'][0]['$ref'] ?? null;
        $shape = is_string($ref) ? substr($ref, strlen('#/components/schemas/')) : null;
        $type = $shape ?? self::type($item);

        return [
            'name' => $name,
            'type' => ($isList ? "list of {$type}" : $type).($orNull ? ' or null' : ''),
            'shape' => $shape,
            'needed' => $needed,
            // A shared shape without words of its own here is told in the words it has everywhere.
            'about' => (string) ($field['description'] ?? $item['description'] ?? ($shape === null ? '' : Shapes::all()[$shape]['description'] ?? '')),
            'values' => array_values(array_map(strval(...), array_filter($item['enum'] ?? [], fn (mixed $value): bool => $value !== null))),
        ];
    }

    /**
     * The shared shapes an endpoint's answers are made of, with those inside them, in the order they are met.
     *
     * @param  list<Endpoint>  $endpoints
     * @return array<string, array<string, mixed>>
     */
    public static function shapes(array $endpoints): array
    {
        $all = Shapes::all();
        $met = [];
        $look = array_map(fn (string $name): string => rtrim($name, '[]'), array_filter(array_merge(...array_map(fn (Endpoint $endpoint): array => array_values($endpoint->answers), $endpoints))));

        while ($look !== []) {
            $name = array_shift($look);

            if (! isset($met[$name])) {
                $met[$name] = $all[$name];
                preg_match_all('~#/components/schemas/(\w+)~', (string) json_encode($all[$name], JSON_UNESCAPED_SLASHES), $inside);
                $look = [...$inside[1], ...$look];
            }
        }

        return $met;
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private static function type(array $field): string
    {
        $type = is_array($field['type'] ?? null) ? $field['type'][0] : ($field['type'] ?? '');

        return match (true) {
            ($field['format'] ?? null) === 'date-time' => 'time',
            ($field['format'] ?? null) === 'date' => 'date',
            $type === 'string' => 'text',
            $type === 'integer' => 'whole number',
            $type === 'boolean' => 'true or false',
            default => (string) $type,
        };
    }
}
