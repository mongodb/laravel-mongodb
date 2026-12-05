<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Relations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphOne as EloquentMorphOne;
use LogicException;
use Override;

/**
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 * @extends EloquentMorphOne<TRelatedModel, TDeclaringModel>
 */
class MorphOne extends EloquentMorphOne
{
    /**
     * @throws LogicException
     *
     * @inheritdoc
     */
    #[Override]
    public function ofMany($column = 'id', $aggregate = 'MAX', $relation = null)
    {
        throw new LogicException('MorphOne relations do not support ofMany() and latestOfMany(): selecting a single related document relies on a join, which MongoDB does not have.');
    }

    #[Override]
    protected function whereInMethod(Model $model, $key)
    {
        return 'whereIn';
    }
}
