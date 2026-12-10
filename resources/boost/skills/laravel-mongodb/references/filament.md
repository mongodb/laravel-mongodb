# Using Filament with laravel-mongodb

Filament tables, filters and relationship fields work on MongoDB models. Filament calls the driver hooks
below by itself, so there is nothing to configure.

| Hook | Filament feature that calls it |
|---|---|
| `Eloquent\Builder::orderByRelationAggregate()` | Sorting a column by a relationship aggregate |
| `Eloquent\Builder::whereRelationAggregate()` | Filtering by a relationship aggregate |
| `BelongsToMany::newUnattachedQuery()` | Options of Select, CheckboxList and AttachAction |
| `Eloquent\Builder::reorderRecords()` | Drag-and-drop reordering of a reorderable table |

These hooks are `@internal`. Never call them from application code. Use `withCount()`, `withSum()` and the
other relation aggregates, see `references/query-builder.md`.

## Requirements

- Sorting and filtering by an aggregate over a referenced relation needs MongoDB 5.1 or later.
- An aggregate over an embedded relation needs no lookup. It needs MongoDB 6.0 or later when its callback
  constrains the documents, when the embedded model has global scopes, or when the aggregated column uses an
  `array.*.field` wildcard.
- Filament searches through `whereLike()`, which needs a Filament version that routes unsupported database
  drivers through it.
- A 24-character hexadecimal parent key matches an ObjectId when the related key is `_id` or ends in `._id`.
  Any other key compares by type, so `1` never equals `"1"`.

## Relationship aggregates

| Operation | Relations |
|---|---|
| Sorting and filtering | `belongsTo`, `hasOne`, `hasMany`, `morphOne`, `morphMany`, `belongsToMany`, `morphToMany`, `morphedByMany`, `embedsOne`, `embedsMany` |
| Not supported | `hasOneThrough`, `hasManyThrough`, `morphTo`, hybrid relations whose related model is stored in SQL |

Displaying an aggregate column also works on `hasOneThrough` and `hasManyThrough`.
`morphTo` and hybrid relations are unsupported on both paths.

To sort or filter by an aggregate over a through relation, model it without the through model:

- Store the through key on the related documents, so a direct `hasMany` replaces the through relation.
- Store the aggregate on the parent, for example `animals_count`, and sort and filter on that field.

The callback of `counts()`, `sum()`, `avg()`, `min()`, `max()` and `exists()`, and of
`modifyRelationshipQueryUsing()`, throws a `LogicException` for:

- a `$text` constraint, use `whereLike()`
- `$near` and `$nearSphere`, use `$geoWithin`
- a collation, set it on the outer query
- `groupBy()` and `aggregate()`

## Column summaries

Filament computes summaries with `sum()`, `avg()`, `count()`, `min()` and `max()` on the query builder, so they
work on MongoDB. Sources using `distinct()`, `groupBy()`, `having()` or `union()` are rejected, and so are
computed SQL selections and pivot projections.

## Not supported

| Filament feature | Reason |
|---|---|
| Pivot columns and `allowDuplicates()` | A `belongsToMany` stores related IDs in an array, so pivot records cannot be addressed on their own |
