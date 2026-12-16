# Query Builder

## Unsupported helpers and replacements

| Standard Eloquent | Status | MongoDB replacement |
|---|---|---|
| `toSql()` / `toRawSql()` | unsupported | `->dump()` / `->dd()` / `->toMql()` |
| `groupByRaw()` / `orderByRaw()` / `havingRaw()` | unsupported | aggregation `$group` / `$sort` |
| `whereFulltext()` | unsupported | Atlas Search `$search` stage |
| `union()` | unsupported | aggregation `$unionWith` |
| `whereColumn()` | unsupported | aggregation `$expr` + `$eq` |
| `inRandomOrder()` | unsupported | aggregation `$sample` |
| SQL `JOIN` | unsupported | aggregation `$lookup` |

## `distinct()` returns a Collection, not scalars

**Common mistake:** `Movie::distinct('genre')->get()` returns a Collection of model objects, **not** an array of scalar strings. Always use `->distinct()->pluck('field')` to get scalar values.

```php
// WRONG — returns Collection of model objects, NOT ['Action', 'Comedy', 'Drama']
$genres = Movie::distinct('genre')->get();

// CORRECT — returns a flat Collection of scalar strings
$genres = Movie::distinct()->pluck('genre');

// CORRECT — explicit aggregation when you need sorting or more control
$genres = Movie::raw(fn ($c) => $c->aggregate([
    ['$group' => ['_id' => '$genre']],
    ['$sort'  => ['_id' => 1]],
]))->pluck('_id');
```

Do **not** use `Movie::raw(fn ($c) => $c->distinct('field'))` via Eloquent if you expect a Collection — use `->distinct()->pluck()` instead.

## Upserts

Use stored field names for `upsert()` in both the query builder and Eloquent. `id` selects a
literal `id` field; use `_id` to match the MongoDB primary key. Every row must provide all selector fields.
A literal `id` selector can match a BSON document, including a DBRef.
For an `_id` selector, a row may supply the model's `id` value if `_id` is absent. Supply `_id` explicitly
to preserve its BSON type, such as a string of 24 hexadecimal characters. Also supply `_id` explicitly
for models that generate `_id` values (for example, an `_id` primary key with `HasUuids`), because
Laravel can populate `_id` before the query builder sees the `id` alias.
Supply dotted selectors as dotted row keys. When matching a whole embedded document, use its stored
BSON field names and order (for example, read it through the raw collection).
Use dots for nested paths in row keys, selectors, and listed update columns; `->` in those names is literal.
Keyed update assignments also accept `->` for nested paths.

Use `MongoDB\BSON\UTCDateTime` for BSON date selectors in either form. For compatibility, list-only
upserts still pass PHP `DateTimeInterface` values to the driver as-is, which can encode them as empty
documents. Keyed upserts convert them to BSON dates. Before switching an existing selector from that
legacy encoding to a BSON date, backfill the stored key from the original date source.

When an update can change a shard key and move a document between shards, pass one row per call.
MongoDB requires a single-operation write for a cross-shard move.

## Relation aggregates

`withCount()`, `withExists()`, `withSum()`, `withAvg()`, `withMin()` and `withMax()` are supported, as well as
`loadCount()`, `loadExists()` and `loadAggregate()`. They set the aggregated value as an attribute on the
parent models, exactly like the base Eloquent builder.

```php
$posts = Post::withCount('comments')
    ->withExists('author')
    ->withMax('comments as top_score', 'score')
    ->get();

$posts[0]->comments_count;   // int, 0 when there is no related document
$posts[0]->author_exists;    // bool
$posts[0]->top_score;        // null when there is no related document

// Constrained aggregate
Post::withCount(['comments' => fn ($query) => $query->where('approved', true)])->get();
```

Supported relations: `hasOne`, `hasMany`, `morphOne`, `morphMany`, `belongsTo`, `belongsToMany`, `morphToMany`,
`morphedByMany`, `hasOneThrough`, `hasManyThrough`, `embedsOne` and `embedsMany`.

Anything else throws a `LogicException` rather than returning a wrong value: `morphTo`, and hybrid relations
where the related model is not stored in MongoDB.

Limitations:

- `orderBy()` on an aggregate alias throws, because the value does not exist server side. Sort the resulting
  collection with `sortBy()` instead. Filament sorts tables by an aggregate through internal hooks, see
  `references/filament.md`.
- `cursor()` and `lazy()` do not eager load, so the aliases are absent on those paths.
- On an embedded relation, the closure of an aggregate filters the documents with `where()` and needs MongoDB 6.0 or later. `orderBy()` is ignored, and `limit()`, `offset()` and `distinct()` throw. Eager loading with `with()` also applies `orderBy()` and `limit()` to the documents of each parent.
- Use a `$lookup` pipeline instead when you need to filter, sort or paginate on the aggregated value:

```php
$posts = Post::raw(fn ($c) => $c->aggregate([
    ['$lookup' => [
        'from'         => 'comments',
        'localField'   => '_id',
        'foreignField' => 'post_id',
        'as'           => 'comments',
    ]],
    ['$addFields' => ['comments_count' => ['$size' => '$comments']]],
    ['$project'   => ['comments' => 0]],
    ['$sort'      => ['comments_count' => -1]],
]));
```

## Inspecting the generated query

```php
// WRONG — toSql() does not exist
$sql = User::where('active', true)->toSql();

// CORRECT
User::query()->where('active', true)->dump();
dd(User::query()->where('active', true)->toMql());
```

## Random sampling

```php
// WRONG
$movies = Movie::inRandomOrder()->take(5)->get();

// CORRECT
$movies = Movie::raw(fn ($c) => $c->aggregate([
    ['$sample' => ['size' => 5]],
]));
```

## `whereColumn` replacement

```php
// WRONG
User::whereColumn('created_at', 'updated_at')->get();

// CORRECT
User::whereRaw(['$expr' => ['$eq' => ['$created_at', '$updated_at']]])->get();
```

## MongoDB-specific operators

```php
Post::where('tags', 'all', ['mongo', 'laravel'])->get();   // $all
Post::where('views', '>=', 100)->get();
Post::whereBetween('year', [2000, 2010])->get();
Post::where('metadata.draft', true)->get();                // dotted path into sub-doc
```

## `where()` and MongoDB operator documents

With 1 or 2 arguments, an array value is read as a MongoDB operator document.
Never pass unvalidated input there. The 3-argument form with `'='` compares the
value as a literal, and identifier columns (`_id`, `id`, `*._id`) reject operator
arrays instead.

```php
Post::where('status', ['$ne' => 'draft'])->get();             // operator document
Post::where('status', $request->input('status'))->get();      // DON'T DO THIS
Post::where('status', '=', $request->input('status'))->get(); // safe: literal match
```

## `incrementEach()` and `decrementEach()` reject expressions in `$extra`

The `$extra` columns are written by an aggregation pipeline, where a `$`-prefixed string is a field path or a variable and a `$`-prefixed key is an operator. Such values are rejected with an `InvalidArgumentException`.

```php
Post::whereKey($post->getKey())->incrementEach(['views' => 1], ['updated_by' => $request->user()->name]);
```

## Raw aggregation entry point

```php
$result = Post::raw(fn ($collection) => $collection->aggregate([
    ['$match'  => ['published' => true]],
    ['$group'  => ['_id' => '$author_id', 'total' => ['$sum' => 1]]],
    ['$sort'   => ['total' => -1]],
    ['$limit'  => 10],
]));
```
