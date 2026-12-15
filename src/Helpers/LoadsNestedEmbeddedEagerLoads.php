<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Helpers;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/** @internal */
final class LoadsNestedEmbeddedEagerLoads
{
    /**
     * Eager load the nested relations of with('parent.child') on the children set on the
     * given models. Embedded models are hydrated from the parent document, so the nested
     * loads attached to the relation query must be applied to the hydrated models. The
     * children of every parent are loaded together in a single pass, so a nested relation
     * backed by a database issues one query, not one per child.
     *
     * @param list<Model> $models
     */
    public static function onModels(Relation $relation, array $models, string $name): void
    {
        $eagerLoads = $relation->getQuery()->getEagerLoads();

        if ($eagerLoads === []) {
            return;
        }

        $children = [];

        foreach ($models as $model) {
            $results = $model->getRelation($name);

            if ($results instanceof Collection) {
                foreach ($results as $child) {
                    $children[] = $child;
                }
            } elseif ($results instanceof Model) {
                $children[] = $results;
            }
        }

        if ($children !== []) {
            $relation->getRelated()->newCollection($children)->load($eagerLoads);
        }
    }
}
