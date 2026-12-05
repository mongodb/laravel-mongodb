<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Relations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne as EloquentHasOne;
use LogicException;
use Override;

/**
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 * @extends EloquentHasOne<TRelatedModel, TDeclaringModel>
 */
class HasOne extends EloquentHasOne
{
    /**
     * @throws LogicException
     *
     * @inheritdoc
     */
    #[Override]
    public function ofMany($column = 'id', $aggregate = 'MAX', $relation = null)
    {
        throw new LogicException('HasOne relations do not support ofMany() and latestOfMany(): selecting a single related document relies on a join, which MongoDB does not have.');
    }

    /**
     * Get the key for comparing against the parent key in "has" query.
     *
     * @return string
     */
    #[Override]
    public function getForeignKeyName()
    {
        return $this->foreignKey;
    }

    /**
     * Get the key for comparing against the parent key in "has" query.
     *
     * @return string
     */
    public function getHasCompareKey()
    {
        return $this->getForeignKeyName();
    }

    /** @inheritdoc */
    #[Override]
    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, $columns = ['*'])
    {
        $foreignKey = $this->getForeignKeyName();

        return $query->select($foreignKey)->where($foreignKey, 'exists', true);
    }

    /** Get the name of the "where in" method for eager loading. */
    #[Override]
    protected function whereInMethod(Model $model, $key)
    {
        return 'whereIn';
    }
}
