<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Relations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Expression;
use MongoDB\Driver\Exception\LogicException;
use MongoDB\Laravel\Eloquent\Model as DocumentModel;
use MongoDB\Laravel\Encryption\EncryptedFieldTypes;
use MongoDB\Laravel\Helpers\LoadsNestedEmbeddedEagerLoads;
use Override;
use Throwable;

use function array_merge;
use function assert;
use function count;
use function in_array;
use function is_array;
use function is_string;
use function str_starts_with;
use function throw_if;

/**
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 * @template TResult
 * @extends Relation<TRelatedModel, TDeclaringModel, TResult>
 */
abstract class EmbedsOneOrMany extends Relation
{
    /**
     * @internal
     *
     * @param list<array<string, mixed>> $documents
     */
    abstract public function hydrate(array $documents): mixed;

    /**
     * The local key of the parent model.
     *
     * @var string
     */
    protected $localKey;

    /**
     * The foreign key of the parent model.
     *
     * @var string
     */
    protected $foreignKey;

    /**
     * The "name" of the relationship.
     *
     * @var string
     */
    protected $relation;

    /**
     * Create a new embeds many relationship instance.
     */
    public function __construct(Builder $query, Model $parent, Model $related, string $localKey, string $foreignKey, string $relation)
    {
        if (! DocumentModel::isDocumentModel($parent)) {
            throw new LogicException('Parent model must be a document model.');
        }

        if (! DocumentModel::isDocumentModel($related)) {
            throw new LogicException('Related model must be a document model.');
        }

        parent::__construct($query, $parent);

        $this->related    = $related;
        $this->localKey   = $localKey;
        $this->foreignKey = $foreignKey;
        $this->relation   = $relation;

        // If this is a nested relation, we need to get the parent query instead.
        $parentRelation = $this->getParentRelation();
        if ($parentRelation) {
            // Keep a separate query instance, without the eager loads: the nested eager loads
            // of with('parent.child') are read back by the parent relation's match(), and the
            // nested relation must not apply them again while hydrating its own models.
            $this->query = clone $parentRelation->getQuery();
            $this->query->setEagerLoads([]);
        }
    }

    /** @inheritdoc */
    #[Override]
    public function addConstraints()
    {
        if (static::$constraints) {
            $this->query->where($this->getQualifiedParentKeyName(), '=', $this->getParentKey());
        }
    }

    /** @inheritdoc */
    #[Override]
    public function addEagerConstraints(array $models)
    {
        // There are no eager loading constraints.
    }

    /** @inheritdoc */
    #[Override]
    public function match(array $models, Collection $results, $relation)
    {
        foreach ($models as $model) {
            $results = $model->$relation()->getResults();

            $model->setRelation($relation, $results);
        }

        assert(is_string($relation));
        LoadsNestedEmbeddedEagerLoads::onModels($this, $models, $relation);

        return $models;
    }

    /**
     * Get a fresh write query constrained to the parent model.
     *
     * A relation instance created by eager loading carries no constraint, so
     * write operations must always apply the parent key constraint themselves
     * instead of relying on the relation query.
     */
    protected function constrainedWriteQuery()
    {
        return $this->toBase()->where(
            $this->getQualifiedParentKeyName(),
            '=',
            $this->getParentKey(),
        );
    }

    #[Override]
    public function get($columns = ['*'])
    {
        return $this->getResults();
    }

    /**
     * Get the number of embedded models.
     *
     * @param Expression|string $columns
     *
     * @throws LogicException|Throwable
     *
     * @note The $column parameter is not used to count embedded models.
     */
    public function count($columns = '*'): int
    {
        throw_if($columns !== '*', new LogicException('The columns parameter should not be used.'));

        return count($this->getEmbedded() ?? []);
    }

    /**
     * Attach a model instance to the parent model.
     *
     * @return Model|bool
     */
    public function save(Model $model)
    {
        $model->setParentRelation($this);

        return $model->save() ? $model : false;
    }

    /**
     * Attach a collection of models to the parent instance.
     *
     * @param  Collection|array $models
     *
     * @return Collection|array
     */
    public function saveMany($models)
    {
        foreach ($models as $model) {
            $this->save($model);
        }

        return $models;
    }

    /**
     * Create a new instance of the related model.
     *
     * @return Model
     */
    public function create(array $attributes = [])
    {
        // Here we will set the raw attributes to avoid hitting the "fill" method so
        // that we do not have to worry about a mass accessor rules blocking sets
        // on the models. Otherwise, some of these attributes will not get set.
        $instance = $this->related->newInstance($attributes);

        $instance->setParentRelation($this);

        $instance->save();

        return $instance;
    }

    /**
     * Create an array of new instances of the related model.
     *
     * @return array
     */
    public function createMany(array $records)
    {
        $instances = [];

        foreach ($records as $record) {
            $instances[] = $this->create($record);
        }

        return $instances;
    }

    /**
     * Transform single ID, single Model or array of Models into an array of IDs.
     *
     * @param  mixed $ids
     *
     * @return array
     */
    protected function getIdsArrayFrom($ids)
    {
        if ($ids instanceof \Illuminate\Support\Collection) {
            $ids = $ids->all();
        }

        if (! is_array($ids)) {
            $ids = [$ids];
        }

        foreach ($ids as &$id) {
            if ($id instanceof Model) {
                $id = $id->getKey();
            }
        }

        return $ids;
    }

    /** @inheritdoc */
    protected function getEmbedded()
    {
        // Get raw attributes to skip relations and accessors.
        $attributes = $this->parent->getAttributes();

        // Get embedded models form parent attributes.
        return isset($attributes[$this->localKey]) ? (array) $attributes[$this->localKey] : null;
    }

    /** @inheritdoc */
    protected function setEmbedded($records)
    {
        // Assign models to parent attributes array.
        $attributes                  = $this->parent->getAttributes();
        $attributes[$this->localKey] = $records;

        // Set raw attributes to skip mutators.
        $this->parent->setRawAttributes($attributes);

        // Set the relation on the parent.
        return $this->parent->setRelation($this->relation, $records === null ? null : $this->getResults());
    }

    /**
     * The bsonType declared for each encrypted field of the collection that
     * holds the whole document, keyed by field path. An embedded document is
     * stored inside the top-level document, so the encrypted fields of a nested
     * document are declared in the encryptedFieldsMap of the top-level
     * collection, not in the map of the related model's own collection.
     *
     * @return array<string, string>
     */
    private function getEncryptedFieldTypes(): array
    {
        $parent = $this->parent;

        // A nested relation is stored in the top-level document.
        while ($parentRelation = $parent->getParentRelation()) {
            $parent = $parentRelation->getParent();
        }

        // The top-level model resolved its field types once per instance.
        return $parent->getEncryptedFieldTypes();
    }

    /**
     * Coerce the attributes of an embedded model to the BSON types declared
     * for the encrypted fields of the document that holds it. The model is
     * written as is, both through its own builder and into the parent document.
     */
    protected function coerceEncryptedAttributes(Model $model): void
    {
        $fieldTypes = $this->getEncryptedFieldTypes();

        if ($fieldTypes === []) {
            return;
        }

        // The relation path is the prefix of the encrypted field paths of the
        // embedded document, which can be nested in another relation.
        $prefix     = $this->getPathHierarchy() . '.';
        $attributes = $model->getAttributes();
        $casts      = $model->getCasts();

        foreach ($attributes as $key => $value) {
            // A custom cast owns its value, as in setAttribute().
            if (EncryptedFieldTypes::isCustomCast($casts[$key] ?? null)) {
                continue;
            }

            $attributes[$key] = EncryptedFieldTypes::coerceField(
                $fieldTypes,
                $prefix . $key,
                $value,
                $model->fromDateTime(...),
                $this->customCastPaths($model, $key),
            );
        }

        $model->setRawAttributes($attributes);
    }

    /**
     * The attributes of the nested model whose value is owned by a custom cast
     * of that model, keyed by their name in the embedded document. The relation
     * that wrote the value applied those casts, so coercing it again from here
     * would undo them.
     *
     * A document nested in that model is stored as a plain array, without the
     * model that wrote it, so its own casts cannot be read from here.
     *
     * @return array<string, true>
     */
    private function customCastPaths(Model $model, string $key): array
    {
        foreach ($model->getRelations() as $related) {
            if (! $related instanceof Model || ! DocumentModel::isDocumentModel($related)) {
                continue;
            }

            $relation = $related->getParentRelation();

            if (
                ! $relation instanceof self
                || $relation->getParent() !== $model
                || $relation->localKey !== $key
            ) {
                continue;
            }

            $paths = [];

            foreach ($related->getCasts() as $name => $cast) {
                if (EncryptedFieldTypes::isCustomCast($cast)) {
                    $paths[$name] = true;
                }
            }

            return $paths;
        }

        return [];
    }

    /**
     * Get the foreign key value for the relation.
     *
     * @param  mixed $id
     *
     * @return mixed
     */
    protected function getForeignKeyValue($id)
    {
        if ($id instanceof Model) {
            $id = $id->getKey();
        }

        // Convert the id to MongoId if necessary.
        return $this->toBase()->convertKey($id);
    }

    /**
     * Convert an array of records to a Collection.
     *
     * @return Collection
     */
    protected function toCollection(array $records = [])
    {
        $models = [];

        foreach ($records as $attributes) {
            $models[] = $this->toModel($attributes);
        }

        if (count($models) > 0) {
            // An EmbedsOne relation without a result hydrates to null. match() reads the results
            // back from each parent model, so the null entry is valid here; it must not go
            // through eagerLoadRelations(), which calls methods on every model.
            if (! in_array(null, $models, true)) {
                $models = $this->eagerLoadRelations($models);
            }
        }

        return $this->related->newCollection($models);
    }

    /**
     * Create a related model instanced.
     *
     * @param mixed $attributes
     *
     * @return Model | null
     */
    protected function toModel(mixed $attributes = []): Model|null
    {
        if ($attributes === null) {
            return null;
        }

        $connection = $this->related->getConnection();

        $model = $this->related->newFromBuilder(
            (array) $attributes,
            $connection?->getName(),
        );

        $model->setParentRelation($this);

        $model->setRelation($this->foreignKey, $this->parent);

        // If you remove this, you will get segmentation faults!
        $model->setHidden(array_merge($model->getHidden(), [$this->foreignKey]));

        return $model;
    }

    /**
     * Get the relation instance of the parent.
     *
     * @return Relation
     */
    protected function getParentRelation()
    {
        return $this->parent->getParentRelation();
    }

    /** @inheritdoc */
    #[Override]
    public function getQuery()
    {
        // Return the relation query itself, like a regular Eloquent relation does. The builder
        // attaches the nested eager loads of with('parent.child') to this query, and match()
        // reads them back to eager load the nested embedded relations.
        return $this->query;
    }

    /** @inheritdoc */
    #[Override]
    public function toBase()
    {
        // Because we are sharing this relation instance to models, we need
        // to make sure we use separate query instances.
        return clone $this->query->getQuery();
    }

    /**
     * Check if this relation is nested in another relation.
     *
     * @return bool
     */
    protected function isNested()
    {
        return $this->getParentRelation() !== null;
    }

    /**
     * Get the fully qualified local key name.
     *
     * @param  string $glue
     *
     * @return string
     */
    protected function getPathHierarchy($glue = '.')
    {
        $parentRelation = $this->getParentRelation();
        if ($parentRelation) {
            return $parentRelation->getPathHierarchy($glue) . $glue . $this->localKey;
        }

        return $this->localKey;
    }

    /** @inheritdoc */
    #[Override]
    public function getQualifiedParentKeyName()
    {
        $parentRelation = $this->getParentRelation();
        if ($parentRelation) {
            return $parentRelation->getPathHierarchy() . '.' . $this->parent->getKeyName();
        }

        return $this->parent->getKeyName();
    }

    /**
     * Get the primary key value of the parent.
     *
     * @return string
     */
    protected function getParentKey()
    {
        return $this->parent->getKey();
    }

    /**
     * Return update values.
     *
     * @param array  $array
     * @param string $prepend
     *
     * @return array
     */
    public static function getUpdateValues($array, $prepend = '')
    {
        $results = [];

        foreach ($array as $key => $value) {
            if (str_starts_with($key, '$')) {
                assert(is_array($value), 'Update operator value must be an array.');
                $results[$key] = static::getUpdateValues($value, $prepend);
            } else {
                $results[$prepend . $key] = $value;
            }
        }

        return $results;
    }

    public function getLocalKeyName(): string
    {
        return $this->localKey;
    }

    /**
     * Get the foreign key for the relationship.
     *
     * @return string
     */
    public function getQualifiedForeignKeyName()
    {
        return $this->foreignKey;
    }

    /**
     * Get the name of the "where in" method for eager loading.
     *
     * @param EloquentModel $model
     *
     * @inheritdoc
     */
    #[Override]
    protected function whereInMethod(EloquentModel $model, $key)
    {
        return 'whereIn';
    }
}
