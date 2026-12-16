<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Eloquent;

use Closure;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use LogicException;
use MongoDB\BSON\Document;
use MongoDB\Builder\Expression;
use MongoDB\Builder\Type\QueryInterface;
use MongoDB\Builder\Type\SearchOperatorInterface;
use MongoDB\Driver\CursorInterface;
use MongoDB\Laravel\Connection;
use MongoDB\Laravel\Eloquent\Casts\AsBinaryUuid;
use MongoDB\Laravel\Eloquent\Casts\ConvertsQueryValues;
use MongoDB\Laravel\Helpers\FiltersEagerLoadedEmbeddedRelations;
use MongoDB\Laravel\Helpers\QueriesRelationshipAggregates;
use MongoDB\Laravel\Helpers\QueriesRelationships;
use MongoDB\Laravel\Helpers\RelationAggregate;
use MongoDB\Laravel\Helpers\RelationLookup;
use MongoDB\Laravel\Pagination\CursorPaginator as MongoCursorPaginator;
use MongoDB\Laravel\Query\AggregationBuilder;
use MongoDB\Laravel\Query\Builder as MongoQueryBuilder;
use MongoDB\Laravel\Relations\EmbedsOneOrMany;
use MongoDB\Model\BSONDocument;
use Override;
use SortDirection;

use function array_key_exists;
use function array_map;
use function array_merge;
use function array_replace;
use function array_values;
use function assert;
use function collect;
use function explode;
use function func_get_args;
use function func_num_args;
use function in_array;
use function is_a;
use function is_array;
use function is_object;
use function is_string;
use function iterator_to_array;
use function method_exists;
use function property_exists;
use function sprintf;
use function str_contains;
use function strtolower;
use function value;

/**
 * @method \MongoDB\Laravel\Query\Builder toBase()
 * @template TModel of Model
 * @extends EloquentBuilder<TModel>
 */
class Builder extends EloquentBuilder
{
    use FiltersEagerLoadedEmbeddedRelations;
    use QueriesRelationships;
    use QueriesRelationshipAggregates;

    /** @var int<0, max> */
    private static int $relationAggregateSequence = 0;

    /** @var list<string> */
    private array $relationAggregateFields = [];

    /** @inheritdoc */
    #[Override]
    public function setModel(Model $model)
    {
        parent::setModel($model);

        $this->registerKeyCasts();

        return $this;
    }

    /** @inheritdoc */
    #[Override]
    public function withCasts($casts)
    {
        parent::withCasts($casts);

        $this->registerKeyCasts();

        return $this;
    }

    private function registerKeyCasts(): void
    {
        if ($this->query instanceof MongoQueryBuilder) {
            $this->query->setKeyCasts(self::getKeyCasts($this->model));
        }
    }

    /**
     * Where value converters for the attributes cast with a cast that converts query values
     * (AsObjectId, AsBinaryUuid), so that queries on these attributes accept the string
     * representation exposed by the model, like "_id" does.
     *
     * @return array<string, callable(mixed): mixed>
     */
    private static function getKeyCasts(Model $model): array
    {
        $keyCasts = [];

        foreach ($model->getCasts() as $key => $castType) {
            $castClass = explode(':', $castType, 2)[0];

            $converter = self::queryValueConverter($key, $castClass);

            if ($converter !== null) {
                $keyCasts[$key] = $converter;
            }
        }

        return $keyCasts;
    }

    /** @return (callable(mixed): mixed)|null */
    private static function queryValueConverter(string $key, string $castClass): callable|null
    {
        if (in_array($key, ['id', '_id'], true) && is_a($castClass, AsBinaryUuid::class, true)) {
            return $castClass::convertDeclaredKey(...);
        }

        if (is_a($castClass, ConvertsQueryValues::class, true)) {
            return $castClass::convertQueryValue(...);
        }

        return null;
    }

    /**
     * The methods that should be returned from query builder.
     *
     * @var array
     */
    protected $passthru = [
        'average',
        'avg',
        'count',
        'dd',
        'doesntexist',
        'drop',
        'dump',
        'exists',
        'explain',
        'getbindings',
        'getconnection',
        'getgrammar',
        'insert',
        'insertgetid',
        'insertorignore',
        'insertusing',
        'max',
        'min',
        'autocomplete',
        'pluck',
        'pull',
        'push',
        'raw',
        'sum',
        'tomql',
        'unset',
    ];

    /**
     * @return ($function is null ? AggregationBuilder : $this)
     *
     * @inheritdoc
     */
    public function aggregate($function = null, $columns = ['*'])
    {
        $result = $this->toBase()->aggregate($function, $columns);

        return $result ?: $this;
    }

    /** @return list<array{column: string, direction: 'asc'|'desc'}> */
    public function getOrders(): array
    {
        $orders = [];

        foreach ($this->getQuery()->orders ?? [] as $column => $direction) {
            $orders[] = [
                'column' => $this->orderColumn((string) $column),
                'direction' => $direction === 1 ? 'asc' : 'desc',
            ];
        }

        return $orders;
    }

    private function orderColumn(string $column): string
    {
        if ($column === '_id' && $this->getModel()->getKeyName() === 'id') {
            return 'id';
        }

        return $column;
    }

    /**
     * Performs a full-text search of the field or fields in an Atlas collection.
     *
     * @see https://www.mongodb.com/docs/atlas/atlas-search/aggregation-stages/search/
     *
     * @return Collection<int, TModel>
     */
    public function search(
        SearchOperatorInterface|array $operator,
        ?string $index = null,
        ?array $highlight = null,
        ?bool $concurrent = null,
        ?string $count = null,
        ?string $searchAfter = null,
        ?string $searchBefore = null,
        ?bool $scoreDetails = null,
        ?array $sort = null,
        ?bool $returnStoredSource = null,
        ?array $tracking = null,
    ): Collection {
        $results = $this->toBase()->search($operator, $index, $highlight, $concurrent, $count, $searchAfter, $searchBefore, $scoreDetails, $sort, $returnStoredSource, $tracking);

        return $this->hydrate($results->all());
    }

    /**
     * Performs a semantic search on data in your Atlas Vector Search index.
     * NOTE: $vectorSearch is only available for MongoDB Atlas clusters, and is not available for self-managed deployments.
     *
     * @see https://www.mongodb.com/docs/atlas/atlas-vector-search/vector-search-stage/
     *
     * @return Collection<int, TModel>
     */
    public function vectorSearch(
        string $index,
        string $path,
        array|null $queryVector = null,
        int $limit = 10,
        bool $exact = false,
        QueryInterface|array $filter = [],
        int|null $numCandidates = null,
        string|null $query = null,
        string|null $model = null,
    ): Collection {
        $results = $this->toBase()->vectorSearch(
            index: $index,
            path: $path,
            limit: $limit,
            queryVector: $queryVector,
            exact: $exact,
            filter: $filter,
            numCandidates: $numCandidates,
            query: $query,
            model: $model,
        );

        return $this->hydrate($results->all());
    }

    /**
     * Supports the Filament bridge.
     *
     * @internal
     */
    public function orderByRelationAggregate(
        string $relation,
        string $column,
        string $function,
        string|SortDirection $direction = 'asc',
        ?Closure $callback = null,
    ): static {
        $field = $this->addRelationAggregateField($relation, $column, $function, $callback);

        $this->orderBy($field, $direction);

        return $this;
    }

    /**
     * Supports the Filament bridge.
     *
     * @internal
     */
    public function whereRelationAggregate(
        string $relation,
        string $column,
        string $function,
        string $operator,
        float $value,
        ?Closure $callback = null,
    ): static {
        RelationAggregate::assertComparisonOperator($operator);

        $field = $this->addRelationAggregateField($relation, $column, $function, $callback);

        if (! in_array($operator, ['!=', '<>'], true) || in_array(strtolower($function), ['count', 'exists'], true)) {
            return $this->where($field, $operator, $value);
        }

        return $this->where(fn (self $query) => $query->where($field, $operator, $value)->whereNotNull($field));
    }

    /**
     * Supports the Filament bridge.
     *
     * @internal
     *
     * @param list<int|string> $orderedKeys
     */
    public function reorderRecords(string $keyColumn, string $orderColumn, array $orderedKeys): void
    {
        foreach (array_values($orderedKeys) as $index => $recordKey) {
            (clone $this)->where($keyColumn, $recordKey)->update([$orderColumn => $index + 1]);
        }
    }

    private function addRelationAggregateField(
        string $relation,
        string $column,
        string $function,
        ?Closure $callback,
    ): string {
        $this->assertRelationIsNotNested($relation);

        $resolvedRelation = $this->getRelationWithoutConstraints($relation);
        $aggregate = RelationAggregate::of($function, $this->aggregatedColumn($resolvedRelation, $column));
        $field = sprintf('__aggregate_%s_%s_%d', $aggregate->function, $relation, self::$relationAggregateSequence++);

        $this->relationAggregateFields[] = $field;

        $this->addAggregateValue($resolvedRelation, $field, $callback, $aggregate);
        $this->mongoQuery()->addInternalFieldToUnset($field);

        return $field;
    }

    /** @param Relation<Model, Model, mixed> $relation */
    private function aggregatedColumn(Relation $relation, string $column): string
    {
        if ($relation instanceof EmbedsOneOrMany) {
            return RelationLookup::resolveField($relation->getParent(), $column, root: false);
        }

        return RelationLookup::resolveField($relation->getRelated(), $column);
    }

    private function assertRelationIsNotNested(string $relation): void
    {
        if (! str_contains($relation, '.')) {
            return;
        }

        throw new LogicException(sprintf('The nested relation "%s" is not supported on a relation aggregate. Aggregate the relation of the model itself.', $relation));
    }

    /** @param Relation<Model, Model, mixed> $relation */
    private function addAggregateValue(Relation $relation, string $field, ?Closure $callback, RelationAggregate $aggregate): void
    {
        if ($relation instanceof EmbedsOneOrMany && $callback === null && $relation->getRelated()->getGlobalScopes() === [] && $aggregate->isComputableInParent()) {
            $this->mongoQuery()->addInternalStage(
                ['$addFields' => [$field => $aggregate->valueInParent('$' . $relation->getLocalKeyName())]],
                neededForCount: false,
            );

            return;
        }

        $this->addValueFromRelatedDocuments($relation, $field, $callback, $aggregate);
    }

    /** @param Relation<Model, Model, mixed> $relation */
    private function addValueFromRelatedDocuments(Relation $relation, string $field, ?Closure $callback, RelationAggregate $aggregate): void
    {
        $alias = $field . '_related';

        $temporaryFields = $relation instanceof EmbedsOneOrMany
            ? $this->addEmbeddedRelatedStages($relation, $alias, $callback, $aggregate)
            : $this->addReferencedRelatedStages($relation, $alias, $callback, $aggregate);

        $this->mongoQuery()->addInternalStage(['$addFields' => [$field => $aggregate->valueIn($alias)]], neededForCount: false);

        foreach ([...$temporaryFields, $alias] as $temporaryField) {
            $this->mongoQuery()->addInternalFieldToUnset($temporaryField);
        }
    }

    /**
     * @param Relation<Model, Model, mixed> $relation
     *
     * @return list<string>
     */
    private function addReferencedRelatedStages(Relation $relation, string $alias, ?Closure $callback, RelationAggregate $aggregate): array
    {
        $lookup = RelationLookup::for(
            $relation,
            $alias,
            $callback,
            aggregated: true,
            finalStages: $aggregate->stagesOverRelated(),
        );

        foreach ($lookup->stages as $stage) {
            $this->mongoQuery()->addInternalStage($stage, neededForCount: false);
        }

        return [$lookup->keysField];
    }

    /** @return list<string> */
    private function addEmbeddedRelatedStages(EmbedsOneOrMany $relation, string $alias, ?Closure $callback, RelationAggregate $aggregate): array
    {
        $stages = [...self::embeddedDocumentStages($relation, self::embeddedQuery($relation, $callback)), ...$aggregate->stagesOverRelated()];

        $this->mongoQuery()->addInternalStage(RelationLookup::ofEmbeddedDocuments($this->mongoQuery(), $relation, $alias, $stages), neededForCount: false);

        return [];
    }

    /** @inheritdoc */
    #[Override]
    public function whereNot($column, $operator = null, $value = null, $boolean = 'and')
    {
        if (func_num_args() === 2 && MongoQueryBuilder::hasOperatorKey($operator) && ! is_array($column)) {
            return parent::whereNot($column, $operator, null, $boolean);
        }

        return parent::whereNot(...func_get_args());
    }

    /** @inheritdoc */
    #[Override]
    public function orWhereNot($column, $operator = null, $value = null)
    {
        if (func_num_args() === 2 && MongoQueryBuilder::hasOperatorKey($operator) && ! is_array($column)) {
            return $this->whereNot($column, $operator, null, 'or');
        }

        return parent::orWhereNot(...func_get_args());
    }

    /** @inheritdoc */
    #[Override]
    public function cursorPaginate($perPage = null, $columns = ['*'], $cursorName = 'cursor', $cursor = null)
    {
        foreach ($this->relationAggregateFields as $field) {
            if (! isset($this->mongoQuery()->orders[$field])) {
                continue;
            }

            throw new LogicException('Cursor pagination is not supported on a query sorted with orderByRelationAggregate(). Use paginate() or simplePaginate() instead.');
        }

        return parent::cursorPaginate($perPage, $columns, $cursorName, $this->withDateParameters($this->resolveCursor($cursor, $cursorName)));
    }

    /** @inheritdoc */
    #[Override]
    protected function cursorPaginator($items, $perPage, $cursor, $options)
    {
        return new MongoCursorPaginator($items, $perPage, $cursor, $options);
    }

    private function resolveCursor(mixed $cursor, string $cursorName): ?Cursor
    {
        if ($cursor instanceof Cursor) {
            return $cursor;
        }

        return is_string($cursor)
            ? Cursor::fromEncoded($cursor)
            : CursorPaginator::resolveCurrentCursor($cursorName, $cursor);
    }

    /**
     * A cursor carries dates as strings. MongoDB does not compare a string
     * with a date, so the parameters of date attributes are converted back.
     */
    private function withDateParameters(?Cursor $cursor): ?Cursor
    {
        if ($cursor === null) {
            return null;
        }

        $parameters = $cursor->toArray();
        unset($parameters['_pointsToNextItems']);

        foreach ($parameters as $column => $value) {
            $parameters[$column] = $this->isDateColumn((string) $column) && is_string($value)
                ? $this->model->fromDateTime($value)
                : $value;
        }

        return new Cursor($parameters, $cursor->pointsToNextItems());
    }

    private function isDateColumn(string $column): bool
    {
        return in_array($column, $this->model->getDates(), true)
            || $this->model->hasCast($column, ['date', 'datetime', 'immutable_date', 'immutable_datetime', 'custom_datetime', 'immutable_custom_datetime']);
    }

    /**
     * Supports the Filament bridge.
     *
     * @internal
     */
    public function applyGroupedConstraints(Closure $constraints): static
    {
        $this->callScope($constraints);

        return $this;
    }

    private function mongoQuery(): MongoQueryBuilder
    {
        $query = $this->getQuery();

        assert($query instanceof MongoQueryBuilder, 'Unexpected query type returned from the Eloquent builder, expecting ' . MongoQueryBuilder::class);

        return $query;
    }

    /**
     * @param array $options
     *
     * @inheritdoc
     */
    #[Override]
    public function update(array $values, array $options = [])
    {
        // Intercept operations on embedded models and delegate logic
        // to the parent relation instance.
        $relation = $this->getParentRelation();
        if ($relation) {
            $relation->performUpdate($this->model, $values);

            return 1;
        }

        return $this->toBase()->update($this->addUpdatedAtColumn($values), $options);
    }

    /** @inheritdoc */
    public function insert(array $values)
    {
        // Intercept operations on embedded models and delegate logic
        // to the parent relation instance.
        $relation = $this->getParentRelation();
        if ($relation) {
            $relation->performInsert($this->model, $values);

            return true;
        }

        return parent::insert($values);
    }

    /** @inheritdoc */
    public function insertGetId(array $values, $sequence = null)
    {
        // Intercept operations on embedded models and delegate logic
        // to the parent relation instance.
        $relation = $this->getParentRelation();
        if ($relation) {
            $relation->performInsert($this->model, $values);

            return $this->model->getKey();
        }

        return parent::insertGetId($values, $sequence);
    }

    /** @inheritdoc */
    public function delete()
    {
        // Intercept operations on embedded models and delegate logic
        // to the parent relation instance.
        $relation = $this->getParentRelation();
        if ($relation) {
            $relation->performDelete($this->model);

            return $this->model->getKey();
        }

        return parent::delete();
    }

    /** @inheritdoc */
    public function increment($column, $amount = 1, array $extra = [])
    {
        // Intercept operations on embedded models and delegate logic
        // to the parent relation instance.
        $relation = $this->getParentRelation();
        if ($relation) {
            return $this->update(array_merge([$column => $this->model->{$column}], $extra));
        }

        return parent::increment($column, $amount, $extra);
    }

    /** @inheritdoc */
    public function decrement($column, $amount = 1, array $extra = [])
    {
        // Intercept operations on embedded models and delegate logic
        // to the parent relation instance.
        $relation = $this->getParentRelation();
        if ($relation) {
            return $this->update(array_merge([$column => $this->model->{$column}], $extra));
        }

        return parent::decrement($column, $amount, $extra);
    }

    /**
     * @param (Closure(\MongoDB\Collection):T)|Expression|null $value
     *
     * @return ($value is Closure ? (T is CursorInterface ? Collection<int, TModel> : T|TModel|Collection<int, TModel>) : ($value is null ? \MongoDB\Collection : \Illuminate\Contracts\Database\Query\Expression))
     *
     * @template T
     */
    public function raw($value = null)
    {
        // Get raw results from the query builder.
        $results = $this->query->raw($value);

        // Convert MongoCursor results to a collection of models.
        if ($results instanceof CursorInterface) {
            $results->setTypeMap(['root' => 'array', 'document' => 'array', 'array' => 'array']);
            $results = array_map(fn ($document) => $this->query->getGrammar()->prepareFieldsForResult($document), iterator_to_array($results));

            return $this->hydrate($results);
        }

        // Convert MongoDB Document to a single object.
        if (is_object($results) && (property_exists($results, '_id') || property_exists($results, 'id'))) {
            $results = (array) match (true) {
                $results instanceof BSONDocument => $results->getArrayCopy(),
                $results instanceof Document => $results->toPHP(['root' => 'array', 'document' => 'array', 'array' => 'array']),
                default => $results,
            };
        }

        // The result is a single object.
        if (is_array($results) && (array_key_exists('_id', $results) || array_key_exists('id', $results))) {
            $results = $this->query->getGrammar()->prepareFieldsForResult($results);

            return $this->model->newFromBuilder($results);
        }

        return $results;
    }

    #[Override]
    public function firstOrCreate(array $attributes = [], Closure|array $values = [])
    {
        $instance = (clone $this)->where($attributes)->first();
        if ($instance !== null) {
            return $instance;
        }

        // createOrFirst is not supported in transaction.
        if ($this->getConnection()->getSession()?->isInTransaction()) {
            return $this->create(array_replace($attributes, value($values)));
        }

        return $this->createOrFirst($attributes, $values);
    }

    #[Override]
    public function createOrFirst(array $attributes = [], Closure|array $values = [])
    {
        // The duplicate key error would abort the transaction. Using the regular firstOrCreate in that case.
        if ($this->getConnection()->getSession()?->isInTransaction()) {
            return $this->firstOrCreate($attributes, $values);
        }

        try {
            return $this->create(array_replace($attributes, value($values)));
        } catch (UniqueConstraintViolationException $e) {
            return $this->where($attributes)->first() ?? throw $e;
        }
    }

    /**
     * Add the "updated at" column to an array of values.
     * TODO Remove if https://github.com/laravel/framework/commit/6484744326531829341e1ff886cc9b628b20d73e
     * will be reverted
     * Issue in laravel/frawework https://github.com/laravel/framework/issues/27791.
     */
    #[Override]
    protected function addUpdatedAtColumn(array $values)
    {
        if (! $this->model->usesTimestamps() || $this->model->getUpdatedAtColumn() === null) {
            return $values;
        }

        $column = $this->model->getUpdatedAtColumn();
        if (isset($values['$set'][$column])) {
            return $values;
        }

        $values = array_replace(
            [$column => $this->model->freshTimestampString()],
            $values,
        );

        return $values;
    }

    public function getConnection(): Connection
    {
        return $this->query->getConnection();
    }

    /** @inheritdoc */
    #[Override]
    protected function ensureOrderForCursorPagination($shouldReverse = false)
    {
        if (empty($this->query->orders)) {
            $this->enforceOrderBy();
        }

        if ($shouldReverse) {
            $this->query->orders = collect($this->query->orders)
                ->map(static fn (int $direction) => $direction === 1 ? -1 : 1)
                ->toArray();
        }

        return collect($this->query->orders)
            ->map(static fn ($direction, $column) => [
                'column' => $column,
                'direction' => $direction === 1 ? 'asc' : 'desc',
            ])->values();
    }

    /**
     * Get the parent relation of the embedded model.
     *
     * getParentRelation() is provided by the DocumentModel trait, which PHPStan cannot resolve
     * on the generic model type.
     */
    private function getParentRelation(): ?Relation
    {
        assert(method_exists($this->model, 'getParentRelation'));

        return $this->model->getParentRelation();
    }
}
