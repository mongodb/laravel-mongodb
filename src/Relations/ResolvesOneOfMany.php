<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Relations;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use InvalidArgumentException;
use MongoDB\Laravel\Query\BsonValueKey;
use Override;

use function array_key_exists;
use function array_map;
use function in_array;
use function is_string;
use function sprintf;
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
    public function ofMany($column = 'id', $aggregate = 'MAX', $relation = null)
    {
        $this->isOneOfMany = true;

        $this->relationName = $relation ?: $this->getDefaultOneOfManyJoinAlias(
            $this->guessRelationship(),
        );

        $keyName = $this->query->getModel()->getKeyName();

        $columns = is_string($column) ? [
            $column => $aggregate,
            $keyName => $aggregate,
        ] : $column;

        if (! array_key_exists($keyName, $columns)) {
            $columns[$keyName] = 'MAX';
        }

        $subQuery = $this->query->getModel()
            ->newQuery()
            ->withoutGlobalScopes($this->removedScopes());

        foreach ($columns as $name => $function) {
            if (! in_array(strtolower($function), ['min', 'max'])) {
                throw new InvalidArgumentException(sprintf('Invalid aggregate [%s] used within ofMany relation. Available aggregates: MIN, MAX', $function));
            }

            $subQuery->orderBy($name, strtolower($function) === 'max' ? 'desc' : 'asc');
        }

        $this->addOneOfManySubQueryConstraints($subQuery);

        if ($aggregate instanceof Closure) {
            $aggregate($subQuery);
        }

        $this->oneOfManySubQuery = $subQuery;

        $this->query->beforeQuery(function (QueryBuilder $query) use ($subQuery): void {
            $query->whereIn($this->related->getKeyName(), $this->pickOneOfManyKeys($subQuery));
        });

        $this->addConstraints();

        return $this;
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
