<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Tests\Models;

use Illuminate\Database\Eloquent\Model;
use MongoDB\Laravel\Eloquent\Casts\AsBinaryUuid;
use MongoDB\Laravel\Eloquent\DocumentModel;

class IdIsAsBinaryUuid extends Model
{
    use DocumentModel;

    protected $keyType = 'string';
    protected $connection = 'mongodb';
    protected static $unguarded = true;
    protected $casts = [
        'id' => AsBinaryUuid::class,
    ];
}
