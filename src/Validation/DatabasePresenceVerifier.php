<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Validation;

use DateTimeInterface;
use MongoDB\BSON\Decimal128;
use MongoDB\BSON\Regex;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Laravel\Query\Builder;
use Override;
use Stringable;

use function array_filter;
use function array_map;
use function array_unique;
use function count;
use function floor;
use function implode;
use function is_bool;
use function is_float;
use function is_int;
use function is_numeric;
use function is_scalar;
use function is_string;
use function mb_convert_case;
use function preg_quote;
use function sprintf;
use function var_export;

use const MB_CASE_FOLD_SIMPLE;

class DatabasePresenceVerifier extends \Illuminate\Validation\DatabasePresenceVerifier
{
    /** Count the number of objects in a collection having the given value. */
    #[Override]
    public function getCount($collection, $column, $value, $excludeId = null, $idColumn = null, array $extra = [])
    {
        $query = $this->table($collection);

        // A regular expression only matches strings, and is not cast to ObjectId like a plain value
        if (is_string($value)) {
            $regex = new Regex('^' . preg_quote($value) . '$', 'i');
            $query->where(fn ($query) => $query->where($column, '=', $regex)->orWhere($column, '=', $value));
        } else {
            // The 3-argument form rejects an operator document read from unvalidated input
            $query->where($column, '=', $value);
        }

        if ($excludeId !== null && $excludeId !== 'NULL') {
            $query->where($idColumn ?: 'id', '<>', $excludeId);
        }

        return $this->addConditions($query, $extra)->count();
    }

    /** Count the number of objects in a collection with the given values. */
    #[Override]
    public function getMultiCount($collection, $column, array $values, array $extra = [])
    {
        // Nothing can match an empty array. Return early to avoid matching an empty string.
        if ($values === []) {
            return 0;
        }

        $query = $this->table($collection);

        // The verifier is also used for the SQL connections
        if (! $query instanceof Builder) {
            return parent::getMultiCount($collection, $column, $values, $extra);
        }

        $query->where(function ($query) use ($column, $values) {
            $query->whereIn($column, $values);

            // Generates a regex like '/^(a|b|c)$/i' which can query multiple strings
            $strings = array_filter($values, is_string(...));
            if ($strings !== []) {
                $regex = new Regex('^(' . implode('|', array_map(preg_quote(...), $strings)) . ')$', 'i');
                $query->orWhere($column, 'regex', $regex);
            }
        });

        $this->addConditions($query, $extra);

        // Any matching document holds the only value, which can be an array or an enum
        if (count($values) === 1) {
            return $query->count();
        }

        // Several documents can hold the same value, and an array field also returns its other items
        $found = [];
        foreach ($query->distinct()->pluck($column) as $value) {
            if (is_scalar($value) || $value instanceof Stringable) {
                $found[$this->comparableValue($value)] = true;
            }
        }

        return count(array_unique(array_filter(
            $values,
            fn ($value) => isset($found[$this->comparableValue($value)]),
        )));
    }

    /** Convert a value to a string that is equal for the values that the query considers equal. */
    private function comparableValue(mixed $value): string
    {
        // 1.50 is equal to 1.5
        if ($value instanceof Decimal128 && is_numeric((string) $value)) {
            $value = 0 + (string) $value;
        }

        return match (true) {
            is_bool($value) => 'bool:' . (int) $value,
            is_int($value) => 'number:' . $value,
            // A cast to string would round the number and use an exponent from 1.0E+15
            is_float($value) => 'number:' . (floor($value) === $value ? sprintf('%.0F', $value) : var_export($value, true)),
            $value instanceof DateTimeInterface => 'string:' . new UTCDateTime($value),
            default => 'string:' . mb_convert_case((string) $value, MB_CASE_FOLD_SIMPLE),
        };
    }
}
