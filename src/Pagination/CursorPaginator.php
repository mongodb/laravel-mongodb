<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Pagination;

use DateTimeInterface;
use Illuminate\Pagination\CursorPaginator as LaravelCursorPaginator;
use Override;

/**
 * Keeps the fractional seconds and the timezone of a date in a cursor.
 * Laravel casts a date to a string with whole seconds, which makes the next
 * page repeat the records that share the boundary second.
 *
 * @template TKey of array-key
 * @template TValue
 * @extends LaravelCursorPaginator<TKey, TValue>
 */
class CursorPaginator extends LaravelCursorPaginator
{
    /** @inheritdoc */
    #[Override]
    protected function ensureParameterIsPrimitive($parameter)
    {
        if ($parameter instanceof DateTimeInterface) {
            return $parameter->format('Y-m-d\TH:i:s.vP');
        }

        return parent::ensureParameterIsPrimitive($parameter);
    }
}
