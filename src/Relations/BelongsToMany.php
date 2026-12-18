<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Relations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany as EloquentBelongsToMany;
use Illuminate\Database\Query\Builder as BaseBuilder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection as BaseCollection;
use LogicException;
use MongoDB\Laravel\Eloquent\Model as DocumentModel;
use MongoDB\Laravel\Query\Builder as QueryBuilder;
use Override;

use function array_diff;
use function array_key_last;
use function array_keys;
use function array_map;
use function array_replace;
use function array_search;
use function array_splice;
use function array_values;
use function assert;
use function count;
use function in_array;
use function is_array;
use function is_numeric;

/**
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 * @extends EloquentBelongsToMany<TRelatedModel, TDeclaringModel>
 */
class BelongsToMany extends EloquentBelongsToMany
{
    use ReportsIgnoredPivotWheres;

    private ?array $foreignConstraint = null;

    /**
     * Get the key for comparing against the parent key in "has" query.
     *
     * @return string
     */
    public function getHasCompareKey()
    {
        return $this->getForeignKey();
    }

    /** @inheritdoc */
    #[Override]
    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, $columns = ['*'])
    {
        return $query;
    }

    /** @inheritdoc */
    #[Override]
    protected function hydratePivotRelation(array $models)
    {
        foreach ($models as $model) {
            $model->setRelation($this->accessor, $this->newExistingPivot([]));
        }
    }

    /**
     * Set the select clause for the relation query.
     *
     * @return array
     */
    protected function getSelectColumns(array $columns = ['*'])
    {
        return $columns;
    }

    /** @inheritdoc */
    #[Override]
    protected function shouldSelect(array $columns = ['*'])
    {
        return $columns;
    }

    /** @inheritdoc */
    #[Override]
    public function addConstraints()
    {
        if (static::$constraints) {
            $this->setWhere();
        }
    }

    /**
     * Set the where clause for the relation query.
     *
     * @return $this
     */
    protected function setWhere()
    {
        $foreign = $this->getForeignKey();

        $value = $this->parent->{$this->parentKey};
        QueryBuilder::assertKeyIsNotOperator($value);
        $this->query->where($foreign, '=', $value);

        $baseQuery = $this->query->getQuery();
        $this->foreignConstraint = $baseQuery->wheres[array_key_last($baseQuery->wheres)];

        return $this;
    }

    /** @inheritdoc */
    #[Override]
    public function save(Model $model, array $pivotAttributes = [], $touch = true)
    {
        $model->save(['touch' => false]);

        $this->attach($model, $pivotAttributes, $touch);

        return $model;
    }

    /** @inheritdoc */
    #[Override]
    public function create(array $attributes = [], array $joining = [], $touch = true)
    {
        $instance = $this->related->newInstance($attributes);

        // Once we save the related model, we need to attach it to the base model via
        // through intermediate table so we'll use the existing "attach" method to
        // accomplish this which will insert the record and any more attributes.
        $instance->save(['touch' => false]);

        $this->attach($instance, $joining, $touch);

        return $instance;
    }

    /** @inheritdoc */
    #[Override]
    public function sync($ids, $detaching = true)
    {
        $changes = [
            'attached' => [],
            'detached' => [],
            'updated' => [],
        ];

        $ids = $this->parseIds($ids);

        // First we need to attach any of the associated models that are not currently
        // in this joining table. We'll spin through the given IDs, checking to see
        // if they exist in the array of current ones, and if not we will insert.
        $current = match (\MongoDB\Laravel\Eloquent\Model::isDocumentModel($this->parent)) {
            true => $this->parent->{$this->relatedPivotKey} ?: [],
            false => $this->parent->{$this->relationName} ?: [],
        };

        if ($current instanceof Collection) {
            $current = $this->parseIds($current);
        }

        $records = $this->formatRecordsList($ids);

        $current = Arr::wrap($current);

        $detach = array_diff($current, array_keys($records));

        // We need to make sure we pass a clean array, so that it is not interpreted
        // as an associative array.
        $detach = array_values($detach);

        // Next, we will take the differences of the currents and given IDs and detach
        // all of the entities that exist in the "current" array but are not in the
        // the array of the IDs given to the method which will complete the sync.
        if ($detaching && count($detach) > 0) {
            $this->detach($detach);

            $changes['detached'] = (array) array_map(function ($v) {
                return is_numeric($v) ? (int) $v : (string) $v;
            }, $detach);
        }

        // Now we are finally ready to attach the new records. Note that we'll disable
        // touching until after the entire operation is complete so we don't fire a
        // ton of touch operations until we are totally done syncing the records.
        $changes = array_replace(
            $changes,
            $this->attachNew($records, $current, false),
        );

        if (count($changes['attached']) || count($changes['updated'])) {
            $this->touchIfTouching();
        }

        return $changes;
    }

    /** @inheritdoc */
    #[Override]
    public function updateExistingPivot($id, array $attributes, $touch = true)
    {
        (new IgnoredPivotAttributes($attributes, $this))->report();

        return $this;
    }

    /** @inheritdoc */
    #[Override]
    public function attach($id, array $attributes = [], $touch = true)
    {
        (new IgnoredPivotAttributes($attributes, $this))->report();

        if ($id instanceof Model) {
            $model = $id;

            $id = $this->parseId($model);

            // Attach the new parent id to the related model.
            $model->push($this->foreignPivotKey, $this->parent->{$this->parentKey}, true);
        } else {
            if ($id instanceof Collection) {
                $id = $this->parseIds($id);
            }

            $query = $this->newRelatedQuery();

            $query->whereIn($this->relatedKey, (array) $id);

            // Attach the new parent id to the related model.
            $query->push($this->foreignPivotKey, $this->parent->{$this->parentKey}, true);
        }

        // Attach the new ids to the parent model.
        if (\MongoDB\Laravel\Eloquent\Model::isDocumentModel($this->parent)) {
            $this->parent->push($this->relatedPivotKey, (array) $id, true);
        } else {
            $instance = new $this->related();
            $instance->forceFill([$this->relatedKey => $id]);
            $relationData = $this->parent->{$this->relationName}->push($instance)->unique($this->relatedKey);
            $this->parent->setRelation($this->relationName, $relationData);
        }

        if (! $touch) {
            return;
        }

        $this->touchIfTouching();
    }

    /** @inheritdoc */
    #[Override]
    public function detach($ids = null, $touch = true)
    {
        if ($ids !== null) {
            $ids = $ids instanceof Model || $ids instanceof BaseCollection || is_array($ids)
                ? array_values($this->parseIds($ids))
                : [$ids];

            if ($ids === []) {
                return 0;
            }
        }

        $parentId = $this->parent->{$this->parentKey};
        if ($ids === null && $parentId === null) {
            return 0;
        }

        QueryBuilder::assertKeyIsNotOperator($parentId);
        $query = $this->newRelatedQuery();
        assert($query instanceof \MongoDB\Laravel\Eloquent\Builder);

        if ($ids === null) {
            $query->where($this->foreignPivotKey, '=', $parentId);
        } else {
            $query->whereIn($this->relatedKey, $ids);
        }

        if (DocumentModel::isDocumentModel($this->parent)) {
            if ($ids === null) {
                $key = $this->parent->getKeyName();
                $this->parent->newQuery()
                    ->where($key, '=', $this->parent->getRawOriginal($key) ?? $this->parent->getKey())
                    ->toBase()
                    ->update([$this->relatedPivotKey => []]);
                $this->parent->setAttribute($this->relatedPivotKey, [])->syncOriginalAttribute($this->relatedPivotKey);
            } else {
                $this->parent->pull($this->relatedPivotKey, $ids);
            }
        } else {
            $value = $ids === null
                ? $this->related->newCollection()
                : $this->parent->{$this->relationName}->filter(fn ($rel) => ! in_array($rel->{$this->relatedKey}, $ids));
            $this->parent->setRelation($this->relationName, $value);
        }

        $removed = $query->pull($this->foreignPivotKey, $parentId);

        if ($ids === null && DocumentModel::isDocumentModel($this->parent)) {
            $this->parent->unsetRelation($this->relationName);
        }

        if ($touch) {
            $this->touchIfTouching();
        }

        return $ids === null ? $removed : count($ids);
    }

    /** @inheritdoc */
    #[Override]
    protected function buildDictionary(Collection $results)
    {
        $foreign = $this->foreignPivotKey;

        // First we will build a dictionary of child models keyed by the foreign key
        // of the relation so that we will easily and quickly match them to their
        // parents without having a possibly slow inner loops for every models.
        $dictionary = [];

        foreach ($results as $result) {
            foreach ($result->$foreign as $item) {
                $dictionary[$item][] = $result;
            }
        }

        return $dictionary;
    }

    /** @inheritdoc */
    #[Override]
    public function newPivotQuery()
    {
        return $this->newRelatedQuery();
    }

    /**
     * Create a new query builder for the related model.
     *
     * @return Builder|Model
     */
    public function newRelatedQuery()
    {
        return $this->related->newQuery();
    }

    /**
     * Get the related models that are not attached to this parent. The
     * relation query is cloned, so the relation itself is left unchanged.
     *
     * Part of the Filament bridge hooks.
     *
     * @internal
     *
     * @return Builder<TRelatedModel>
     */
    public function newUnattachedQuery(): Builder
    {
        $query = clone $this->query;
        $index = $this->foreignConstraintIndex($query->getQuery());

        if ($index === null) {
            return $this->excludeCurrentParent($query);
        }

        return $this->invertForeignConstraint($query, $index);
    }

    private function foreignConstraintIndex(BaseBuilder $query): ?int
    {
        if ($this->foreignConstraint === null) {
            return null;
        }

        $index = array_search($this->foreignConstraint, $query->wheres, true);

        if ($index === false) {
            throw new LogicException('The foreign key constraint added by setWhere() is missing from the relation query.');
        }

        return $index;
    }

    private function invertForeignConstraint(Builder $query, int $index): Builder
    {
        $baseQuery = $query->getQuery();
        $constraint = $baseQuery->wheres[$index];

        if ($constraint['type'] === 'Null') {
            array_splice($baseQuery->wheres, $index, 1);

            return $query;
        }

        $baseQuery->wheres[$index] = [
            'type' => 'NotIn',
            'column' => $constraint['column'],
            'values' => [$constraint['value']],
            'boolean' => $constraint['boolean'],
        ];

        return $query;
    }

    private function excludeCurrentParent(Builder $query): Builder
    {
        $value = $this->parent->{$this->parentKey};
        QueryBuilder::assertKeyIsNotOperator($value);

        if ($value === null) {
            return $query;
        }

        return $query->whereNotIn($this->getForeignKey(), [$value]);
    }

    /**
     * Get the fully qualified foreign key for the relation.
     *
     * @return string
     */
    public function getForeignKey()
    {
        return $this->foreignPivotKey;
    }

    /** @inheritdoc */
    #[Override]
    public function getQualifiedForeignPivotKeyName()
    {
        return $this->foreignPivotKey;
    }

    /** @inheritdoc */
    #[Override]
    public function getQualifiedRelatedPivotKeyName()
    {
        return $this->relatedPivotKey;
    }

    /**
     * Get the name of the "where in" method for eager loading.
     *
     * @inheritdoc
     */
    #[Override]
    protected function whereInMethod(Model $model, $key)
    {
        return 'whereIn';
    }
}
