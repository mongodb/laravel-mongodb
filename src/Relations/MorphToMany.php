<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Relations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany as EloquentMorphToMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection as BaseCollection;
use MongoDB\BSON\ObjectId;
use MongoDB\Laravel\Eloquent\Model as DocumentModel;
use MongoDB\Laravel\Query\Builder as QueryBuilder;
use Override;

use function array_diff;
use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_reduce;
use function array_replace;
use function array_values;
use function collect;
use function count;
use function in_array;
use function is_array;
use function is_numeric;

/**
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 * @extends EloquentMorphToMany<TRelatedModel, TDeclaringModel>
 */
class MorphToMany extends EloquentMorphToMany
{
    #[Override]
    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, $columns = ['*'])
    {
        return $query;
    }

    #[Override]
    protected function hydratePivotRelation(array $models)
    {
        foreach ($models as $model) {
            $model->setRelation($this->accessor, $this->newExistingPivot([]));
        }
    }

    #[Override]
    protected function shouldSelect(array $columns = ['*'])
    {
        return $columns;
    }

    #[Override]
    public function addConstraints()
    {
        if (static::$constraints) {
            $this->setWhere();
        }
    }

    #[Override]
    public function addEagerConstraints(array $models)
    {
        // To load relation's data, we act normally on MorphToMany relation,
        // But on MorphedByMany relation, we collect related ids from the pivot column
        // of all the models and add to a whereIn condition. SQL models have no pivot
        // column, their keys are stored in the related documents.
        if ($this->getInverse()) {
            if (\MongoDB\Laravel\Eloquent\Model::isDocumentModel($this->parent)) {
                $ids = $this->extractIds(Arr::flatten($this->getKeys($models, $this->table), 1));

                QueryBuilder::assertKeyIsNotOperator($ids);
                $this->query->whereIn($this->relatedKey, $ids);
            } else {
                // A null key would match the documents without the foreign key field.
                $ids = Arr::whereNotNull($this->getKeys($models, $this->parentKey));

                QueryBuilder::assertKeyIsNotOperator($ids);
                $this->query->whereIn($this->foreignPivotKey, $ids);
            }
        } else {
            parent::addEagerConstraints($models);

            $this->query->where($this->qualifyPivotColumn($this->morphType), $this->morphClass);
        }
    }

    /**
     * Set the where clause for the relation query.
     *
     * @return $this
     */
    protected function setWhere()
    {
        if ($this->getInverse()) {
            if (\MongoDB\Laravel\Eloquent\Model::isDocumentModel($this->parent)) {
                $ids = $this->extractIds((array) $this->parent->{$this->table});

                QueryBuilder::assertKeyIsNotOperator($ids);
                $this->query->whereIn($this->relatedKey, $ids);
            } else {
                $ids = (array) $this->parent->{$this->parentKey};

                QueryBuilder::assertKeyIsNotOperator($ids);
                $this->query->whereIn($this->foreignPivotKey, $ids);
            }
        } else {
            $isDocument = \MongoDB\Laravel\Eloquent\Model::isDocumentModel($this->parent);
            $ids = (array) ($isDocument ? $this->parent->{$this->relatedPivotKey} : $this->parent->{$this->parentKey});

            QueryBuilder::assertKeyIsNotOperator($ids);
            match ($isDocument) {
                true => $this->query->whereIn($this->relatedKey, $ids),
                false => $this->query->whereIn($this->getQualifiedForeignPivotKeyName(), $ids),
            };
        }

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
        if ($this->getInverse()) {
            $current = match (\MongoDB\Laravel\Eloquent\Model::isDocumentModel($this->parent)) {
                true => $this->parent->{$this->table} ?: [],
                false => $this->parent->{$this->relationName} ?: [],
            };

            if ($current instanceof Collection) {
                $current = collect($this->parseIds($current))->flatten()->toArray();
            } else {
                $current = $this->extractIds($current);
            }
        } else {
            $current = match (\MongoDB\Laravel\Eloquent\Model::isDocumentModel($this->parent)) {
                true => $this->parent->{$this->relatedPivotKey} ?: [],
                false => $this->parent->{$this->relationName} ?: [],
            };

            if ($current instanceof Collection) {
                $current = $this->parseIds($current);
            }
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

            $changes['detached'] = array_map(function ($v) {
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
    public function updateExistingPivot($id, array $attributes, $touch = true): void
    {
        (new IgnoredPivotAttributes($attributes, $this))->report();
    }

    /** @inheritdoc */
    #[Override]
    public function attach($id, array $attributes = [], $touch = true)
    {
        (new IgnoredPivotAttributes($attributes, $this))->report();

        if ($id instanceof Model) {
            $model = $id;

            $id = $this->parseId($model);

            if ($this->getInverse()) {
                // Attach the new ids to the parent model.
                if (\MongoDB\Laravel\Eloquent\Model::isDocumentModel($this->parent)) {
                    $this->parent->push($this->table, [
                        [
                            $this->relatedPivotKey => $model->{$this->relatedKey},
                            $this->morphType => $model->getMorphClass(),
                        ],
                    ], true);
                } else {
                    $this->addIdToParentRelationData($id);
                }

                // Attach the new parent id to the related model.
                $model->push($this->foreignPivotKey, (array) $this->parent->{$this->parentKey}, true);
            } else {
                // Attach the new parent id to the related model.
                $model->push($this->table, [
                    [
                        $this->foreignPivotKey => $this->parent->{$this->parentKey},
                        $this->morphType => $this->parent instanceof Model ? $this->parent->getMorphClass() : null,
                    ],
                ], true);

                // Attach the new ids to the parent model.
                if (\MongoDB\Laravel\Eloquent\Model::isDocumentModel($this->parent)) {
                    $this->parent->push($this->relatedPivotKey, (array) $id, true);
                } else {
                    $this->addIdToParentRelationData($id);
                }
            }
        } else {
            if ($id instanceof Collection) {
                $id = $this->parseIds($id);
            }

            $id = (array) $id;

            $query = $this->newRelatedQuery();
            $query->whereIn($this->relatedKey, $id);

            if ($this->getInverse()) {
                // Attach the new parent id to the related model.
                $query->push($this->foreignPivotKey, $this->parent->{$this->parentKey});

                // Attach the new ids to the parent model.
                if (\MongoDB\Laravel\Eloquent\Model::isDocumentModel($this->parent)) {
                    foreach ($id as $item) {
                        $this->parent->push($this->table, [
                            [
                                $this->relatedPivotKey => $item,
                                $this->morphType => $this->related instanceof Model ? $this->related->getMorphClass() : null,
                            ],
                        ], true);
                    }
                } else {
                    foreach ($id as $item) {
                        $this->addIdToParentRelationData($item);
                    }
                }
            } else {
                // Attach the new parent id to the related model.
                $query->push($this->table, [
                    [
                        $this->foreignPivotKey => $this->parent->{$this->parentKey},
                        $this->morphType => $this->parent instanceof Model ? $this->parent->getMorphClass() : null,
                    ],
                ], true);

                // Attach the new ids to the parent model.
                if (\MongoDB\Laravel\Eloquent\Model::isDocumentModel($this->parent)) {
                    $this->parent->push($this->relatedPivotKey, $id, true);
                } else {
                    foreach ($id as $item) {
                        $this->addIdToParentRelationData($item);
                    }
                }
            }
        }

        if ($touch) {
            $this->touchIfTouching();
        }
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
        $inverse = $this->getInverse();
        $morph = [$this->morphType => $this->morphClass];
        $pivot = [$this->foreignPivotKey => $parentId] + $morph;

        if ($ids !== null) {
            $query->whereIn($this->relatedKey, $ids);
        } elseif ($inverse) {
            $query->where($this->foreignPivotKey, '=', $parentId);
        } else {
            $query->where($this->table, 'elemMatch', $pivot);
        }

        if (! DocumentModel::isDocumentModel($this->parent)) {
            $value = $ids === null
                ? $this->related->newCollection()
                : $this->parent->{$this->relationName}->filter(fn ($rel) => ! in_array($rel->{$this->relatedKey}, $ids));
            $this->parent->setRelation($this->relationName, $value);
        } else {
            $column = $inverse ? $this->table : $this->relatedPivotKey;

            if ($ids !== null) {
                $this->parent->pull($column, $inverse ? array_map(fn ($id) => [$this->relatedPivotKey => $id] + $morph, $ids) : $ids);
            } else {
                $key = $this->parent->getKeyName();
                $parentQuery = $this->parent->newQuery()
                    ->where($key, '=', $this->parent->getRawOriginal($key) ?? $this->parent->getKey())
                    ->toBase();

                if ($inverse) {
                    $parentQuery->pull($column, $morph);
                    $remaining = array_filter(
                        $this->parent->getAttributes()[$column] ?? [],
                        fn ($entry) => ($entry[$this->morphType] ?? null) !== $this->morphClass,
                    );
                } else {
                    $parentQuery->update([$column => []]);
                    $remaining = [];
                }

                $this->parent->setAttribute($column, array_values($remaining))->syncOriginalAttribute($column);
                $this->parent->unsetRelation($this->relationName);
            }
        }

        $removed = $inverse
            ? $query->pull($this->foreignPivotKey, $parentId)
            : $query->pull($this->table, $ids === null ? $pivot : [$pivot]);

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
            if ($this->getInverse()) {
                foreach ($result->$foreign as $item) {
                    $dictionary[$item][] = $result;
                }
            } else {
                // Collect $foreign value from pivot column of result model
                $items = $this->extractIds($result->{$this->table} ?? [], $foreign);
                foreach ($items as $item) {
                    $dictionary[$item][] = $result;
                }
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
     * @return \Illuminate\Database\Query\Builder
     */
    public function newRelatedQuery()
    {
        return $this->related->newQuery();
    }

    #[Override]
    public function getQualifiedRelatedPivotKeyName()
    {
        return $this->relatedPivotKey;
    }

    #[Override]
    protected function whereInMethod(Model $model, $key)
    {
        return 'whereIn';
    }

    /**
     * Extract ids from given pivot table data
     *
     * @param array       $data
     * @param string|null $relatedPivotKey
     *
     * @return mixed
     */
    public function extractIds(array $data, ?string $relatedPivotKey = null)
    {
        $relatedPivotKey = $relatedPivotKey ?: $this->relatedPivotKey;
        return array_reduce($data, function ($carry, $item) use ($relatedPivotKey) {
            if (is_array($item) && array_key_exists($relatedPivotKey, $item)) {
                $carry[] = $item[$relatedPivotKey];
            }

            return $carry;
        }, []);
    }

    /**
     * Add the given id to the relation's data of the current parent instance.
     * It helps to keep up-to-date the sql model instances in hybrid relationships.
     *
     * @param ObjectId|string|int $id
     *
     * @return void
     */
    private function addIdToParentRelationData($id)
    {
        $instance = new $this->related();
        $instance->forceFill([$this->relatedKey => $id]);
        $relationData = $this->parent->{$this->relationName}->push($instance)->unique($this->relatedKey);
        $this->parent->setRelation($this->relationName, $relationData);
    }
}
