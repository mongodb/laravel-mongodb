<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Eloquent;

use BadMethodCallException;
use Carbon\CarbonInterface;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Contracts\Queue\QueueableCollection;
use Illuminate\Contracts\Queue\QueueableEntity;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasAttributes;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Exceptions\MathException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use LogicException;
use MongoDB\BSON\Binary;
use MongoDB\BSON\Decimal128;
use MongoDB\BSON\ObjectID;
use MongoDB\BSON\Type;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Laravel\Eloquent\Model as MongoDBModel;
use MongoDB\Laravel\Encryption\AutoEncryption;
use MongoDB\Laravel\Encryption\EncryptedFieldTypes;
use MongoDB\Laravel\Query\Builder as QueryBuilder;
use Override;
use ReflectionProperty;
use Stringable;

use function array_key_exists;
use function array_keys;
use function array_replace;
use function array_unique;
use function array_values;
use function class_basename;
use function count;
use function date_default_timezone_get;
use function explode;
use function func_get_args;
use function in_array;
use function is_array;
use function is_numeric;
use function is_object;
use function is_string;
use function ltrim;
use function method_exists;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strcmp;
use function strlen;
use function trigger_error;

use const E_USER_DEPRECATED;

/**
 * The query factories return the MongoDB builder. Laravel's Model declares them with a
 * hardcoded Eloquent builder return type, so the concrete type is restored with @method
 * tags instead of a runtime override.
 *
 * @mixin Builder
 * @method Builder<static> newQuery()
 * @method Builder<static> newModelQuery()
 * @method Builder<static> newQueryWithoutRelationships()
 * @method Builder<static> newQueryWithoutScopes()
 * @method static Builder<static> query()
 */
trait DocumentModel
{
    use HybridRelations;
    use EmbedsRelations;

    /**
     * The parent relation instance.
     */
    private Relation $parentRelation;

    /**
     * List of field names to unset from the document on save.
     *
     * @var array{string, true}
     */
    private array $unset = [];

    /**
     * The bsonType declared for each encrypted field of the model, resolved
     * once per instance. Null until the connection has been asked.
     *
     * @var array<string, string>|null
     */
    private ?array $encryptedFieldTypes = null;

    /**
     * The cache generation when the field types were resolved. A rebuilt
     * connection starts a new generation.
     */
    private ?int $encryptedFieldTypesGeneration = null;

    /**
     * The casts of the model, including the ones derived from the
     * encryptedFieldsMap. Resolved once per instance.
     *
     * @var array<string, mixed>|null
     */
    private ?array $castsWithEncryptedFields = null;

    /**
     * Custom accessor for the model's id.
     *
     * @param  mixed $value
     *
     * @return mixed
     */
    public function getIdAttribute($value = null)
    {
        // If we don't have a value for 'id', we will use the MongoDB '_id' value.
        // This allows us to work with models in a more sql-like way.
        $value ??= $this->attributes['id'] ?? $this->attributes['_id'] ?? null;

        // Convert ObjectID to string.
        if ($value instanceof ObjectID) {
            return (string) $value;
        }

        if ($value instanceof Binary) {
            return (string) $value->getData();
        }

        return $value;
    }

    /** @inheritdoc */
    public function initializeModelAttributes()
    {
        if (! method_exists(parent::class, 'initializeModelAttributes')) {
            throw new BadMethodCallException(sprintf('Method %s::initializeModelAttributes() requires Laravel 13 or later. It is called by the model constructor and must not be called directly.', static::class));
        }

        parent::initializeModelAttributes();

        $table = static::resolveClassAttribute(Table::class);

        if ($table?->key === false) {
            throw new LogicException(sprintf(
                '%s disables the primary key with #[Table(key: false)], but MongoDB always has an _id. Name the primary key with #[Table(key: \'...\')] instead.',
                static::class,
            ));
        }

        $keyType = $table?->keyType;

        if ($keyType === null) {
            return;
        }

        $declaringClass = (new ReflectionProperty($this, 'keyType'))->getDeclaringClass()->getName();

        if ($declaringClass !== Model::class && $declaringClass !== MongoDBModel::class) {
            return;
        }

        $this->keyType = $keyType;
    }

    /** @inheritdoc */
    public function getQualifiedKeyName()
    {
        return $this->getKeyName();
    }

    /**
     * Convert a DateTimeInterface (including Carbon) to a storable UTCDateTime.
     *
     * @see HasAttributes::fromDateTime()
     *
     * @param  mixed $value
     */
    public function fromDateTime($value): UTCDateTime
    {
        // If the value is already a UTCDateTime instance, we don't need to parse it.
        if ($value instanceof UTCDateTime) {
            return $value;
        }

        // Let Eloquent convert the value to a DateTime instance.
        if (! $value instanceof DateTimeInterface) {
            $value = parent::asDateTime($value);
        }

        return new UTCDateTime($value);
    }

    /**
     * Return a timestamp as Carbon object.
     *
     * @see HasAttributes::asDateTime()
     *
     * @param  mixed $value
     */
    protected function asDateTime($value): DateTimeInterface
    {
        // Convert UTCDateTime instances to Carbon.
        if ($value instanceof UTCDateTime) {
            return Date::instance($value->toDateTime())
                ->setTimezone(new DateTimeZone(date_default_timezone_get()));
        }

        return parent::asDateTime($value);
    }

    /** @inheritdoc */
    public function getDateFormat()
    {
        return $this->dateFormat ?: 'Y-m-d H:i:s';
    }

    /** @inheritdoc */
    public function freshTimestamp()
    {
        return new UTCDateTime(Date::now());
    }

    /** @inheritdoc */
    public function getAttribute($key)
    {
        if (! $key) {
            return null;
        }

        $key = (string) $key;

        // An unset attribute is null or throw an exception.
        if (isset($this->unset[$key])) {
            return $this->throwMissingAttributeExceptionIfApplicable($key);
        }

        // Dot notation support.
        if (str_contains($key, '.') && Arr::has($this->attributes, $key)) {
            return $this->getAttributeValue($key);
        }

        // This checks for embedded relation support.
        // Ignore methods defined in the class Eloquent Model or in this trait.
        if (
            method_exists($this, $key)
            && ! method_exists(Model::class, $key)
            && ! method_exists(DocumentModel::class, $key)
            && ! $this->hasAttributeMutator($key)
        ) {
            return $this->getRelationValue($key);
        }

        return parent::getAttribute($key);
    }

    /** @inheritdoc */
    protected function transformModelValue($key, $value)
    {
        $value = parent::transformModelValue($key, $value);
        // Casting attributes to any of date types, will convert that attribute
        // to a Carbon or CarbonImmutable instance.
        // @see Model::setAttribute()
        if ($this->hasCast($key) && $value instanceof CarbonInterface) {
            $castType = $this->getCasts()[$key];

            // Use the per-attribute format from the cast definition (e.g. "datetime:Y-m-d")
            // instead of the model-wide dateFormat, so that each attribute keeps its own format.
            $dateFormat = $this->isCustomDateTimeCast($castType) || $this->isImmutableCustomDateTimeCast($castType)
                ? Str::after($castType, ':')
                : $this->getDateFormat();

            $value->settings(array_replace($value->getSettings(), ['toStringFormat' => $dateFormat]));

            // "date" cast resets the time to 00:00:00.
            if (str_starts_with($castType, 'date:') || str_starts_with($castType, 'immutable_date:')) {
                $value = $value->startOfDay();
            }
        }

        return $value;
    }

    /** @inheritdoc */
    protected function getAttributeFromArray($key)
    {
        $key = (string) $key;

        // Support keys in dot notation.
        if (str_contains($key, '.')) {
            return Arr::get($this->attributes, $key);
        }

        return parent::getAttributeFromArray($key);
    }

    #[Override]
    public function newFromBuilder($attributes = [], $connection = null)
    {
        if (is_object($attributes)) {
            $attributes = (array) $attributes;
        }

        // The reserved field is written by the server, drop it from the model.
        // A distinct query returns scalar values instead of documents.
        if (is_array($attributes)) {
            unset($attributes[AutoEncryption::SAFE_CONTENT_FIELD]);
        }

        return parent::newFromBuilder($attributes, $connection);
    }

    /** @inheritdoc */
    public function setAttribute($key, $value)
    {
        $key = (string) $key;

        // The encrypted reserved field is managed by the server. Reject any
        // write, including a direct assignment or a dotted sub-path, so it can
        // never be forged or desynchronized by the application.
        if (AutoEncryption::isSafeContentKey($key)) {
            throw new MassAssignmentException(
                sprintf('The reserved field [%s] is managed by the server and cannot be set on model [%s].', AutoEncryption::SAFE_CONTENT_FIELD, static::class),
            );
        }

        // A "$"-prefixed key is read as a MongoDB operator when the model is
        // saved, which would bypass the mass assignment guards. It is not an
        // attribute, so it cannot be assigned to the model.
        if (str_starts_with($key, '$')) {
            throw new MassAssignmentException(
                sprintf('The key [%s] is read as a MongoDB operator when the model is saved and cannot be set as an attribute on model [%s]. Use the query builder to perform an operator update.', $key, static::class),
            );
        }

        $casts = $this->getCasts();
        if (array_key_exists($key, $casts)) {
            $castType = $this->getCastType($key);
            $castOptions = Str::after($casts[$key], ':');

            // Can add more native mongo type casts here.
            $value = match ($castType) {
                'decimal' => $this->fromDecimal($value, $castOptions),
                default   => $value,
            };
        }

        // Automatic encryption rejects a value whose BSON type does not match
        // the declared bsonType, so a form or JSON string is coerced here.
        // A custom cast owns its value.
        if ($value !== null) {
            $fieldTypes = $this->encryptedFieldTypes ?? $this->getEncryptedFieldTypes();

            // A rebuilt connection can change the encryption configuration.
            if ($this->encryptedFieldTypesGeneration !== EncryptedFieldTypes::$generation) {
                $fieldTypes = $this->getEncryptedFieldTypes();
            }

            if ($fieldTypes !== [] && ! $this->isClassCastable($key)) {
                $value = EncryptedFieldTypes::coerceField($fieldTypes, $key, $value, $this->fromDateTime(...));
            }
        }

        // Reject a MongoDB operator as a primary key, then convert _id to ObjectID.
        if ($key === '_id' || $key === 'id') {
            QueryBuilder::assertKeyIsNotOperator($value);

            if (is_string($value) && strlen($value) === 24) {
                $value = $this->newBaseQueryBuilder()->convertKey($value);
            }
        }

        // Support keys in dot notation.
        if (str_contains($key, '.')) {
            // Store to a temporary key, then move data to the actual key
            parent::setAttribute('__LARAVEL_TEMPORARY_KEY__', $value);

            Arr::set($this->attributes, $key, $this->attributes['__LARAVEL_TEMPORARY_KEY__'] ?? null);
            unset($this->attributes['__LARAVEL_TEMPORARY_KEY__']);

            return $this;
        }

        // Setting an attribute cancels the unset operation.
        unset($this->unset[$key]);

        return parent::setAttribute($key, $value);
    }

    /** @inheritdoc */
    protected function isJsonCastable($key)
    {
        if ($this->hasCast($key, ['array'])) {
            trigger_error(
                sprintf(
                    'The "array" cast on attribute "%s" of model "%s" stores values as a JSON-encoded string in MongoDB, which is not the native format. Remove the cast to store native BSON arrays. If you must keep JSON string storage, use the "json" cast explicitly.',
                    $key,
                    static::class,
                ),
                E_USER_DEPRECATED,
            );
        }

        return parent::isJsonCastable($key);
    }

    /**
     * @param mixed $value
     *
     * @inheritdoc
     */
    protected function asDecimal($value, $decimals)
    {
        // Convert BSON to string.
        if ($this->isBSON($value)) {
            if ($value instanceof Binary) {
                $value = $value->getData();
            } elseif ($value instanceof Stringable) {
                $value = (string) $value;
            } else {
                throw new MathException('BSON type ' . $value::class . ' cannot be converted to string');
            }
        }

        return parent::asDecimal($value, $decimals);
    }

    public function fromJson($value, $asObject = false)
    {
        if (is_array($value)) {
            return $asObject ? (object) $value : $value;
        }

        return parent::fromJson($value, $asObject);
    }

    /**
     * Change to mongo native for decimal cast.
     *
     * @param mixed $value
     * @param int   $decimals
     *
     * @return Decimal128
     */
    protected function fromDecimal($value, $decimals)
    {
        return new Decimal128($this->asDecimal($value, $decimals));
    }

    /** @inheritdoc */
    public function attributesToArray()
    {
        $attributes = parent::attributesToArray();

        // Because the original Eloquent never returns objects, we convert
        // MongoDB related objects to a string representation. This kind
        // of mimics the SQL behaviour so that dates are formatted
        // nicely when your models are converted to JSON.
        foreach ($attributes as $key => &$value) {
            if ($value instanceof ObjectID) {
                $value = (string) $value;
            } elseif ($value instanceof Binary) {
                $value = (string) $value->getData();
            }
        }

        return $attributes;
    }

    /** @inheritdoc */
    public function getCasts()
    {
        // Eloquent calls this method many times for the same model, up to 15
        // times for one attribute write, so the field types are resolved once.
        // A rebuilt connection can change the encryption configuration.
        if (
            $this->encryptedFieldTypes === null
            || $this->encryptedFieldTypesGeneration !== EncryptedFieldTypes::$generation
        ) {
            $this->getEncryptedFieldTypes();
        }

        // The value read back must have the type declared in the
        // encryptedFieldsMap, which the derived cast provides. The derived
        // casts are kept apart from the declared ones, so a model created from
        // this one does not inherit them as declarations.
        return $this->castsWithEncryptedFields ??= ($this->encryptedFieldTypes === []
            ? $this->casts
            : EncryptedFieldTypes::mergeCasts(static::class, $this->casts, $this->encryptedFieldTypes));
    }

    /**
     * The bsonType declared for each encrypted field of the model. Resolved
     * once per instance, and again when a connection is rebuilt, because
     * Eloquent calls getCasts() many times for the same model, when it reads an
     * attribute, serializes it or saves it.
     *
     * @internal
     *
     * @return array<string, string>
     */
    public function getEncryptedFieldTypes(): array
    {
        if (
            $this->encryptedFieldTypes === null
            || $this->encryptedFieldTypesGeneration !== EncryptedFieldTypes::$generation
        ) {
            $this->encryptedFieldTypes = EncryptedFieldTypes::fieldTypesFor($this, $this->getTable());
            $this->encryptedFieldTypesGeneration = EncryptedFieldTypes::$generation;
            $this->castsWithEncryptedFields = null;
        }

        return $this->encryptedFieldTypes;
    }

    #[Override]
    public function setConnection($name)
    {
        // The field types depend on the connection. Setting the same
        // connection again, as hydration does, must not discard them.
        if ($name !== $this->connection) {
            $this->encryptedFieldTypes = null;
            $this->encryptedFieldTypesGeneration = null;
            $this->castsWithEncryptedFields = null;
        }

        return parent::setConnection($name);
    }

    #[Override]
    public function setTable($table)
    {
        // The field types depend on the collection.
        if ($table !== $this->table) {
            $this->encryptedFieldTypes = null;
            $this->encryptedFieldTypesGeneration = null;
            $this->castsWithEncryptedFields = null;
        }

        return parent::setTable($table);
    }

    #[Override]
    public function mergeCasts($casts)
    {
        // The derived casts are merged again from the new declared casts.
        $this->castsWithEncryptedFields = null;

        return parent::mergeCasts($casts);
    }

    /** @inheritdoc */
    public function getDirty()
    {
        $dirty = parent::getDirty();

        // The specified value in the $unset expression does not impact the operation.
        if ($this->unset !== []) {
            $dirty['$unset'] = $this->unset;
        }

        return $dirty;
    }

    /** @inheritdoc */
    public function originalIsEquivalent($key)
    {
        if (! array_key_exists($key, $this->original)) {
            return false;
        }

        // Calling unset on an attribute marks it as "not equivalent".
        if (isset($this->unset[$key])) {
            return false;
        }

        $attribute = Arr::get($this->attributes, $key);
        $original  = Arr::get($this->original, $key);

        if ($attribute === $original) {
            return true;
        }

        if ($attribute === null) {
            return false;
        }

        if ($this->isDateAttribute($key)) {
            $attribute = $attribute instanceof UTCDateTime ? $this->asDateTime($attribute) : $attribute;
            $original  = $original instanceof UTCDateTime ? $this->asDateTime($original) : $original;

            // Comparison on DateTimeInterface values
            // phpcs:disable SlevomatCodingStandard.Operators.DisallowEqualOperators.DisallowedEqualOperator
            return $attribute == $original;
        }

        if ($this->hasCast($key, static::$primitiveCastTypes)) {
            return $this->castAttribute($key, $attribute) ===
                $this->castAttribute($key, $original);
        }

        if ($this->isClassComparable($key)) {
            return $this->compareClassCastableAttribute($key, $original, $attribute);
        }

        if ($this->isClassCastable($key)) {
            return ! is_object($attribute) ? $attribute === $original : $attribute == $original;
        }

        return is_numeric($attribute) && is_numeric($original)
            && strcmp((string) $attribute, (string) $original) === 0;
    }

    /** @inheritdoc */
    public function offsetUnset($offset): void
    {
        $offset = (string) $offset;

        // Reject attempts to unset the server-managed encrypted field.
        if (AutoEncryption::isSafeContentKey($offset)) {
            throw new MassAssignmentException(
                sprintf('The reserved field [%s] is managed by the server and cannot be unset on model [%s].', AutoEncryption::SAFE_CONTENT_FIELD, static::class),
            );
        }

        if (str_contains($offset, '.')) {
            // Update the field in the subdocument
            Arr::forget($this->attributes, $offset);
        } else {
            parent::offsetUnset($offset);

            // Force unsetting even if the attribute is not set.
            // End user can optimize DB calls by checking if the attribute is set before unsetting it.
            $this->unset[$offset] = true;
        }
    }

    /** @inheritdoc */
    public function offsetSet($offset, $value): void
    {
        parent::offsetSet($offset, $value);

        // Setting an attribute cancels the unset operation.
        unset($this->unset[$offset]);
    }

    /**
     * Remove one or more fields.
     *
     * @deprecated Use unset() instead.
     *
     * @param  string|string[] $columns
     *
     * @return void
     */
    public function drop($columns)
    {
        $this->unset($columns);
    }

    /**
     * Remove one or more fields.
     *
     * @param  string|string[] $columns
     *
     * @return void
     */
    public function unset($columns)
    {
        $columns = Arr::wrap($columns);

        // Unset attributes
        foreach ($columns as $column) {
            $this->__unset($column);
        }
    }

    /** @inheritdoc */
    public function push()
    {
        $parameters = func_get_args();
        if ($parameters) {
            $unique = false;

            if (count($parameters) === 3) {
                [$column, $values, $unique] = $parameters;
            } else {
                [$column, $values] = $parameters;
            }

            // Do batch push by default.
            $values = Arr::wrap($values);

            $query = $this->setKeysForSaveQuery($this->newQuery());

            $this->pushAttributeValues($column, $values, $unique);

            return $query->push($column, $values, $unique);
        }

        return parent::push();
    }

    /**
     * Remove one or more values from an array.
     *
     * @param  string $column
     * @param  mixed  $values
     *
     * @return mixed
     */
    public function pull($column, $values)
    {
        // Do batch pull by default.
        $values = Arr::wrap($values);

        $query = $this->setKeysForSaveQuery($this->newQuery());

        $this->pullAttributeValues($column, $values);

        return $query->pull($column, $values);
    }

    /**
     * Append one or more values to the underlying attribute value and sync with original.
     *
     * @param  string $column
     * @param  bool   $unique
     */
    protected function pushAttributeValues($column, array $values, $unique = false)
    {
        $current = $this->getAttributeFromArray($column) ?: [];

        foreach ($values as $value) {
            // Don't add duplicate values when we only want unique values.
            if ($unique && (! is_array($current) || in_array($value, $current))) {
                continue;
            }

            $current[] = $value;
        }

        $this->attributes[$column] = $current;

        $this->syncOriginalAttribute($column);
    }

    /**
     * Remove one or more values to the underlying attribute value and sync with original.
     *
     * @param  string $column
     */
    protected function pullAttributeValues($column, array $values)
    {
        $current = $this->getAttributeFromArray($column) ?: [];

        if (is_array($current)) {
            foreach ($values as $value) {
                $keys = array_keys($current, $value);

                foreach ($keys as $key) {
                    unset($current[$key]);
                }
            }
        }

        $this->attributes[$column] = array_values($current);

        $this->syncOriginalAttribute($column);
    }

    /** @inheritdoc */
    public function getForeignKey()
    {
        return Str::snake(class_basename($this)) . '_' . ltrim($this->primaryKey, '_');
    }

    /**
     * Set the parent relation.
     */
    public function setParentRelation(Relation $relation)
    {
        $this->parentRelation = $relation;
    }

    /**
     * Get the parent relation.
     */
    public function getParentRelation(): ?Relation
    {
        return $this->parentRelation ?? null;
    }

    /** @return Builder<static> */
    public function newEloquentBuilder($query)
    {
        return new Builder($query);
    }

    /** @inheritdoc */
    public function qualifyColumn($column)
    {
        return $column;
    }

    /** @inheritdoc */
    protected function newBaseQueryBuilder()
    {
        $connection = $this->getConnection();

        return new QueryBuilder($connection, $connection->getQueryGrammar(), $connection->getPostProcessor());
    }

    /** @inheritdoc */
    protected function removeTableFromKey($key)
    {
        return $key;
    }

    /**
     * Get the queueable relationships for the entity.
     *
     * @return array
     */
    public function getQueueableRelations()
    {
        $relations = [];

        foreach ($this->getRelationsWithoutParent() as $key => $relation) {
            if (method_exists($this, $key)) {
                $relations[] = $key;
            }

            if ($relation instanceof QueueableCollection) {
                foreach ($relation->getQueueableRelations() as $collectionValue) {
                    $relations[] = $key . '.' . $collectionValue;
                }
            }

            if ($relation instanceof QueueableEntity) {
                foreach ($relation->getQueueableRelations() as $entityKey => $entityValue) {
                    $relations[] = $key . '.' . $entityValue;
                }
            }
        }

        return array_unique($relations);
    }

    /**
     * Get loaded relations for the instance without parent.
     *
     * @return array
     */
    protected function getRelationsWithoutParent()
    {
        $relations = $this->getRelations();

        $parentRelation = $this->getParentRelation();
        if ($parentRelation) {
            unset($relations[$parentRelation->getQualifiedForeignKeyName()]);
        }

        return $relations;
    }

    /**
     * Checks if column exists on a table.  As this is a document model, just return true.  This also
     * prevents calls to non-existent function Grammar::compileColumnListing().
     *
     * @param  string $key
     *
     * @return bool
     */
    protected function isGuardableColumn($key)
    {
        return true;
    }

    /** @inheritdoc */
    protected function addCastAttributesToArray(array $attributes, array $mutatedAttributes)
    {
        foreach ($this->getCasts() as $key => $castType) {
            if (! Arr::has($attributes, $key) || Arr::has($mutatedAttributes, $key)) {
                continue;
            }

            $originalValue = Arr::get($attributes, $key);

            // Here we will cast the attribute. Then, if the cast is a date or datetime cast
            // then we will serialize the date for the array. This will convert the dates
            // to strings based on the date format specified for these Eloquent models.
            $castValue = $this->castAttribute(
                $key,
                $originalValue,
            );

            // If the attribute cast was a date or a datetime, we will serialize the date as
            // a string. This allows the developers to customize how dates are serialized
            // into an array without affecting how they are persisted into the storage.
            if ($castValue !== null && in_array($castType, ['date', 'datetime', 'immutable_date', 'immutable_datetime'])) {
                $castValue = $this->serializeDate($castValue);
            }

            if ($castValue !== null && ($this->isCustomDateTimeCast($castType) || $this->isImmutableCustomDateTimeCast($castType))) {
                $castValue = $castValue->format(explode(':', $castType, 2)[1]);
            }

            if ($castValue instanceof DateTimeInterface && $this->isClassCastable($key)) {
                $castValue = $this->serializeDate($castValue);
            }

            if ($castValue !== null && $this->isClassSerializable($key)) {
                $castValue = $this->serializeClassCastableAttribute($key, $castValue);
            }

            if ($this->isEnumCastable($key) && (! $castValue instanceof Arrayable)) {
                $castValue = $castValue !== null ? $this->getStorableEnumValue($this->getCasts()[$key], $castValue) : null;
            }

            if ($castValue instanceof Arrayable) {
                $castValue = $castValue->toArray();
            }

            Arr::set($attributes, $key, $castValue);
        }

        return $attributes;
    }

    /**
     * Is a value a BSON type?
     *
     * @param mixed $value
     *
     * @return bool
     */
    protected function isBSON(mixed $value): bool
    {
        return $value instanceof Type;
    }

    /**
     * {@inheritDoc}
     */
    public function save(array $options = [])
    {
        // SQL databases would autoincrement the id field if set to null.
        // Apply the same behavior to MongoDB with _id only, otherwise null would be stored.
        if (array_key_exists('_id', $this->attributes) && $this->attributes['_id'] === null) {
            unset($this->attributes['_id']);
        }

        if (array_key_exists('id', $this->attributes) && $this->attributes['id'] === null) {
            unset($this->attributes['id']);
        }

        $saved = parent::save($options);

        // Clear list of unset fields
        $this->unset = [];

        return $saved;
    }

    /**
     * {@inheritDoc}
     */
    public function refresh()
    {
        parent::refresh();

        // Clear list of unset fields
        $this->unset = [];

        return $this;
    }
}
