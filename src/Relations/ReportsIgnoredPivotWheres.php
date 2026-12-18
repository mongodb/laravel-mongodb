<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Relations;

use Closure;
use LogicException;
use Override;

use function func_get_args;
use function sprintf;
use function trigger_error;

use const E_USER_DEPRECATED;

/**
 * A MongoDB relation stores only the related ids, so a condition on a pivot column
 * qualifies a field that does not exist and matches no document.
 *
 * @internal
 */
trait ReportsIgnoredPivotWheres
{
    /** @inheritdoc */
    #[Override]
    public function wherePivot($column, $operator = null, $value = null, $boolean = 'and')
    {
        if ($column instanceof Closure) {
            throw new LogicException(sprintf(
                'A closure cannot be used with wherePivot() on the [%s] relation: it has no pivot columns. %s',
                $this->getRelationName(),
                IgnoredPivotAttributes::adviceFor($this),
            ));
        }

        $this->reportIgnoredPivotWhere('wherePivot');

        return parent::wherePivot(...func_get_args());
    }

    /** @inheritdoc */
    #[Override]
    public function wherePivotBetween($column, array $values, $boolean = 'and', $not = false)
    {
        $this->reportIgnoredPivotWhere('wherePivotBetween');

        return parent::wherePivotBetween(...func_get_args());
    }

    /** @inheritdoc */
    #[Override]
    public function wherePivotIn($column, $values, $boolean = 'and', $not = false)
    {
        $this->reportIgnoredPivotWhere('wherePivotIn');

        return parent::wherePivotIn(...func_get_args());
    }

    /** @inheritdoc */
    #[Override]
    public function wherePivotNull($column, $boolean = 'and', $not = false)
    {
        $this->reportIgnoredPivotWhere('wherePivotNull');

        return parent::wherePivotNull(...func_get_args());
    }

    private function reportIgnoredPivotWhere(string $method): void
    {
        trigger_error(sprintf(
            'Since mongodb/laravel-mongodb:5.13, calling %s() on the [%s] relation is deprecated, and will throw in 6.0. A MongoDB relation keeps only the related ids, so this condition cannot filter pivot data and may return unexpected results. %s',
            $method,
            $this->getRelationName(),
            IgnoredPivotAttributes::adviceFor($this),
        ), E_USER_DEPRECATED);
    }
}
