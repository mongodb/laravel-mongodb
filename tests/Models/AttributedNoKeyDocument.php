<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Tests\Models;

use Illuminate\Database\Eloquent\Attributes\Connection;
use Illuminate\Database\Eloquent\Attributes\Table;
use MongoDB\Laravel\Eloquent\Model;

#[Table('no_key_collection', key: false)]
#[Connection('mongodb')]
class AttributedNoKeyDocument extends Model
{
}
