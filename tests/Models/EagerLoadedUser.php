<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Tests\Models;

use MongoDB\Laravel\Relations\EmbedsMany;
use MongoDB\Laravel\Relations\EmbedsOne;

class EagerLoadedUser extends User
{
    protected $with = ['locations', 'mentor'];

    public function locations(): EmbedsMany
    {
        return $this->embedsMany(Address::class);
    }

    public function mentor(): EmbedsOne
    {
        return $this->embedsOne(User::class);
    }
}
