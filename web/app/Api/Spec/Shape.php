<?php

namespace App\Api\Spec;

use BackedEnum;

/**
 * JSON Schema (2020-12, which is what OpenAPI 3.1 uses) in few words. What an endpoint takes and gives is written once with
 * these (Endpoints, Shapes): the documentation shows it, calls are checked against it, and the tests hold every answer to it.
 */
final class Shape
{
    /**
     * @return array<string, mixed>
     */
    public static function text(string $about, ?string $example = null, ?int $min = null, ?int $max = null, ?string $pattern = null, ?string $format = null): array
    {
        return self::of('string', $about, $example, ['minLength' => $min, 'maxLength' => $max, 'pattern' => $pattern, 'format' => $format]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function whole(string $about, ?int $example = null, ?int $min = null, ?int $max = null): array
    {
        return self::of('integer', $about, $example, ['minimum' => $min, 'maximum' => $max]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function flag(string $about, ?bool $example = null): array
    {
        return self::of('boolean', $about, $example);
    }

    /**
     * @return array<string, mixed>
     */
    public static function moment(string $about, string $example = '2027-01-31T09:30:00Z'): array
    {
        return self::text($about, $example, format: 'date-time');
    }

    /**
     * @param  list<string|int>  $values
     * @return array<string, mixed>
     */
    public static function choice(string $about, array $values, string|int|null $example = null): array
    {
        return self::of(is_int($values[0] ?? null) ? 'integer' : 'string', $about, $example ?? $values[0] ?? null, ['enum' => $values]);
    }

    /**
     * @param  list<BackedEnum>  $cases
     * @return array<string, mixed>
     */
    public static function oneOf(string $about, array $cases, ?BackedEnum $example = null): array
    {
        return self::choice($about, array_map(fn (BackedEnum $case): string => (string) $case->value, $cases), $example === null ? null : (string) $example->value);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    public static function many(string $about, array $item, ?int $min = null, ?int $max = null, bool $unique = false): array
    {
        return self::of('array', $about, null, ['items' => $item, 'minItems' => $min, 'maxItems' => $max, 'uniqueItems' => $unique ?: null]);
    }

    /**
     * An object. In an answer every property is always there.
     *
     * @param  array<string, array<string, mixed>>  $properties
     * @return array<string, mixed>
     */
    public static function thing(string $about, array $properties): array
    {
        return self::of('object', $about, null, ['properties' => $properties, 'required' => array_keys($properties)]);
    }

    /**
     * What a call sends: only these fields, so that a misspelt one is noticed instead of ignored.
     *
     * @param  array<string, array<string, mixed>>  $properties
     * @param  list<string>  $required
     * @return array<string, mixed>
     */
    public static function input(array $properties, array $required = [], string $about = ''): array
    {
        return self::of('object', $about, null, [
            // An empty list would be written as [], which isn't an object.
            'properties' => $properties === [] ? null : $properties,
            'required' => $required === [] ? null : $required,
            'additionalProperties' => false,
        ]);
    }

    /**
     * @param  array<string, mixed>  $shape
     * @return array<string, mixed>
     */
    public static function orNull(array $shape): array
    {
        if (isset($shape['$ref'])) {
            return ['anyOf' => [$shape, ['type' => 'null']]];
        }

        if (isset($shape['enum'])) {
            $shape['enum'] = [...$shape['enum'], null];
        }

        return ['type' => [$shape['type'], 'null']] + $shape;
    }

    /**
     * One of the shared shapes (Shapes).
     *
     * @return array<string, mixed>
     */
    public static function named(string $name): array
    {
        return ['$ref' => '#/components/schemas/'.$name];
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private static function of(string $type, string $about, string|int|bool|null $example, array $rules = []): array
    {
        return array_filter([
            'type' => $type,
            'description' => $about === '' ? null : $about,
            ...$rules,
            'examples' => $example === null ? null : [$example],
        ], fn (mixed $value): bool => $value !== null);
    }
}
