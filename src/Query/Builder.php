<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Query;

use ArgumentCountError;
use BadMethodCallException;
use Carbon\CarbonPeriod;
use Closure;
use Illuminate\Database\Query\Builder as BaseBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;
use LogicException;
use MongoDB\BSON\Binary;
use MongoDB\BSON\Document;
use MongoDB\BSON\ObjectID;
use MongoDB\BSON\PackedArray;
use MongoDB\BSON\Regex;
use MongoDB\BSON\Serializable;
use MongoDB\BSON\Type;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Builder\BuilderEncoder;
use MongoDB\Builder\Expression as MongoExpression;
use MongoDB\Builder\Pipeline as MongoPipeline;
use MongoDB\Builder\Search;
use MongoDB\Builder\Stage;
use MongoDB\Builder\Stage\FluentFactoryTrait;
use MongoDB\Builder\Type\QueryInterface;
use MongoDB\Builder\Type\SearchOperatorInterface;
use MongoDB\Builder\Type\StageInterface;
use MongoDB\Driver\Cursor;
use MongoDB\Driver\Exception\BulkWriteException;
use MongoDB\Driver\Exception\ServerException;
use MongoDB\Driver\ReadPreference;
use MongoDB\Laravel\Connection;
use MongoDB\Laravel\Helpers\RelationLookup;
use Override;
use ReflectionMethod;
use RuntimeException;
use SortDirection;
use stdClass;
use TypeError;

use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_intersect_key;
use function array_is_list;
use function array_key_exists;
use function array_key_first;
use function array_keys;
use function array_map;
use function array_merge;
use function array_pop;
use function array_replace;
use function array_values;
use function assert;
use function blank;
use function call_user_func;
use function call_user_func_array;
use function count;
use function ctype_xdigit;
use function dd;
use function dump;
use function end;
use function explode;
use function func_get_args;
use function func_num_args;
use function get_debug_type;
use function get_object_vars;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_callable;
use function is_float;
use function is_int;
use function is_numeric;
use function is_object;
use function is_string;
use function iterator_to_array;
use function md5;
use function preg_match;
use function preg_quote;
use function preg_replace_callback;
use function serialize;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use function trait_exists;
use function var_export;

use const PREG_UNMATCHED_AS_NULL;

/**
 * @property Connection $connection
 * @property Grammar    $grammar
 */
class Builder extends BaseBuilder
{
    private const MAX_BSON_DOCUMENT_SIZE = 16 * 1024 * 1024;

    private const REGEX_DELIMITERS = ['/', '#', '~'];

    private const DUPLICATE_KEY_ERROR = 11000;

    /** Internal sentinel so array-of-wheres calls skip the $eq hardening. */
    private const UNSAFE_FIELD_QUERY = 'unsafe-field-query';

    /**
     * The database collection.
     *
     * @var \MongoDB\Collection
     */
    protected $collection;

    /**
     * The column projections.
     *
     * @var array
     */
    public array $projections = [];

    /**
     * The cursor hint value.
     *
     * @var int
     */
    public $hint;

    private ReadPreference $readPreference;

    private ?Pipeline $pipeline = null;

    /**
     * Custom options to add to the query.
     *
     * @var array
     */
    public array $options = [];

    /**
     * All of the available clause operators.
     *
     * @var array
     */
    public $operators = [
        '=',
        '<',
        '>',
        '<=',
        '>=',
        '<>',
        '!=',
        'like',
        'not like',
        'between',
        'ilike',
        '&',
        '|',
        '^',
        '<<',
        '>>',
        'rlike',
        'regexp',
        'not regexp',
        'exists',
        'type',
        'mod',
        'where',
        'all',
        'size',
        'regex',
        'not regex',
        'text',
        'slice',
        'elemmatch',
        'geowithin',
        'geointersects',
        'near',
        'nearsphere',
        'geometry',
        'maxdistance',
        'center',
        'centersphere',
        'box',
        'polygon',
        'uniquedocs',
    ];

    /**
     * Operator conversion.
     *
     * @var array
     */
    protected array $conversion = [
        '=' => 'eq',
        '!=' => 'ne',
        '<>' => 'ne',
        '<' => 'lt',
        '<=' => 'lte',
        '>' => 'gt',
        '>=' => 'gte',
        'regexp' => 'regex',
        'not regexp' => 'not regex',
        'ilike' => 'like',
        'elemmatch' => 'elemMatch',
        'geointersects' => 'geoIntersects',
        'geowithin' => 'geoWithin',
        'nearsphere' => 'nearSphere',
        'maxdistance' => 'maxDistance',
        'centersphere' => 'centerSphere',
        'uniquedocs' => 'uniqueDocs',
    ];

    /**
     * Set the projections.
     *
     * @param  array $columns
     *
     * @return $this
     */
    public function project($columns)
    {
        $this->projections = is_array($columns) ? $columns : func_get_args();

        return $this;
    }

    /**
     * Set the cursor hint.
     *
     * @param  mixed $index
     *
     * @return $this
     */
    public function hint($index)
    {
        $this->hint = $index;

        return $this;
    }

    /**
     * @internal Used by the Eloquent\Builder hooks that bridge Filament.
     *
     * @param array<string, mixed>|StageInterface $stage
     */
    public function addInternalStage(array|StageInterface $stage, bool $neededForCount = true): static
    {
        $this->pipeline()->addStage($stage, $neededForCount);

        return $this;
    }

    /**
     * The stage runs after the sort, skip and limit of the query, so it only reads the documents of the page.
     *
     * @internal
     *
     * @param array<string, mixed>|StageInterface $stage
     */
    public function addInternalStageAfterPaging(array|StageInterface $stage): static
    {
        $this->pipeline()->addStageAfterPaging($stage);

        return $this;
    }

    /** @internal Used by the Eloquent\Builder hooks that bridge Filament. */
    public function addInternalFieldToUnset(string $field): static
    {
        $this->pipeline()->unsetTemporaryField($field);

        return $this;
    }

    public function __clone()
    {
        if ($this->pipeline !== null) {
            $this->pipeline = clone $this->pipeline;
        }
    }

    private function pipeline(): Pipeline
    {
        return $this->pipeline ??= new Pipeline();
    }

    private function effectivePipeline(): ?Pipeline
    {
        $pipeline = $this->pipeline === null ? null : clone $this->pipeline;

        foreach ($this->nestedQueries() as $query) {
            $pipeline = $this->mergeNestedPipeline($pipeline, $query);
        }

        return $pipeline;
    }

    private function mergeNestedPipeline(?Pipeline $pipeline, self $query): ?Pipeline
    {
        $nested = $query->effectivePipeline();

        if ($nested === null) {
            return $pipeline;
        }

        $pipeline ??= new Pipeline();
        $pipeline->mergeFrom($nested);

        return $pipeline;
    }

    /** @return list<self> */
    private function nestedQueries(): array
    {
        $queries = [];

        foreach ($this->wheres as $where) {
            if ($this->isNestedQuery($where)) {
                $queries[] = $where['query'];
            }
        }

        return $queries;
    }

    /** @param array<string, mixed> $where */
    private function isNestedQuery(array $where): bool
    {
        return ($where['type'] ?? null) === 'Nested' && ($where['query'] ?? null) instanceof self;
    }

    private function assertWritable(): void
    {
        $this->effectivePipeline()?->assertWritable();
    }

    private function assertCarriesNoStage(): void
    {
        $pipeline = $this->effectivePipeline();

        if ($pipeline === null || $pipeline->isEmpty()) {
            return;
        }

        throw new LogicException('An $elemMatch constraint cannot carry pipeline stages, because a stage cannot be hoisted out of the $elemMatch operator. Attach the stage to the outer query instead.');
    }

    /** @inheritdoc */
    #[Override]
    public function find($id, $columns = [])
    {
        return $this->where('_id', '=', $this->convertKey($id))->first($columns);
    }

    /** @inheritdoc */
    #[Override]
    public function value($column)
    {
        $result = (array) $this->first([$column]);

        return Arr::get($result, $column);
    }

    /** @inheritdoc */
    #[Override]
    public function get($columns = [])
    {
        return $this->getFresh($columns);
    }

    /** @inheritdoc */
    #[Override]
    public function cursor($columns = [])
    {
        $result = $this->getFresh($columns, true);
        if ($result instanceof LazyCollection) {
            return $result;
        }

        throw new RuntimeException('Query not compatible with cursor');
    }

    /**
     * Die and dump the current MongoDB query
     *
     * @return never-return
     */
    #[Override]
    public function dd()
    {
        dd($this->toMql());
    }

    /**
     * Dump the current MongoDB query
     *
     * @param mixed ...$args
     *
     * @return $this
     */
    #[Override]
    public function dump(mixed ...$args)
    {
        dump($this->toMql(), ...$args);

        return $this;
    }

    /**
     * Return the MongoDB query to be run in the form of an element array like ['method' => [arguments]].
     *
     * Example: ['find' => [['name' => 'John Doe'], ['projection' => ['birthday' => 1]]]]
     *
     * @return array<string, mixed[]>
     */
    public function toMql(): array
    {
        // Mirrors Laravel's toSql(), which invokes the callbacks so they apply
        // to every query compiled from this builder.
        $this->applyBeforeQueryCallbacks();

        $pipeline = $this->effectivePipeline();
        $command = $this->compileCommand();

        return $pipeline === null ? $command : $pipeline->applyTo($command);
    }

    /**
     * MongoDB has no wildcard: a selection of every field is an absent projection.
     *
     * @param array<array-key, mixed> $columns
     *
     * @return list<mixed>
     */
    private function selectedFields(array $columns): array
    {
        return (new ColumnSelection($columns, (string) $this->from))->fields();
    }

    /**
     * @internal
     *
     * @param array<array-key, mixed> $columns
     *
     * @return array<string, mixed>
     */
    public function effectiveProjection(array $columns): array
    {
        $optionProjection = $this->options['projection'] ?? null;

        if ($optionProjection instanceof stdClass || is_array($optionProjection)) {
            return (array) $optionProjection;
        }

        return $this->projectionOf($this->selectedFields($columns));
    }

    /** @internal */
    public function addInternalProjection(string $field, mixed $specification): void
    {
        $this->projections[$field] = $specification;

        $optionProjection = $this->options['projection'] ?? null;

        if (! $optionProjection instanceof stdClass && ! is_array($optionProjection)) {
            return;
        }

        $internal = [$field => $specification];

        $this->options['projection'] = $optionProjection instanceof stdClass
            ? (object) array_replace((array) $optionProjection, $internal)
            : array_replace($optionProjection, $internal);
    }

    /**
     * @param list<mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function projectionOf(array $fields): array
    {
        $projection = $this->grammar->prepareFieldsForQuery(array_fill_keys($fields, true));

        return $this->projections ? array_replace($projection, $this->projections) : $projection;
    }

    /** @return array<string, mixed[]> */
    private function compileCommand(): array
    {
        $columns = $this->selectedFields($this->columns ?? []);

        $wheres = $this->compileWheres();
        $wheres = $this->grammar->prepareFieldsForQuery($wheres);

        // Use MongoDB's aggregation framework when using grouping or aggregation functions.
        if ($this->groups || $this->aggregate) {
            $group = [];
            $unwinds = [];
            $set = [];

            // Add grouping columns to the $group part of the aggregation pipeline.
            if ($this->groups) {
                foreach ($this->groups as $column) {
                    $group['_id'][$column] = '$' . $column;

                    // When grouping, also add the $last operator to each grouped field,
                    // this mimics SQL's behaviour a bit.
                    $group[$column] = ['$last' => '$' . $column];
                }
            }

            // Add the last value of each column when there is no aggregate function.
            if ($this->groups && ! $this->aggregate) {
                foreach ($columns as $column) {
                    // The _id field holds the grouping keys and must not be
                    // overwritten by an accumulator when it is selected.
                    if ($column === '_id') {
                        continue;
                    }

                    $key = str_replace('.', '_', $column);

                    $group[$key] = ['$last' => '$' . $column];
                }
            }

            // Add aggregation functions to the $group part of the aggregation pipeline,
            // these may override previous aggregations.
            if ($this->aggregate) {
                $function = $this->aggregate['function'];

                foreach ($this->aggregate['columns'] as $column) {
                    // Add unwind if a subdocument array should be aggregated
                    // column: subarray.price => {$unwind: '$subarray'}
                    $splitColumns = explode('.*.', $column);
                    if (count($splitColumns) === 2) {
                        $unwinds[] = $splitColumns[0];
                        $column = implode('.', $splitColumns);
                    }

                    $aggregations = blank($this->aggregate['columns']) ? [] : $this->aggregate['columns'];

                    if ($column === '*' && $function === 'count' && ! $this->groups) {
                        $options = $this->options;
                        if ($this->hint) {
                            $options += ['hint' => $this->hint];
                        }

                        $options = $this->inheritConnectionOptions($options);

                        return ['countDocuments' => [$wheres, $options]];
                    }

                    // "aggregate" is the name of the field that will hold the aggregated value.
                    if ($function === 'count') {
                        if ($column === '*' || $aggregations === []) {
                            // Translate count into sum.
                            $group['aggregate'] = ['$sum' => 1];
                        } else {
                            // Count the number of distinct values.
                            $group['aggregate'] = ['$addToSet' => '$' . $column];
                            $set['aggregate'] = ['$size' => '$aggregate'];
                        }
                    } else {
                        $group['aggregate'] = ['$' . $function => '$' . $column];
                    }
                }
            }

            // The _id field is mandatory when using grouping.
            if ($group && empty($group['_id'])) {
                $group['_id'] = null;
            }

            // Build the aggregation pipeline.
            $pipeline = [];
            if ($wheres) {
                $pipeline[] = ['$match' => $wheres];
            }

            // apply unwinds for subdocument array aggregation
            foreach ($unwinds as $unwind) {
                $pipeline[] = ['$unwind' => '$' . $unwind];
            }

            if ($group) {
                $pipeline[] = ['$group' => $group];
            }

            if ($set) {
                $pipeline[] = ['$set' => $set];
            }

            // Apply order and limit
            if ($this->orders) {
                $pipeline[] = ['$sort' => $this->grammar->prepareFieldsForQuery($this->orders)];
            }

            if ($this->offset) {
                $pipeline[] = ['$skip' => $this->offset];
            }

            if ($this->limit) {
                $pipeline[] = ['$limit' => $this->limit];
            }

            if ($this->projections) {
                $pipeline[] = ['$project' => $this->projections];
            }

            $options = [
                'typeMap' => ['root' => 'object', 'document' => 'array'],
            ];

            if ($this->hint) {
                $options['hint'] = $this->hint;
            }

            // Add custom query options
            if (count($this->options)) {
                $options = array_replace($options, $this->options);
            }

            $options = $this->inheritConnectionOptions($options);

            return ['aggregate' => [$pipeline, $options]];
        }

        // Distinct query
        if ($this->distinct) {
            // Return distinct results directly
            $column = $columns[0] ?? '_id';

            $options = $this->inheritConnectionOptions($this->options);

            return ['distinct' => [$column, $wheres, $options]];
        }

        // Normal query
        $projection = $this->projectionOf($columns);

        $options = [];

        // Apply order, offset, limit and projection
        if ($this->orders) {
            $options['sort'] = $this->grammar->prepareFieldsForQuery($this->orders);
        }

        if ($this->offset) {
            $options['skip'] = $this->offset;
        }

        if ($this->limit) {
            $options['limit'] = $this->limit;
        }

        if ($this->hint) {
            $options['hint'] = $this->hint;
        }

        if ($projection) {
            $options['projection'] = $projection;
        }

        $options['typeMap'] = ['root' => 'object', 'document' => 'array'];

        // Add custom query options
        if (count($this->options)) {
            $options = array_replace($options, $this->options);
        }

        $options = $this->inheritConnectionOptions($options);

        return ['find' => [$wheres, $options]];
    }

    /**
     * Execute the query as a fresh "select" statement.
     *
     * @param  array $columns
     * @param  bool  $returnLazy
     *
     * @return array|static[]|Collection|LazyCollection
     */
    public function getFresh($columns = [], $returnLazy = false)
    {
        try {
            return $this->runFreshSelect($columns, $returnLazy);
        } catch (ServerException $exception) {
            throw RelationLookup::explainFailure($exception);
        }
    }

    /** @return array|static[]|Collection|LazyCollection */
    private function runFreshSelect($columns, bool $returnLazy)
    {
        // If no columns have been specified for the select statement, we will set them
        // here to either the passed columns, or the standard default of retrieving
        // all of the columns on the table using the "wildcard" column character.
        if ($this->columns === null) {
            $this->columns = $columns;
        }

        $this->columns = $this->selectedFields($this->columns);

        $command = $this->toMql();
        assert(count($command) >= 1, 'At least one method call is required to execute a query');

        $result = $this->collection;
        foreach ($command as $method => $arguments) {
            $result = call_user_func_array([$result, $method], $arguments);
        }

        // countDocuments method returns int, wrap it to the format expected by the framework
        if (is_int($result)) {
            $result = [
                [
                    '_id'       => null,
                    'aggregate' => $result,
                ],
            ];
        }

        if ($returnLazy) {
            return LazyCollection::make(function () use ($result) {
                foreach ($result as $item) {
                    yield $this->grammar->prepareFieldsForResult($item);
                }
            });
        }

        if ($result instanceof Cursor) {
            $result = $result->toArray();
        }

        foreach ($result as &$document) {
            if (is_array($document) || is_object($document)) {
                $document = $this->grammar->prepareFieldsForResult($document);
            }
        }

        return new Collection($result);
    }

    /**
     * Generate the unique cache key for the current query.
     *
     * @return string
     */
    public function generateCacheKey()
    {
        $key = [
            'connection' => $this->collection->getDatabaseName(),
            'collection' => $this->collection->getCollectionName(),
            'wheres' => $this->wheres,
            'columns' => $this->columns,
            'groups' => $this->groups,
            'orders' => $this->orders,
            'offset' => $this->offset,
            'limit' => $this->limit,
            'aggregate' => $this->aggregate,
        ];

        return md5(serialize(array_values($key)));
    }

    /** @return ($function is null ? AggregationBuilder : mixed) */
    #[Override]
    public function aggregate($function = null, $columns = ['*'])
    {
        $this->applyBeforeQueryCallbacks();

        assert(is_array($columns), new TypeError(sprintf('Argument #2 ($columns) must be of type array, %s given', get_debug_type($columns))));

        if ($function === null) {
            if (! trait_exists(FluentFactoryTrait::class)) {
                // This error will be unreachable when the mongodb/builder package will be merged into mongodb/mongodb
                throw new BadMethodCallException('Aggregation builder requires package mongodb/builder 0.2+');
            }

            if ($columns !== ['*']) {
                throw new InvalidArgumentException('Columns cannot be specified to create an aggregation builder. Add a $project stage instead.');
            }

            if ($this->wheres) {
                throw new BadMethodCallException('Aggregation builder does not support previous query-builder instructions. Use a $match stage instead.');
            }

            return new AggregationBuilder($this->collection, $this->options, $this->connection);
        }

        $this->aggregate = [
            'function' => $function,
            'columns' => $columns,
        ];

        $previousColumns = $this->columns;

        // We will also back up the select bindings since the select clause will be
        // removed when performing the aggregate function. Once the query is run
        // we will add the bindings back onto this query so they can get used.
        $previousSelectBindings = $this->bindings['select'];

        $this->bindings['select'] = [];

        $results = $this->get($columns);

        // Once we have executed the query, we will reset the aggregate property so
        // that more select queries can be executed against the database without
        // the aggregate value getting in the way when the grammar builds it.
        $this->aggregate = null;
        $this->columns = $previousColumns;
        $this->bindings['select'] = $previousSelectBindings;

        // When the aggregation is per group, we return the results as is.
        if ($this->groups) {
            return $results->map(function (object $result) {
                unset($result->id);

                return $result;
            });
        }

        if (isset($results[0])) {
            $result = (array) $results[0];

            return $result['aggregate'];
        }
    }

    /**
     * @param string $function
     * @param array  $columns
     *
     * @return mixed
     */
    public function aggregateByGroup(string $function, array $columns = ['*'])
    {
        if (count($columns) > 1) {
            throw new InvalidArgumentException('Aggregating by group requires zero or one columns.');
        }

        return $this->aggregate($function, $columns);
    }

    /** @inheritdoc */
    #[Override]
    public function exists()
    {
        return $this->first(['id']) !== null;
    }

    /** @inheritdoc */
    public function distinct($column = false)
    {
        $this->distinct = true;

        if ($column) {
            $this->columns = [$column];
        }

        return $this;
    }

    /**
     * @param SortDirection|int|string|array $direction
     *
     * @inheritdoc
     */
    #[Override]
    public function orderBy($column, $direction = 'asc')
    {
        if ($direction instanceof SortDirection) {
            $direction = match ($direction) {
                SortDirection::Ascending => 1,
                SortDirection::Descending => -1,
                default => throw new InvalidArgumentException('Unexpected SortDirection enum case.'),
            };
        } elseif (is_string($direction)) {
            $direction = match ($direction) {
                'asc', 'ASC' => 1,
                'desc', 'DESC' => -1,
                default => throw new InvalidArgumentException('Order direction must be "asc", "desc" or a case from the SortDirection enum.'),
            };
        }

        $column = (string) $column;
        if ($column === 'natural') {
            $this->orders['$natural'] = $direction;
        } else {
            $this->orders[$column] = $direction;
        }

        return $this;
    }

    /**
     * Override Illuminate's removeExistingOrdersFor to support associative order storage used by MongoDB.
     *
     * @inheritdoc
     */
    #[Override]
    protected function removeExistingOrdersFor($column): array
    {
        $orders = $this->orders ?? [];

        $toUnset = array_filter(
            array_keys($orders),
            function ($orderColumn) use ($column) {
                return $orderColumn === $column
                    || ($orderColumn === 'id' && $column === '_id')
                    || ($orderColumn === '_id' && $column === 'id');
            },
        );

        foreach ($toUnset as $column) {
            unset($orders[$column]);
        }

        return $orders;
    }

    /** @inheritdoc */
    #[Override]
    public function whereBetween($column, iterable $values, $boolean = 'and', $not = false)
    {
        $type = 'between';

        if ($values instanceof Collection) {
            $values = $values->all();
        }

        if (is_array($values) && (! array_is_list($values) || count($values) !== 2)) {
            throw new InvalidArgumentException('Between $values must be a list with exactly two elements: [min, max]');
        }

        $this->wheres[] = [
            'column'  => $column,
            'type'    => $type,
            'boolean' => $boolean,
            'values'  => $values,
            'not'     => $not,
        ];

        return $this;
    }

    /** @inheritdoc */
    #[Override]
    public function insert(array $values)
    {
        // Allow empty insert batch for consistency with Eloquent SQL
        if ($values === []) {
            return true;
        }

        // Since every insert gets treated like a batch insert, we will have to detect
        // if the user is inserting a single document or an array of documents.
        $batch = true;

        foreach ($values as $value) {
            // As soon as we find a value that is not an array we assume the user is
            // inserting a single document.
            if (! is_array($value)) {
                $batch = false;
                break;
            }
        }

        if (! $batch) {
            $values = [$values];
        }

        $this->applyBeforeQueryCallbacks();

        $values = array_map(
            $this->grammar->prepareFieldsForQuery(...),
            $values,
        );

        $options = $this->inheritConnectionOptions();

        $result = $this->collection->insertMany($values, $options);

        return $result->isAcknowledged();
    }

    /** @inheritdoc */
    #[Override]
    public function insertGetId(array $values, $sequence = null)
    {
        $this->applyBeforeQueryCallbacks();

        $options = $this->inheritConnectionOptions();

        $values = $this->grammar->prepareFieldsForQuery($values);

        $result = $this->collection->insertOne($values, $options);

        if (! $result->isAcknowledged()) {
            return null;
        }

        return match ($sequence) {
            '_id', 'id', null => $result->getInsertedId(),
            default => $values[$sequence],
        };
    }

    /** @inheritdoc */
    #[Override]
    public function update(array $values, array $options = [])
    {
        // Use $set as default operator for field names that are not in an operator
        foreach ($values as $key => $value) {
            if (is_string($key) && str_starts_with($key, '$')) {
                continue;
            }

            $values['$set'][$key] = $value;
            unset($values[$key]);
        }

        return $this->performUpdate($values, $options);
    }

    /**
     * @inheritdoc
     *
     * Pass one row per call when changing a shard key can move a document between shards.
     * Concurrent keyed upserts with automatic encryption need a unique index on unencrypted selector fields.
     */
    #[Override]
    public function upsert(array $values, $uniqueBy, $update = null): int
    {
        if ($values === []) {
            return 0;
        }

        // Single document provided
        if (! array_is_list($values)) {
            $values = [$values];
        }

        $this->applyBeforeQueryCallbacks();

        $options = $this->inheritConnectionOptions();

        $updateColumns = $fixedUpdates = [];
        foreach ((array) $update as $column => $value) {
            if (is_int($column)) {
                $updateColumns[$value] = true;
                continue;
            }

            if ($this->grammar->isExpression($value)) {
                throw new InvalidArgumentException('Upsert update values cannot be query expressions.');
            }

            $fixedUpdates[$column] = $value;
        }

        $hasFixedUpdates = $fixedUpdates !== [];
        $uniqueBy = array_fill_keys($uniqueBy === '' ? [] : (array) $uniqueBy, true);
        $fixedUpdates = $this->grammar->prepareFieldsForUpsert($fixedUpdates, $uniqueBy + $updateColumns);
        $conflicts = array_intersect_key($updateColumns, $fixedUpdates);
        if ($conflicts !== []) {
            throw new InvalidArgumentException('Upsert columns cannot be both listed and assigned: ' . implode(', ', array_keys($conflicts)));
        }

        self::assertKeyIsNotOperator($fixedUpdates['_id'] ?? null);

        // Validate the entire batch before any sequential writes or bulk flushes.
        $rows = [];
        foreach ($values as $value) {
            // Preserve the original driver encoding for existing list-only upserts.
            if ($hasFixedUpdates) {
                $value = $this->grammar->prepareFieldsForUpsert($value);
            }

            $columns = $updateColumns;
            // Accept an Eloquent key exposed as id when the selector explicitly names _id.
            if (isset($uniqueBy['_id']) && ! isset($uniqueBy['id']) && ! array_key_exists('_id', $value) && array_key_exists('id', $value)) {
                $value['_id'] = $this->convertKey($value['id']);
                unset($value['id']);
                if (isset($columns['id'])) {
                    if (array_key_exists('_id', $fixedUpdates)) {
                        throw new InvalidArgumentException('Upsert columns cannot be both listed and assigned: _id');
                    }

                    $columns['_id'] = true;
                }
            }

            $missing = array_diff_key($uniqueBy, $value);
            if ($missing !== []) {
                throw new InvalidArgumentException('Missing upsert selector fields: ' . implode(', ', array_keys($missing)));
            }

            $selectorValues = array_intersect_key($value, $uniqueBy);
            self::assertKeyIsNotOperator($value['_id'] ?? null);
            $rows[] = [$value, $selectorValues, $columns];
        }

        $autoEncrypted = $hasFixedUpdates && $this->connection->isAutoEncryptionEnabled();
        $encoder = null;
        $bulk = [];
        $affected = 0;

        foreach ($rows as [$value, $selectorValues, $columns]) {
            $filter = self::literalUpsertFilter($selectorValues);
            if ($hasFixedUpdates) {
                $listedUpdates = array_intersect_key($value, $columns);
                $set = $fixedUpdates + $listedUpdates;

                if (! $autoEncrypted && self::canBatchKeyedUpsert($filter, $value, $set)) {
                    $value = self::encodeUpsertValues($value);
                    $fixed = self::encodeUpsertValues($fixedUpdates);
                    $filter = self::literalUpsertFilter(array_intersect_key($value, $selectorValues));
                    $listedUpdates = array_intersect_key($value, $columns);
                    $set = $fixed + $listedUpdates;

                    $encoder ??= new BuilderEncoder();
                    $operation = $encoder->encode(self::keyedUpsertPipeline($value, $listedUpdates, $fixed));
                    $statement = Document::fromPHP(['q' => (object) $filter, 'u' => $operation, 'multi' => false, 'upsert' => true]);
                    if (strlen((string) $statement) <= self::MAX_BSON_DOCUMENT_SIZE) {
                        // Reuse the measured BSON instead of invoking user serializers again.
                        $bulk[] = ['updateOne' => [$statement->get('q'), $statement->get('u'), ['upsert' => true]]];
                        continue;
                    }
                }

                $affected += $this->executeUpsertBulk($bulk, $options);
                $bulk = [];
                $affected += $autoEncrypted
                    ? $this->upsertWithAutoEncryption($filter, $value, $set, $options)
                    : $this->upsertWithFixedUpdates($filter, $value, $set, $options);
                continue;
            }

            $operation = [];
            foreach ($value as $key => $val) {
                if ($update === null || isset($columns[$key])) {
                    $operation['$set'][$key] = $val;
                } else {
                    $operation['$setOnInsert'][$key] = $val;
                }
            }

            $bulk[] = ['updateOne' => [$filter, $operation, ['upsert' => true]]];
        }

        return $affected + $this->executeUpsertBulk($bulk, $options);
    }

    private static function literalUpsertFilter(array $selectorValues): array
    {
        foreach ($selectorValues as &$value) {
            // On older servers, equality to null can also match BSON undefined.
            $value = $value === null ? ['$eq' => null, '$type' => 'null'] : ['$eq' => $value];
        }

        return $selectorValues;
    }

    private static function encodeUpsertValues(array $values): array
    {
        return Document::fromPHP((object) $values)->toPHP([
            'root' => 'array',
            'document' => 'bson',
            'array' => 'bson',
        ]);
    }

    private static function canBatchKeyedUpsert(array $filter, array $values, array $set): bool
    {
        if (array_key_exists('_id', $filter)) {
            return false;
        }

        foreach (array_keys($values + $set) as $field) {
            if (! is_string($field) || str_contains($field, '.') || str_starts_with($field, '$')) {
                return false;
            }
        }

        return true;
    }

    private static function keyedUpsertPipeline(array $values, array $listedUpdates, array $fixedUpdates): MongoPipeline
    {
        // Reference one copy of the incoming row from both branches, so a large
        // listed value does not exceed the BSON limit merely by being repeated.
        $projection = [];
        foreach (array_keys($listedUpdates) as $field) {
            $projection[$field] = '$$row.' . $field;
        }

        return new MongoPipeline(Stage::replaceWith(MongoExpression::let(
            ['row' => MongoExpression::literal((object) $values)],
            MongoExpression::cond(
                MongoExpression::eq(MongoExpression::type('$_id'), 'missing'),
                '$$row',
                MongoExpression::mergeObjects(
                    '$$ROOT',
                    (object) $projection,
                    MongoExpression::literal((object) $fixedUpdates),
                ),
            ),
        )));
    }

    private function executeUpsertBulk(array $bulk, array $options): int
    {
        if ($bulk === []) {
            return 0;
        }

        $result = $this->collection->bulkWrite($bulk, $options);

        return $result->getInsertedCount() + $result->getUpsertedCount() + $result->getModifiedCount();
    }

    /** Return null when no document matched; zero means a match required no change. */
    private function updateUpsertMatch(array $filter, array $set, array $options): ?int
    {
        $result = $this->collection->updateOne($filter, ['$set' => $set], $options);

        return $result->getMatchedCount() > 0 ? $result->getModifiedCount() : null;
    }

    private function upsertWithFixedUpdates(array $filter, array $values, array $set, array $options): int
    {
        do {
            $modified = $this->updateUpsertMatch($filter, $set, $options);
            if ($modified !== null) {
                return $modified;
            }

            $result = $this->collection->updateOne($filter, ['$setOnInsert' => (object) $values], $options + ['upsert' => true]);
        } while ($result->getUpsertedCount() === 0);

        return 1;
    }

    private function upsertWithAutoEncryption(array $filter, array $values, array $set, array $options): int
    {
        $modified = $this->updateUpsertMatch($filter, $set, $options);
        if ($modified !== null) {
            return $modified;
        }

        // Queryable Encryption does not support $setOnInsert on encrypted fields.
        $inTransaction = $this->connection->getSession()?->isInTransaction();
        try {
            return $this->collection->insertOne(self::expandUpsertPaths($values), $options)->getInsertedCount();
        } catch (BulkWriteException $e) {
            if ($e->getCode() !== self::DUPLICATE_KEY_ERROR || $inTransaction) {
                throw $e;
            }

            // A concurrent insert may now satisfy the filter. A conflict on a
            // different unique key must still surface as a duplicate-key error.
            return $this->updateUpsertMatch($filter, $set, $options) ?? throw $e;
        }
    }

    private static function expandUpsertPaths(array $values): stdClass
    {
        $document = new stdClass();
        foreach ($values as $path => $value) {
            $segments = explode('.', (string) $path);
            foreach ($segments as $segment) {
                if ($segment === '' || $segment === '$' || str_starts_with($segment, '$[')) {
                    throw new InvalidArgumentException(sprintf('Cannot insert a value at upsert path "%s".', $path));
                }
            }

            $field = array_pop($segments);
            $target = $document;
            $prefix = '';

            foreach ($segments as $segment) {
                $prefix .= $segment;
                if (array_key_exists($prefix, $values)) {
                    throw new InvalidArgumentException(sprintf('Conflicting upsert paths "%s" and "%s".', $prefix, $path));
                }

                // MongoDB creates a document for a missing path, even when the next key is numeric.
                $target->{$segment} ??= new stdClass();
                $target = $target->{$segment};
                $prefix .= '.';
            }

            $target->{$field} = $value;
        }

        return $document;
    }

    /** @inheritdoc */
    #[Override]
    public function increment($column, $amount = 1, array $extra = [], array $options = [])
    {
        $query = ['$inc' => [(string) $column => $amount]];

        if (! empty($extra)) {
            $query['$set'] = $extra;
        }

        // Protect
        $this->where(function ($query) use ($column) {
            $query->where($column, 'exists', false);

            $query->orWhereNotNull($column);
        });

        $options = $this->inheritConnectionOptions($options);

        return $this->performUpdate($query, $options);
    }

    /**
     * @param array $options
     *
     * @inheritdoc
     */
    #[Override]
    public function incrementEach(array $columns, array $extra = [], array $options = [])
    {
        // This update is a pipeline, so the server reads the extra values as
        // expressions. Reject the ones it would not store as given.
        foreach ($extra as $column => $value) {
            if (self::containsExpression($value)) {
                throw new InvalidArgumentException(sprintf(
                    'The value of the extra column "%s" cannot contain a MongoDB operator or a "$"-prefixed string.',
                    $column,
                ));
            }
        }

        $stage['$addFields'] = $extra;

        // Not using $inc for each column, because it would fail if one column is null.
        foreach ($columns as $column => $amount) {
            $stage['$addFields'][$column] = [
                '$add' => [$amount, ['$ifNull' => ['$' . $column, 0]]],
            ];
        }

        $options = $this->inheritConnectionOptions($options);

        return $this->performUpdate([$stage], $options);
    }

    /** @inheritdoc */
    #[Override]
    public function decrement($column, $amount = 1, array $extra = [], array $options = [])
    {
        return $this->increment($column, -1 * $amount, $extra, $options);
    }

    /** @inheritdoc */
    #[Override]
    public function decrementEach(array $columns, array $extra = [], array $options = [])
    {
        $decrement = [];

        foreach ($columns as $column => $amount) {
            $decrement[$column] = -1 * $amount;
        }

        return $this->incrementEach($decrement, $extra, $options);
    }

    /**
     * Multiply a column's value by a given amount.
     *
     * @param  string    $column
     * @param  float|int $amount
     *
     * @return int
     */
    public function multiply($column, $amount, array $extra = [], array $options = [])
    {
        $query = ['$mul' => [(string) $column => $amount]];

        if (! empty($extra)) {
            $query['$set'] = $extra;
        }

        // Protect
        $this->where(function ($query) use ($column) {
            $query->where($column, 'exists', true);

            $query->whereNotNull($column);
        });

        $options = $this->inheritConnectionOptions($options);

        return $this->performUpdate($query, $options);
    }

    /**
     * Divide a column's value by a given amount.
     *
     * @param  string    $column
     * @param  float|int $amount
     *
     * @return int
     */
    public function divide($column, $amount, array $extra = [], array $options = [])
    {
        return $this->multiply($column, 1 / $amount, $extra, $options);
    }

    /** @inheritdoc */
    #[Override]
    public function pluck($column, $key = null)
    {
        if ($this->distinct && ! $this->groups && ! $this->aggregate) {
            if ($key !== null) {
                throw new BadMethodCallException('Distinct queries do not support plucking with a key.');
            }

            return $this->pluckDistinct($column);
        }

        $results = $this->get($key === null ? [$column] : [$column, $key]);

        $p = Arr::pluck($results, $column, $key);

        return new Collection($p);
    }

    private function pluckDistinct($column): Collection
    {
        $selectedColumns = $this->columns;
        $this->columns = [$column];

        try {
            return $this->get();
        } finally {
            $this->columns = $selectedColumns;
        }
    }

    /** @inheritdoc */
    #[Override]
    public function delete($id = null)
    {
        // If an ID is passed to the method, we will set the where clause to check
        // the ID to allow developers to simply and quickly remove a single row
        // from their database without manually specifying the where clauses.
        if ($id !== null) {
            $this->where('_id', '=', $id);
        }

        $this->applyBeforeQueryCallbacks();

        $wheres = $this->compileWheres();
        $this->assertWritable();
        $wheres = $this->grammar->prepareFieldsForQuery($wheres);
        $options = $this->inheritConnectionOptions();

        /**
         * Ignore the limit if it is set to more than 1, as it is not supported by the deleteMany method.
         * Required for {@see DatabaseFailedJobProvider::prune()}
         */
        if ($this->limit === 1) {
            $result = $this->collection->deleteOne($wheres, $options);
        } else {
            $result = $this->collection->deleteMany($wheres, $options);
        }

        if ($result->isAcknowledged()) {
            return $result->getDeletedCount();
        }

        return 0;
    }

    /** @inheritdoc */
    #[Override]
    public function from($collection, $as = null)
    {
        if ($collection) {
            $this->collection = $this->connection->getCollection($collection);
        }

        return parent::from($collection);
    }

    public function truncate(): bool
    {
        $this->applyBeforeQueryCallbacks();

        $options = $this->inheritConnectionOptions();
        $result = $this->collection->deleteMany([], $options);

        return $result->isAcknowledged();
    }

    /**
     * Get an array with the values of a given column.
     *
     * @deprecated Use pluck instead.
     *
     * @param  string $column
     * @param  string $key
     *
     * @return Collection
     */
    public function lists($column, $key = null)
    {
        return $this->pluck($column, $key);
    }

    /**
     * @param (Closure(\MongoDB\Collection):T)|Expression|null $value
     *
     * @return ($value is Closure ? T : ($value is null ? \MongoDB\Collection : Expression))
     *
     * @template T
     */
    #[Override]
    public function raw($value = null)
    {
        // Execute the closure on the mongodb collection
        if ($value instanceof Closure) {
            return call_user_func($value, $this->collection);
        }

        // Create an expression for the given value
        if ($value !== null) {
            return new Expression($value);
        }

        // Quick access to the mongodb collection
        return $this->collection;
    }

    /**
     * Append one or more values to an array.
     *
     * @param  string|array $column
     * @param  mixed        $value
     * @param  bool         $unique
     *
     * @return int
     */
    public function push($column, $value = null, $unique = false)
    {
        // Use the addToSet operator in case we only want unique items.
        $operator = $unique ? '$addToSet' : '$push';

        // Check if we are pushing multiple values.
        $batch = is_array($value) && array_is_list($value);

        if (is_array($column)) {
            if ($value !== null) {
                throw new InvalidArgumentException(sprintf('2nd argument of %s() must be "null" when 1st argument is an array. Got "%s" instead.', __METHOD__, get_debug_type($value)));
            }

            $query = [$operator => $column];
        } elseif ($batch) {
            $query = [$operator => [(string) $column => ['$each' => $value]]];
        } else {
            $query = [$operator => [(string) $column => $value]];
        }

        return $this->performUpdate($query);
    }

    /**
     * Remove one or more values from an array.
     *
     * @param  string|array $column
     * @param  mixed        $value
     *
     * @return int
     */
    public function pull($column, $value = null)
    {
        // Check if we passed an associative array.
        $batch = is_array($value) && array_is_list($value);

        // If we are pulling multiple values, we need to use $pullAll.
        $operator = $batch ? '$pullAll' : '$pull';

        if (is_array($column)) {
            $query = [$operator => $column];
        } else {
            $query = [$operator => [$column => $value]];
        }

        return $this->performUpdate($query);
    }

    /**
     * Remove one or more fields.
     *
     * @param  string|string[] $columns
     *
     * @return int
     */
    public function drop($columns)
    {
        if (! is_array($columns)) {
            $columns = [$columns];
        }

        $fields = [];

        foreach ($columns as $column) {
            $fields[$column] = 1;
        }

        $query = ['$unset' => $fields];

        return $this->performUpdate($query);
    }

    /**
     * @return static
     *
     * @inheritdoc
     */
    #[Override]
    public function newQuery()
    {
        return new static($this->connection, $this->grammar, $this->processor);
    }

    #[Override]
    public function runPaginationCountQuery($columns = ['*'])
    {
        if ($this->distinct) {
            throw new BadMethodCallException('Distinct queries cannot be used for pagination. Use GroupBy instead');
        }

        if ($this->groups || $this->havings) {
            $without = $this->unions ? ['orders', 'limit', 'offset'] : ['columns', 'orders', 'limit', 'offset'];

            $mql = $this->cloneWithout($without)
                ->cloneWithoutBindings($this->unions ? ['order'] : ['select', 'order'])
                ->toMql();

            // Adds the $count stage to the pipeline
            $mql['aggregate'][0][] = ['$count' => 'aggregate'];

            return $this->collection->aggregate($mql['aggregate'][0], $mql['aggregate'][1])->toArray();
        }

        return parent::runPaginationCountQuery($columns);
    }

    /**
     * Perform an update query.
     *
     * @return int
     */
    protected function performUpdate(array $update, array $options = [])
    {
        $this->applyBeforeQueryCallbacks();

        $update = $this->grammar->prepareFieldsForQuery($update);

        $options = $this->inheritConnectionOptions($options);

        $wheres = $this->compileWheres();
        $this->assertWritable();
        $wheres = $this->grammar->prepareFieldsForQuery($wheres);
        // Queryable Encryption forbids multi-document updates, so encrypted
        // collections must use single-document updates. Unmapped collections
        // keep the multi-document behavior. The encrypted fields map is keyed
        // by the logical collection name, without the table prefix.
        $result = $this->connection->encryption()->isAutoEncryptionEnabled($this->from)
            ? $this->collection->updateOne($wheres, $update, $options)
            : $this->collection->updateMany($wheres, $update, $options);
        if ($result->isAcknowledged()) {
            return $result->getModifiedCount() ?: $result->getUpsertedCount();
        }

        return 0;
    }

    /**
     * Convert a key to ObjectID if needed.
     *
     * @param  mixed $id
     *
     * @return mixed
     */
    public function convertKey($id)
    {
        self::assertKeyIsNotOperator($id);

        return $this->castKey($id);
    }

    /** Convert a key to its native BSON type without the primary-key operator check. */
    private function castKey($id)
    {
        if (is_string($id) && strlen($id) === 24 && ctype_xdigit($id)) {
            return new ObjectID($id);
        }

        if (is_string($id) && strlen($id) === 16 && preg_match('~[^\x20-\x7E\t\r\n]~', $id) > 0) {
            return new Binary($id, Binary::TYPE_UUID);
        }

        return $id;
    }

    /**
     * A plain array without "$"-prefixed keys is allowed, so composite _id values keep working.
     *
     * @internal
     *
     * @throws InvalidArgumentException when the value contains a MongoDB operator.
     */
    public static function assertKeyIsNotOperator(mixed $value): void
    {
        $operator = self::firstOperatorKey($value);

        if ($operator === null) {
            return;
        }

        throw new InvalidArgumentException(sprintf(
            'The value used as a document id or relation key cannot contain the MongoDB operator "%s".',
            $operator,
        ));
    }

    /**
     * Add a basic where clause to the query.
     *
     * If 1 argument, the signature is: where(array|Closure $where)
     * If 2 arguments, the signature is: where(string $column, mixed $value)
     * If 3 arguments, the signature is: where(string $colum, string $operator, mixed $value)
     *
     * With 1 or 2 arguments, an array value is read as a MongoDB operator document,
     * so never pass unvalidated input there, it is open to MQL injection.
     *
     * @param  Closure|string|array $column
     * @param  mixed                $operator
     * @param  mixed                $value
     * @param  string               $boolean
     *
     * @return $this
     */
    #[Override]
    public function where($column, $operator = null, $value = null, $boolean = 'and')
    {
        $params = func_get_args();

        // Remove the leading $ from operators.
        if (func_num_args() >= 3) {
            $operator = &$params[1];

            if (is_string($operator) && str_starts_with($operator, '$')) {
                $operator = substr($operator, 1);
            }

            if ($operator === self::UNSAFE_FIELD_QUERY) {
                $operator = '=';
            } elseif ($operator === '=' && self::firstOperatorKey($params[2]) !== null) {
                $this->throwIfIdLikeOperatorValue($params[0], $params[2]);

                $params[2] = ['$eq' => $params[2]];
            }
        }

        if (func_num_args() === 1 && ! is_array($column) && ! is_callable($column)) {
            throw new ArgumentCountError(sprintf('Too few arguments to function %s(%s), 1 passed and at least 2 expected when the 1st is not an array or a callable', __METHOD__, var_export($column, true)));
        }

        if (is_float($column) || is_bool($column) || $column === null) {
            throw new InvalidArgumentException(sprintf('First argument of %s must be a field path as "string". Got "%s"', __METHOD__, get_debug_type($column)));
        }

        return parent::where(...$params);
    }

    /** Array-of-wheres calls are marked so their generated "=" keeps building an operator document. */
    #[Override]
    protected function addArrayOfWheres($column, $boolean, $method = 'where')
    {
        return $this->whereNested(function ($query) use ($column, $method, $boolean) {
            foreach ($column as $key => $value) {
                if (is_numeric($key) && is_array($value)) {
                    $query->{$method}(...array_values($value), boolean: $boolean);
                } else {
                    $query->{$method}($key, self::UNSAFE_FIELD_QUERY, $value, $boolean);
                }
            }
        }, $boolean);
    }

    /** Whether the column resolves to the document id after grammar aliasing. */
    private function isIdLikeField(string $column): bool
    {
        $key = array_key_first($this->grammar->prepareFieldsForQuery([$column => null]));

        return $key === '_id' || str_ends_with($key, '._id');
    }

    private function throwIfIdLikeOperatorValue(mixed $column, mixed $value): void
    {
        if (is_string($column) && $this->isIdLikeField($column)) {
            self::assertKeyIsNotOperator($value);
        }
    }

    /** @internal */
    public static function hasOperatorKey(mixed $value): bool
    {
        return self::firstOperatorKey($value) !== null;
    }

    /** First "$"-prefixed key in the value, depth-first, or null when the value holds no operator. */
    private static function firstOperatorKey(mixed $value): ?string
    {
        foreach (self::entries($value) as $key => $item) {
            if (is_string($key) && str_starts_with($key, '$')) {
                return $key;
            }

            $operator = self::firstOperatorKey($item);
            if ($operator !== null) {
                return $operator;
            }
        }

        return null;
    }

    /**
     * Compile the where array.
     *
     * @return array
     */
    protected function compileWheres(): array
    {
        // The wheres to compile.
        $wheres = $this->wheres ?: [];

        // We will add all compiled wheres to this array.
        $compiled = [];

        foreach ($wheres as $i => &$where) {
            // Make sure the operator is in lowercase.
            if (isset($where['operator'])) {
                $where['operator'] = strtolower($where['operator']);

                // Convert aliased operators
                if (isset($this->conversion[$where['operator']])) {
                    $where['operator'] = $this->conversion[$where['operator']];
                }
            }

            // Convert column name to string to use as array key
            if (isset($where['column'])) {
                $where['column'] = (string) $where['column'];

                // Compatibility with Eloquent queries that use "id" instead of MongoDB's _id.
                // Delegates to Grammar::prepareFieldsForQuery so the aliasing is overridable.
                $where['column'] = (string) array_key_first(
                    $this->grammar->prepareFieldsForQuery([$where['column'] => null]),
                );

                // Convert id's. The primary key rejects operator arrays; embedded ids keep operator queries.
                if ($where['column'] === '_id' || str_ends_with($where['column'], '._id')) {
                    $convert = $where['column'] === '_id' ? $this->convertKey(...) : $this->castKey(...);

                    if (isset($where['values'])) {
                        $where['values'] = array_map($convert, $where['values']);
                    } elseif (isset($where['value'])) {
                        $where['value'] = $convert($where['value']);
                    }
                }
            }

            // Convert CarbonPeriod to DateTime interval.
            if (isset($where['values']) && $where['values'] instanceof CarbonPeriod) {
                $where['values'] = [
                    $where['values']->getStartDate(),
                    $where['values']->getEndDate(),
                ];
            }

            // In a sequence of "where" clauses, the logical operator of the
            // first "where" is determined by the 2nd "where".
            // $where['boolean'] = "and", "or", "and not" or "or not"
            if (
                $i === 0 && count($wheres) > 1
                && str_starts_with($where['boolean'], 'and')
                && str_starts_with($wheres[$i + 1]['boolean'], 'or')
            ) {
                $where['boolean'] = 'or' . (str_ends_with($where['boolean'], 'not') ? ' not' : '');
            }

            // We use different methods to compile different wheres.
            $method = 'compileWhere' . $where['type'];
            $result = $this->{$method}($where);

            // Negate the expression
            if (str_ends_with($where['boolean'], 'not')) {
                $result = ['$nor' => [$result]];
            }

            // Wrap the where with an $or operator.
            if (str_starts_with($where['boolean'], 'or')) {
                $result = ['$or' => [$result]];
                // phpcs:ignore Squiz.ControlStructures.ControlSignature.SpaceAfterCloseBrace
            }

            // If there are multiple wheres, we will wrap it with $and. This is needed
            // to make nested wheres work.
            elseif (count($wheres) > 1) {
                $result = ['$and' => [$result]];
            }

            // Merge the compiled where with the others.
            // array_merge_recursive can't be used here because it converts int keys to sequential int.
            foreach ($result as $key => $value) {
                if (in_array($key, ['$and', '$or', '$nor'])) {
                    $compiled[$key] = array_merge($compiled[$key] ?? [], $value);
                } else {
                    $compiled[$key] = $value;
                }
            }
        }

        return $compiled;
    }

    protected function compileWhereBasic(array $where): array
    {
        $column = $where['column'];
        $operator = $where['operator'];
        $value = $where['value'];

        // Replace like or not like with a Regex instance.
        if (in_array($operator, ['like', 'not like'])) {
            $regex = $this->likePatternToRegex($value);
            $flags = $where['caseSensitive'] ?? false ? '' : 'i';
            $value = new Regex('^' . $regex . '$', $flags);

            // For inverse like operations, we can just use the $not operator with the Regex
            $operator = $operator === 'like' ? '=' : 'not';
            // phpcs:ignore Squiz.ControlStructures.ControlSignature.SpaceAfterCloseBrace
        }

        // Manipulate regex operations.
        elseif (in_array($operator, ['regex', 'not regex'])) {
            // Automatically convert regular expression strings to Regex objects.
            if (is_string($value)) {
                // Detect the delimiter and validate the preg pattern
                $delimiter = substr($value, 0, 1);
                if (! in_array($delimiter, self::REGEX_DELIMITERS)) {
                    throw new LogicException(sprintf('Missing expected starting delimiter in regular expression "%s", supported delimiters are: %s', $value, implode(' ', self::REGEX_DELIMITERS)));
                }

                $e = explode($delimiter, $value);
                // We don't try to detect if the last delimiter is escaped. This would be an invalid regex.
                if (count($e) < 3) {
                    throw new LogicException(sprintf('Missing expected ending delimiter "%s" in regular expression "%s"', $delimiter, $value));
                }

                // Flags are after the last delimiter
                $flags = end($e);
                // Extract the regex string between the delimiters
                $regstr = substr($value, 1, -1 - strlen($flags));
                $value = new Regex($regstr, $flags);
            }

            // For inverse regex operations, we can just use the $not operator with the Regex
            $operator = $operator === 'regex' ? '=' : 'not';
        }

        if (! isset($operator) || $operator === '=' || $operator === 'eq') {
            $query = [$column => $value];
        } else {
            $query = [$column => ['$' . $operator => $value]];
        }

        return $query;
    }

    protected function compileWhereNested(array $where): mixed
    {
        return $where['query']->compileWheres();
    }

    protected function compileWhereIn(array $where): array
    {
        return [$where['column'] => ['$in' => array_values($where['values'])]];
    }

    protected function compileWhereNotIn(array $where): array
    {
        return [$where['column'] => ['$nin' => array_values($where['values'])]];
    }

    /**
     * Backslash is the escape character, as in MySQL: \\ is a literal backslash,
     * \% and \_ are literal wildcard characters, and a backslash before any
     * other character is a literal backslash. A wildcard is unescaped when it
     * follows an even number of backslashes.
     */
    private function likePatternToRegex(string $pattern): string
    {
        return (string) preg_replace_callback(
            '/\\\\([\\\\%_])|(%+)|(_)|([^\\\\%_]+|\\\\)/s',
            static fn (array $token): string => match (true) {
                ($token[1] ?? null) !== null => preg_quote($token[1]),
                ($token[2] ?? null) !== null => '.*',
                ($token[3] ?? null) !== null => '.',
                default => preg_quote($token[4]),
            },
            $pattern,
            -1,
            $count,
            PREG_UNMATCHED_AS_NULL,
        );
    }

    protected function compileWhereLike(array $where): array
    {
        $where['operator'] = $where['not'] ? 'not like' : 'like';

        return $this->compileWhereBasic($where);
    }

    protected function compileWhereNull(array $where): array
    {
        $where['operator'] = '=';
        $where['value'] = null;

        return $this->compileWhereBasic($where);
    }

    protected function compileWhereNotNull(array $where): array
    {
        $where['operator'] = 'ne';
        $where['value'] = null;

        return $this->compileWhereBasic($where);
    }

    protected function compileWhereBetween(array $where): array
    {
        $column = $where['column'];
        $not = $where['not'];
        $values = $where['values'];

        if ($not) {
            return [
                '$or' => [
                    [
                        $column => [
                            '$lte' => $values[0],
                        ],
                    ],
                    [
                        $column => [
                            '$gte' => $values[1],
                        ],
                    ],
                ],
            ];
        }

        return [
            $column => [
                '$gte' => $values[0],
                '$lte' => $values[1],
            ],
        ];
    }

    protected function compileWhereDate(array $where): array
    {
        $startOfDay = new UTCDateTime(Carbon::parse($where['value'])->startOfDay());
        $endOfDay = new UTCDateTime(Carbon::parse($where['value'])->endOfDay());

        return match ($where['operator']) {
            'eq', '=' => [
                $where['column'] => [
                    '$gte' => $startOfDay,
                    '$lte' => $endOfDay,
                ],
            ],
            'ne' => [
                $where['column'] => [
                    '$not' => [
                        '$gte' => $startOfDay,
                        '$lte' => $endOfDay,
                    ],
                ],
            ],
            'lt', 'gte' => [
                $where['column'] => ['$' . $where['operator'] => $startOfDay],
            ],
            'gt', 'lte' => [
                $where['column'] => ['$' . $where['operator'] => $endOfDay],
            ],
            default => throw $this->unsupportedDateOperator($where),
        };
    }

    protected function compileWhereMonth(array $where): array
    {
        return [
            '$expr' => [
                $this->compileDateOperator($where) => [
                    [
                        '$month' => '$' . $where['column'],
                    ],
                    (int) $where['value'],
                ],
            ],
        ];
    }

    protected function compileWhereDay(array $where): array
    {
        return [
            '$expr' => [
                $this->compileDateOperator($where) => [
                    [
                        '$dayOfMonth' => '$' . $where['column'],
                    ],
                    (int) $where['value'],
                ],
            ],
        ];
    }

    protected function compileWhereYear(array $where): array
    {
        return [
            '$expr' => [
                $this->compileDateOperator($where) => [
                    [
                        '$year' => '$' . $where['column'],
                    ],
                    (int) $where['value'],
                ],
            ],
        ];
    }

    protected function compileWhereTime(array $where): array
    {
        if (! is_string($where['value']) || ! preg_match('/^(?:[01][0-9]|2[0-3])(:[0-5][0-9](:[0-5][0-9])?)?$/', $where['value'], $matches)) {
            throw new InvalidArgumentException(sprintf('Invalid time format, expected HH:MM:SS, HH:MM or HH, got "%s"', is_string($where['value']) ? $where['value'] : get_debug_type($where['value'])));
        }

        $format = match (count($matches)) {
            1 => '%H',
            2 => '%H:%M',
            3 => '%H:%M:%S',
        };

        return [
            '$expr' => [
                $this->compileDateOperator($where) => [
                    [
                        '$dateToString' => ['date' => '$' . $where['column'], 'format' => $format],
                    ],
                    $where['value'],
                ],
            ],
        ];
    }

    /**
     * The aggregation comparison operator for a date-based where, e.g. "$eq".
     *
     * Without this, an operator Laravel allows but MongoDB has no equivalent for, such as "like",
     * would be concatenated into an operator that does not exist, and the server would reject the
     * whole query.
     */
    private function compileDateOperator(array $where): string
    {
        return match ($where['operator']) {
            'eq', 'ne', 'lt', 'lte', 'gt', 'gte' => '$' . $where['operator'],
            default => throw $this->unsupportedDateOperator($where),
        };
    }

    private function unsupportedDateOperator(array $where): InvalidArgumentException
    {
        return new InvalidArgumentException(sprintf(
            'Unsupported operator "%s" for where%s(), supported operators are: =, !=, <, <=, >, >=',
            $where['operator'],
            $where['type'],
        ));
    }

    protected function compileWhereRaw(array $where): mixed
    {
        return $where['sql'];
    }

    protected function compileWhereSub(array $where): mixed
    {
        $query = $where['query'];

        if ($query instanceof self) {
            $query->assertCarriesNoStage();
        }

        $where['value'] = $query->compileWheres();

        return $this->compileWhereBasic($where);
    }

    /**
     * Set custom options for the query.
     *
     * @return $this
     */
    public function options(array $options)
    {
        $this->options = $options;

        return $this;
    }

    /**
     * Set the read preference for the query
     *
     * @see https://www.php.net/manual/en/class.mongodb-driver-readpreference.php
     *
     * @param  string $mode
     * @param  array  $tagSets
     * @param  array  $options
     *
     * @return $this
     */
    public function readPreference(string $mode, ?array $tagSets = null, ?array $options = null): static
    {
        $this->readPreference = new ReadPreference($mode, $tagSets, $options);

        return $this;
    }

    /**
     * Performs a full-text search of the field or fields in an Atlas collection.
     * NOTE: $search is only available for MongoDB Atlas clusters, and is not available for self-managed deployments.
     *
     * @see https://www.mongodb.com/docs/atlas/atlas-search/aggregation-stages/search/
     *
     * @return Collection<object|array>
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
        // Forward named arguments to the search stage, skip null values
        $args = array_filter([
            'operator' => $operator,
            'index' => $index,
            'highlight' => $highlight,
            'concurrent' => $concurrent,
            'count' => $count,
            'searchAfter' => $searchAfter,
            'searchBefore' => $searchBefore,
            'scoreDetails' => $scoreDetails,
            'sort' => $sort,
            'returnStoredSource' => $returnStoredSource,
            'tracking' => $tracking,
        ], fn ($arg) => $arg !== null);

        return $this->aggregate()->search(...$args)->get();
    }

    /**
     * Performs a semantic search on data in your Atlas Vector Search index.
     * NOTE: $vectorSearch is only available for MongoDB Atlas clusters, and is not available for self-managed deployments.
     *
     * @see https://www.mongodb.com/docs/atlas/atlas-vector-search/vector-search-stage/
     *
     * @return Collection<object|array>
     */
    public function vectorSearch(
        string $index,
        string $path,
        array|null $queryVector = null,
        int $limit = 10,
        bool $exact = false,
        QueryInterface|array|null $filter = null,
        int|null $numCandidates = null,
        string|null $query = null,
        string|null $model = null,
    ): Collection {
        if (($query !== null || $model !== null) && ! self::vectorSearchSupportsAutoEmbedding()) {
            throw new BadMethodCallException('The "query" and "model" parameters of vectorSearch() require mongodb/mongodb 2.4+.');
        }

        // Forward named arguments to the vectorSearch stage, skip null values
        $args = array_filter([
            'index' => $index,
            'limit' => $limit,
            'path' => $path,
            'model' => $model,
            'exact' => $exact,
            'filter' => $filter,
            'numCandidates' => $numCandidates,
            'queryVector' => $queryVector,
            'query' => $query,
        ], fn ($arg) => $arg !== null);

        return $this->aggregate()
            ->vectorSearch(...$args)
            ->addFields(vectorSearchScore: ['$meta' => 'vectorSearchScore'])
            ->get();
    }

    /**
     * Performs an autocomplete search of the field using an Atlas Search index.
     * NOTE: $search is only available for MongoDB Atlas clusters, and is not available for self-managed deployments.
     * You must create an Atlas Search index with an autocomplete configuration before you can use this stage.
     *
     * @see https://www.mongodb.com/docs/atlas/atlas-search/autocomplete/
     *
     * @return Collection<string>
     */
    public function autocomplete(string $path, string $query, bool|array $fuzzy = false, string $tokenOrder = 'any'): Collection
    {
        $args = ['path' => $path, 'query' => $query, 'tokenOrder' => $tokenOrder];
        if ($fuzzy === true) {
            $args['fuzzy'] = ['maxEdits' => 2];
        } elseif ($fuzzy !== false) {
            $args['fuzzy'] = $fuzzy;
        }

        return $this->aggregate()->search(
            Search::autocomplete(...$args),
        )->get()->pluck($path);
    }

    /**
     * Check whether the installed mongodb/mongodb library supports the
     * "query" and "model" auto-embedding parameters of vectorSearch(),
     * added in mongodb/mongodb 2.4.
     */
    private static function vectorSearchSupportsAutoEmbedding(): bool
    {
        static $supported;

        if ($supported === null) {
            $supported = false;
            foreach ((new ReflectionMethod(FluentFactoryTrait::class, 'vectorSearch'))->getParameters() as $param) {
                if ($param->getName() === 'query') {
                    $supported = true;
                    break;
                }
            }
        }

        return $supported;
    }

    /**
     * Apply the connection's session to options if it's not already specified.
     *
     * Every command goes through this method, so the connection also checks here
     * that the query events are reported.
     */
    private function inheritConnectionOptions(array $options = []): array
    {
        $this->connection->syncCommandSubscriber();

        $queryTimeout = $this->timeout ? (int) ($this->timeout * 1000) : $this->connection->getConfig('options.maxTimeMS');

        if ($queryTimeout !== null) {
            $options['maxTimeMS'] ??= (int) $queryTimeout;
        }

        if (! isset($options['session'])) {
            $session = $this->connection->getSession();
            if ($session) {
                $options['session'] = $session;
            }
        }

        if (! isset($options['readPreference']) && isset($this->readPreference)) {
            $options['readPreference'] = $this->readPreference;
        }

        return $options;
    }

    /** Whether the server reads the value as an expression in a pipeline update instead of storing it. */
    private static function containsExpression(mixed $value): bool
    {
        if (self::firstOperatorKey($value) !== null) {
            return true;
        }

        if (is_string($value)) {
            return str_starts_with($value, '$');
        }

        foreach (self::entries($value) as $item) {
            if (self::containsExpression($item)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<array-key, mixed> */
    private static function entries(mixed $value): array
    {
        return match (true) {
            is_array($value) => $value,
            $value instanceof Document, $value instanceof PackedArray => iterator_to_array($value),
            $value instanceof Serializable => self::entries($value->bsonSerialize()),
            $value instanceof Type => [],
            is_object($value) => get_object_vars($value),
            default => [],
        };
    }

    /** @inheritdoc */
    #[Override]
    public function __call($method, $parameters)
    {
        if ($method === 'unset') {
            return $this->drop(...$parameters);
        }

        return parent::__call($method, $parameters);
    }

    /** @internal This method is not supported by MongoDB. */
    #[Override]
    public function toSql()
    {
        throw new BadMethodCallException('This method is not supported by MongoDB. Try "toMql()" instead.');
    }

    /** @internal This method is not supported by MongoDB. */
    #[Override]
    public function toRawSql()
    {
        throw new BadMethodCallException('This method is not supported by MongoDB. Try "toMql()" instead.');
    }

    /** @internal This method is not supported by MongoDB. */
    #[Override]
    public function whereColumn($first, $operator = null, $second = null, $boolean = 'and')
    {
        throw new BadMethodCallException('This method is not supported by MongoDB');
    }

    /** @internal This method is not supported by MongoDB. */
    #[Override]
    public function whereFullText($columns, $value, array $options = [], $boolean = 'and')
    {
        throw new BadMethodCallException('This method is not supported by MongoDB');
    }

    /** @internal This method is not supported by MongoDB. */
    #[Override]
    public function groupByRaw($sql, array $bindings = [])
    {
        throw new BadMethodCallException('This method is not supported by MongoDB');
    }

    /** @internal This method is not supported by MongoDB. */
    #[Override]
    public function orderByRaw($sql, $bindings = [])
    {
        throw new BadMethodCallException('This method is not supported by MongoDB');
    }

    /** @internal This method is not supported by MongoDB. */
    #[Override]
    public function unionAll($query)
    {
        throw new BadMethodCallException('This method is not supported by MongoDB');
    }

    /** @internal This method is not supported by MongoDB. */
    #[Override]
    public function union($query, $all = false)
    {
        throw new BadMethodCallException('This method is not supported by MongoDB');
    }

    /** @internal This method is not supported by MongoDB. */
    #[Override]
    public function having($column, $operator = null, $value = null, $boolean = 'and')
    {
        throw new BadMethodCallException('This method is not supported by MongoDB');
    }

    /** @internal This method is not supported by MongoDB. */
    #[Override]
    public function havingRaw($sql, array $bindings = [], $boolean = 'and')
    {
        throw new BadMethodCallException('This method is not supported by MongoDB');
    }

    /** @internal This method is not supported by MongoDB. */
    #[Override]
    public function havingBetween($column, iterable $values, $boolean = 'and', $not = false)
    {
        throw new BadMethodCallException('This method is not supported by MongoDB');
    }

    /** @internal This method is not supported by MongoDB. */
    #[Override]
    public function whereIntegerInRaw($column, $values, $boolean = 'and', $not = false)
    {
        throw new BadMethodCallException('This method is not supported by MongoDB');
    }

    /** @internal This method is not supported by MongoDB. */
    #[Override]
    public function orWhereIntegerInRaw($column, $values)
    {
        throw new BadMethodCallException('This method is not supported by MongoDB');
    }

    /** @internal This method is not supported by MongoDB. */
    #[Override]
    public function whereIntegerNotInRaw($column, $values, $boolean = 'and')
    {
        throw new BadMethodCallException('This method is not supported by MongoDB');
    }

    /** @internal This method is not supported by MongoDB. */
    #[Override]
    public function orWhereIntegerNotInRaw($column, $values, $boolean = 'and')
    {
        throw new BadMethodCallException('This method is not supported by MongoDB');
    }

    /**
     * Base method from Laravel >= 13.0
     * ToDo: mark as `#[Override]` when we drop support for Laravel < 13.0
     *
     * @internal This method is not supported by MongoDB. Use vectorSearch() instead.
     */
    public function whereVectorSimilarTo($column, $vector, $minSimilarity = 0.6, $order = true)
    {
        throw new BadMethodCallException('This method is not supported by MongoDB. Use vectorSearch() instead.');
    }

    /**
     * Base method from Laravel >= 13.0
     * ToDo: mark as `#[Override]` when we drop support for Laravel < 13.0
     *
     * @internal This method is not supported by MongoDB. Use vectorSearch() with the $filter parameter instead.
     */
    public function whereVectorDistanceLessThan($column, $vector, $maxDistance, $boolean = 'and')
    {
        throw new BadMethodCallException('This method is not supported by MongoDB. Use vectorSearch() with the $filter parameter instead.');
    }

    /**
     * Base method from Laravel >= 13.0
     * ToDo: mark as `#[Override]` when we drop support for Laravel < 13.0
     *
     * @internal This method is not supported by MongoDB. Use vectorSearch() with the $filter parameter instead.
     */
    public function orWhereVectorDistanceLessThan($column, $vector, $maxDistance)
    {
        throw new BadMethodCallException('This method is not supported by MongoDB. Use vectorSearch() with the $filter parameter instead.');
    }

    /**
     * Base method from Laravel >= 13.0
     * ToDo: mark as `#[Override]` when we drop support for Laravel < 13.0
     *
     * @internal This method is not supported by MongoDB. Use vectorSearch() instead, which returns vectorSearchScore in the result.
     */
    public function selectVectorDistance($column, $vector, $as = null)
    {
        throw new BadMethodCallException('This method is not supported by MongoDB. Use vectorSearch() instead, which returns vectorSearchScore in the result.');
    }

    /**
     * Base method from Laravel >= 13.0
     * ToDo: mark as `#[Override]` when we drop support for Laravel < 13.0
     *
     * @internal This method is not supported by MongoDB. Use vectorSearch() instead, which returns results ordered by vector score.
     */
    public function orderByVectorDistance($column, $vector = [])
    {
        throw new BadMethodCallException('This method is not supported by MongoDB. Use vectorSearch() instead, which returns results ordered by vector score.');
    }
}
