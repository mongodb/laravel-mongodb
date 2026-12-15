<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Tests\Helpers;

use Illuminate\Support\Facades\DB;
use MongoDB\Laravel\Helpers\LoadsNestedEmbeddedEagerLoads;
use MongoDB\Laravel\Tests\Models\User;
use MongoDB\Laravel\Tests\TestCase;

class LoadsNestedEmbeddedEagerLoadsTest extends TestCase
{
    protected function tearDown(): void
    {
        User::truncate();

        parent::tearDown();
    }

    public function testLoadsTheNestedRelationsOnTheChildrenOfEveryParent(): void
    {
        $first  = User::create(['name' => 'u1']);
        $france = $first->addresses()->create(['country' => 'France']);
        $france->addresses()->create(['city' => 'Paris']);
        $second = User::create(['name' => 'u2']);
        $spain  = $second->addresses()->create(['country' => 'Spain']);
        $spain->addresses()->create(['city' => 'Madrid']);

        $models   = User::whereIn('name', ['u1', 'u2'])->orderBy('name')->get()->all();
        $relation = User::with('addresses.addresses')->getRelation('addresses');

        foreach ($models as $model) {
            $model->setRelation('addresses', $model->addresses()->getResults());
        }

        LoadsNestedEmbeddedEagerLoads::onModels($relation, $models, 'addresses');

        $this->assertTrue($models[0]->addresses->first()->relationLoaded('addresses'));
        $this->assertSame('Paris', $models[0]->addresses->first()->addresses->first()->city);
        $this->assertTrue($models[1]->addresses->first()->relationLoaded('addresses'));
        $this->assertSame('Madrid', $models[1]->addresses->first()->addresses->first()->city);
    }

    public function testKeepsChildrenWithoutAnId(): void
    {
        $first  = User::create(['name' => 'u1']);
        $france = $first->addresses()->create(['country' => 'France']);
        $france->addresses()->create(['city' => 'Paris']);
        $second = User::create(['name' => 'u2']);
        $spain  = $second->addresses()->create(['country' => 'Spain']);
        $spain->addresses()->create(['city' => 'Madrid']);
        // Drop the _id of every embedded child to simulate raw documents.
        DB::connection('mongodb')->getCollection('users')->updateMany([], ['$unset' => ['addresses._id' => '']]);

        $models   = User::whereIn('name', ['u1', 'u2'])->orderBy('name')->get()->all();
        $relation = User::with('addresses.addresses')->getRelation('addresses');

        foreach ($models as $model) {
            $model->setRelation('addresses', $model->addresses()->getResults());
        }

        LoadsNestedEmbeddedEagerLoads::onModels($relation, $models, 'addresses');

        $this->assertTrue($models[0]->addresses->first()->relationLoaded('addresses'));
        $this->assertSame('Paris', $models[0]->addresses->first()->addresses->first()->city);
        $this->assertTrue($models[1]->addresses->first()->relationLoaded('addresses'));
        $this->assertSame('Madrid', $models[1]->addresses->first()->addresses->first()->city);
    }

    public function testSkipsParentsWithoutAResult(): void
    {
        $user     = User::create(['name' => 'u1']);
        $models   = [$user];
        $relation = User::with('father.father')->getRelation('father');
        $user->setRelation('father', $user->father()->getResults());

        LoadsNestedEmbeddedEagerLoads::onModels($relation, $models, 'father');

        $this->assertNull($models[0]->father);
    }

    public function testDoesNothingWhenTheRelationQueryHasNoEagerLoads(): void
    {
        $first   = User::create(['name' => 'u1']);
        $country = $first->addresses()->create(['country' => 'France']);
        $country->addresses()->create(['city' => 'Paris']);
        $second   = User::create(['name' => 'u2']);
        $country2 = $second->addresses()->create(['country' => 'Spain']);
        $country2->addresses()->create(['city' => 'Madrid']);

        $models   = User::whereIn('name', ['u1', 'u2'])->orderBy('name')->get()->all();
        $relation = User::query()->getRelation('addresses');

        foreach ($models as $model) {
            $model->setRelation('addresses', $model->addresses()->getResults());
        }

        LoadsNestedEmbeddedEagerLoads::onModels($relation, $models, 'addresses');

        $this->assertFalse($models[0]->addresses->first()->relationLoaded('addresses'));
        $this->assertFalse($models[1]->addresses->first()->relationLoaded('addresses'));
    }
}
