<?php

namespace App\Api\Spec;

use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Validator;

/**
 * Holds what a call sends to the endpoint's own description (P74), and says in plain words what doesn't fit, field by field.
 */
final class InputCheck
{
    private const TYPES = [
        'string' => 'text', 'integer' => 'a whole number', 'number' => 'a number', 'boolean' => 'true or false',
        'array' => 'a list', 'object' => 'an object', 'null' => 'null',
    ];

    private const FORMATS = [
        'date' => 'It has to be a date, such as 1990-05-17.',
        'date-time' => 'It has to be a date and time, such as 2027-01-31T09:30:00Z.',
        'email' => 'It has to be an email address.',
    ];

    /**
     * @param  array<string, mixed>  $schema
     * @param  mixed  $data  As json_decode gives it, with objects
     * @return array<string, list<string>> Field => what is wrong with it. Empty when everything fits
     */
    public static function problems(array $schema, mixed $data): array
    {
        $validator = new Validator(max_errors: 20, stop_at_first_error: false);
        $error = $validator->validate($data, json_decode((string) json_encode($schema)))->error();
        $problems = [];

        if ($error !== null) {
            self::collect($error, $problems);
        }

        return $problems;
    }

    /**
     * Query parameters come as text; those that are numbers or switches become what the description says they are.
     *
     * @param  array<string, array<string, mixed>>  $parameters
     * @param  array<array-key, mixed>  $sent
     * @return array<string, mixed>
     */
    public static function typed(array $parameters, array $sent): array
    {
        $typed = [];

        foreach ($sent as $name => $value) {
            $type = $parameters[$name]['type'] ?? null;

            $typed[(string) $name] = match (true) {
                $type === 'integer' && is_string($value) && preg_match('/^-?\d{1,9}$/', $value) === 1 => (int) $value,
                $type === 'boolean' && in_array($value, ['true', '1'], true) => true,
                $type === 'boolean' && in_array($value, ['false', '0'], true) => false,
                default => $value,
            };
        }

        return $typed;
    }

    /**
     * The errors at the ends of the tree: the ones above only say that something below is wrong.
     *
     * @param  array<string, list<string>>  $problems
     */
    private static function collect(ValidationError $error, array &$problems): void
    {
        if ($error->subErrors() !== []) {
            foreach ($error->subErrors() as $below) {
                self::collect($below, $problems);
            }

            return;
        }

        $path = implode('.', $error->data()->fullPath());
        $rules = (array) $error->schema()->info()->data();
        $sent = $error->data()->value();
        $rule = $rules[$error->keyword()] ?? null;
        $about = is_string($rules['description'] ?? null) ? $rules['description'] : '';

        if ($error->keyword() === 'required') {
            foreach (array_diff((array) $rule, array_keys((array) $sent)) as $missing) {
                $problems[self::under($path, (string) $missing)][] = 'This is needed.';
            }

            return;
        }

        if ($error->keyword() === 'additionalProperties') {
            foreach (array_diff(array_keys((array) $sent), array_keys((array) ($rules['properties'] ?? []))) as $unknown) {
                $problems[self::under($path, (string) $unknown)][] = 'There is no such field here.';
            }

            return;
        }

        $problems[$path === '' ? 'body' : $path][] = match ($error->keyword()) {
            'type' => 'It has to be '.implode(' or ', array_map(fn (mixed $type): string => self::TYPES[(string) $type] ?? (string) $type, (array) $rule)).'.',
            'enum' => 'It has to be one of: '.implode(', ', array_map(fn (mixed $value): string => $value === null ? 'null' : (string) $value, (array) $rule)).'.',
            'minLength' => $rule === 1 ? 'It can’t be empty.' : "It has to have at least {$rule} characters.",
            'maxLength' => "It can have at most {$rule} characters.",
            'minimum' => "It has to be at least {$rule}.",
            'maximum' => "It can be at most {$rule}.",
            'minItems' => $rule === 1 ? 'It can’t be empty.' : "It has to have at least {$rule} of them.",
            'maxItems' => "It can have at most {$rule} of them.",
            'uniqueItems' => 'The same thing is in it twice.',
            'format' => self::FORMATS[(string) $rule] ?? 'It isn’t written the way it should be.',
            default => trim('It isn’t written the way it should be. '.$about),
        };
    }

    private static function under(string $path, string $field): string
    {
        return $path === '' ? $field : "{$path}.{$field}";
    }
}
