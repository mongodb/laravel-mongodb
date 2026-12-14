<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Tests\Models;

class EagerLoadedUserCount extends EagerLoadedUser
{
    protected $with = [];
    protected $withCount = ['locations'];
}
