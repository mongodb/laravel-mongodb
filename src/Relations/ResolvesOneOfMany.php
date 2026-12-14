<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Relations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use MongoDB\Laravel\Query\BsonValueKey;
use Override;

use function array_key_first;
use function array_map;
use function assert;
use function is_array;
use function is_string;
use function strtolower;

/**
 * MongoDB has no join for the one-of-many subquery, so the subquery is sorted on
 * the aggregated columns and the relation keeps the first document of each parent.
 *
 * @internal
 */
trait ResolvesOneOfMany
{
    /** @inheritdoc */
    #[Override]
    protected function newOneOfManySubQuery($groupBy, $columns = null, $aggregate = null)
    {
        $candidate = $this->oneOfManySubQuery;

        if ($candidate === null) {
            $candidate = $this->query->getModel()
                ->newQuery()
                ->withoutGlobalScopes($this->removedScopes());

            $this->orderOneOfManyColumn($candidate, $columns, $aggregate);
            $this->addOneOfManySubQueryConstraints($candidate, column: null, aggregate: $aggregate);

            return $candidate;
        }

        // ofMany() adds one sort column per call and runs its closure on every
        // returned query. Later sorts belong on the candidate that is executed;
        // the clone absorbs the repeated closure.
        $this->orderOneOfManyColumn($candidate, $columns, $aggregate);

        return $candidate->clone();
    }

    /** @inheritdoc */
    #[Override]
    protected function addOneOfManyJoinSubQuery(Builder $parent, Builder $subQuery, $on)
    {
        // The per-column queries share one sorted candidate. Only the join onto
        // the relation query is real: it keeps the first document of each parent.
        if ($parent !== $this->query) {
            return;
        }

        $candidate = $this->oneOfManySubQuery ?? $subQuery;

        $parent->beforeQuery(function (QueryBuilder $query) use ($candidate): void {
            $candidate->applyBeforeQueryCallbacks();

            $query->whereIn($this->related->getKeyName(), $this->pickOneOfManyKeys($candidate));
        });
    }

    /** @param array<mixed>|null $columns */
    private function orderOneOfManyColumn(Builder $subQuery, mixed $columns, mixed $aggregate): void
    {
        if (! is_array($columns) || $columns === []) {
            return;
        }

        $column = $columns[array_key_first($columns)];
        assert(is_string($column));

        $subQuery->orderBy($column, strtolower((string) $aggregate) === 'max' ? 'desc' : 'asc');
    }

    /** @return list<mixed> */
    private function pickOneOfManyKeys(Builder $subQuery): array
    {
        $groupColumns = (array) $this->getOneOfManySubQuerySelectColumns();

        return $subQuery->get()
            ->uniqueStrict(static fn (Model $model): array => array_map(
                static fn (string $column): ?string => BsonValueKey::of($model->getAttribute($column)),
                $groupColumns,
            ))
            ->modelKeys();
    }
}
