<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Validation;

use MongoDB\BSON\Regex;
use Override;

use function array_filter;
use function array_map;
use function implode;
use function is_string;
use function preg_quote;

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

        foreach ($extra as $key => $extraValue) {
            $this->addWhere($query, $key, $extraValue);
        }

        return $query->count();
    }

    /** Count the number of objects in a collection with the given values. */
    #[Override]
    public function getMultiCount($collection, $column, array $values, array $extra = [])
    {
        // Nothing can match an empty array. Return early to avoid matching an empty string.
        if ($values === []) {
            return 0;
        }

        $query = $this->table($collection)->where(function ($query) use ($column, $values) {
            $query->whereIn($column, $values);

            // Generates a regex like '/^(a|b|c)$/i' which can query multiple strings
            $strings = array_filter($values, is_string(...));
            if ($strings !== []) {
                $regex = new Regex('^(' . implode('|', array_map(preg_quote(...), $strings)) . ')$', 'i');
                $query->orWhere($column, 'regex', $regex);
            }
        });

        foreach ($extra as $key => $extraValue) {
            $this->addWhere($query, $key, $extraValue);
        }

        return $query->count();
    }
}
