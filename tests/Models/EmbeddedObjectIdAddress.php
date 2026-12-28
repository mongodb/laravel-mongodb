<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Tests\Models;

use MongoDB\Laravel\Eloquent\Casts\AsObjectId;
use MongoDB\Laravel\Eloquent\Model;

class EmbeddedObjectIdAddress extends Model
{
    protected $connection = 'mongodb';
    protected static $unguarded = true;
    protected $casts = [
        'external_id' => AsObjectId::class,
    ];
}
