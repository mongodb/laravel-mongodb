<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Tests\Models;

use MongoDB\Laravel\Eloquent\Casts\AsBinaryUuid;
use MongoDB\Laravel\Eloquent\Model;

class EmbeddedBinaryUuidAddress extends Model
{
    protected $connection = 'mongodb';
    protected static $unguarded = true;
    protected $casts = [
        'id' => AsBinaryUuid::class,
    ];
}
