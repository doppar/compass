<?php

namespace Doppar\Compass\Indexing;

use Doppar\Compass\Exceptions\CompassException;

enum FieldType: string
{
    case String = 'string';
    case Strings = 'string[]';
    case Integer = 'integer';
    case Float = 'float';
    case Boolean = 'boolean';
    case DateTime = 'datetime';

    /**
     * Get the field type that matches a model cast.
     *
     * @param string|null $cast
     * @return self
     */
    public static function fromCast(?string $cast): self
    {
        $cast = strtolower(explode(':', (string) $cast, 2)[0]);

        return match ($cast) {
            'int', 'integer' => self::Integer,
            'float', 'double', 'decimal' => self::Float,
            'bool', 'boolean' => self::Boolean,
            'date', 'datetime', 'timestamp' => self::DateTime,
            'array', 'json', 'collection' => self::Strings,
            default => self::String,
        };
    }

    /**
     * Determine if the type holds text that can be searched.
     *
     * @return bool
     */
    public function isText(): bool
    {
        return $this === self::String || $this === self::Strings;
    }

    /**
     * Convert a value to the form stored in a search index.
     *
     * @param mixed $value
     * @return string|int|float|bool|list<string>|null
     * @throws CompassException
     */
    public function normalize(mixed $value): string|int|float|bool|array|null
    {
        $value = $this->unwrap($value);

        if ($value === null) {
            return null;
        }

        return match ($this) {
            self::String => is_array($value) ? implode(' ', $this->flatten($value)) : (string) $value,
            self::Strings => is_array($value) ? $this->flatten($value) : [(string) $value],
            self::Integer => (int) $value,
            self::Float => (float) $value,
            self::Boolean => is_string($value) ? filter_var($value, FILTER_VALIDATE_BOOLEAN) : (bool) $value,
            self::DateTime => $this->timestamp($value),
        };
    }

    /**
     * Reduce enums, collections and stringable objects to plain values.
     *
     * @param mixed $value
     * @return mixed
     * @throws CompassException
     */
    private function unwrap(mixed $value): mixed
    {
        return match (true) {
            $value instanceof \DateTimeInterface => $this === self::DateTime ? $value : $value->format('Y-m-d H:i:s'),
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \UnitEnum => $value->name,
            $value instanceof \Phaseolies\Support\Collection => $value->all(),
            $value instanceof \Traversable => iterator_to_array($value, false),
            $value instanceof \Stringable => (string) $value,
            is_object($value) => throw new CompassException(
                'Cannot index a value of type ' . get_debug_type($value) . '.'
            ),
            default => $value,
        };
    }

    /**
     * Collect the scalar values of a nested array as strings.
     *
     * @param array<mixed> $values
     * @return list<string>
     */
    private function flatten(array $values): array
    {
        $flat = [];

        array_walk_recursive($values, function (mixed $value) use (&$flat): void {
            $value = $this->unwrap($value);

            if (is_scalar($value) && $value !== '') {
                $flat[] = (string) $value;
            }
        });

        return $flat;
    }

    /**
     * Convert a date value to a Unix timestamp.
     *
     * @param mixed $value
     * @return int
     * @throws CompassException
     */
    private function timestamp(mixed $value): int
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->getTimestamp();
        }

        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return (int) $value;
        }

        $timestamp = is_string($value) ? strtotime($value) : false;

        if ($timestamp === false) {
            throw new CompassException('Cannot read [' . get_debug_type($value) . '] as a date.');
        }

        return $timestamp;
    }
}
