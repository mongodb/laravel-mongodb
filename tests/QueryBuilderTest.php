<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Tests;

use Carbon\Carbon;
use Closure;
use DateTime;
use DateTimeImmutable;
use Illuminate\Support\Collection as LaravelCollection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use Illuminate\Testing\Assert;
use Illuminate\Tests\Database\DatabaseQueryBuilderTest;
use InvalidArgumentException;
use LogicException;
use MongoDB\BSON\Binary;
use MongoDB\BSON\Document;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\PackedArray;
use MongoDB\BSON\Regex;
use MongoDB\BSON\Serializable;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Builder\Stage;
use MongoDB\Collection;
use MongoDB\Driver\Cursor;
use MongoDB\Driver\CursorInterface;
use MongoDB\Driver\Exception\CommandException;
use MongoDB\Driver\Monitoring\CommandFailedEvent;
use MongoDB\Driver\Monitoring\CommandStartedEvent;
use MongoDB\Driver\Monitoring\CommandSubscriber;
use MongoDB\Driver\Monitoring\CommandSucceededEvent;
use MongoDB\Laravel\Connection;
use MongoDB\Laravel\Query\Builder;
use MongoDB\Laravel\Tests\Models\Item;
use MongoDB\Laravel\Tests\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Stringable;

use function count;
use function key;
use function md5;
use function method_exists;
use function sort;
use function str_repeat;
use function strlen;
use function version_compare;

class QueryBuilderTest extends TestCase
{
    public function tearDown(): void
    {
        DB::table('users')->truncate();
        DB::table('items')->truncate();

        parent::tearDown();
    }

    public function testDeleteWithId()
    {
        $user = DB::table('users')->insertGetId([
            ['name' => 'Jane Doe', 'age' => 20],
        ]);

        $userId = (string) $user;

        DB::table('items')->insert([
            ['name' => 'one thing', 'user_id' => $userId],
            ['name' => 'last thing', 'user_id' => $userId],
            ['name' => 'another thing', 'user_id' => $userId],
            ['name' => 'one more thing', 'user_id' => $userId],
        ]);

        $product = DB::table('items')->first();

        $pid = (string) ($product->id);

        DB::table('items')->where('user_id', $userId)->delete($pid);

        $this->assertEquals(3, DB::table('items')->count());

        $product = DB::table('items')->first();

        $pid = $product->id;

        DB::table('items')->where('user_id', $userId)->delete($pid);

        DB::table('items')->where('user_id', $userId)->delete(md5('random-id'));

        $this->assertEquals(2, DB::table('items')->count());
    }

    public function testCollection()
    {
        $this->assertInstanceOf(Builder::class, DB::table('users'));
    }

    public function testGet()
    {
        $users = DB::table('users')->get();
        $this->assertCount(0, $users);

        DB::table('users')->insert(['name' => 'John Doe']);

        $users = DB::table('users')->get();
        $this->assertCount(1, $users);
    }

    public function testGetWithSortLimitAndSkipOptions(): void
    {
        DB::table('users')->insert([
            ['_id' => 1, 'name' => 'Charlie'],
            ['_id' => 2, 'name' => 'Alice'],
            ['_id' => 3, 'name' => 'David'],
            ['_id' => 4, 'name' => 'Bob'],
        ]);

        $users = User::orderBy('id')
            ->options(['sort' => ['name' => 1], 'skip' => 1, 'limit' => 2])
            ->get();

        $this->assertSame(['Bob', 'Charlie'], $users->pluck('name')->all());
    }

    public static function provideGetProjectionOptions(): iterable
    {
        yield 'include name' => [['name' => 1, '_id' => 0], ['name' => 'John Doe']];
        yield 'exclude age' => [['age' => 0, '_id' => 0], ['foo' => 'bar', 'name' => 'John Doe']];
    }

    #[DataProvider('provideGetProjectionOptions')]
    public function testGetWithProjectionOption(array $projection, array $expectedAttributes): void
    {
        DB::table('users')->insert([
            ['foo' => 'baz', 'name' => 'Jane Doe', 'age' => 20],
            ['foo' => 'bar', 'name' => 'John Doe', 'age' => 25],
        ]);

        $users = DB::table('users')->where('foo', 'bar')->options(['projection' => $projection])->get();

        $this->assertSame([$expectedAttributes], $users->map(static fn ($user) => (array) $user)->all());
    }

    public static function provideGetCollationOptions(): iterable
    {
        yield 'strength one' => [1, ['cafe', 'café', 'CAFE', 'CAFÉ']];
        yield 'strength two' => [2, ['café', 'CAFÉ']];
        yield 'strength three' => [3, ['café']];
    }

    #[DataProvider('provideGetCollationOptions')]
    public function testGetWithCollationOption(int $strength, array $expectedNames): void
    {
        DB::table('users')->insert([
            ['_id' => 1, 'name' => 'cafe'],
            ['_id' => 2, 'name' => 'café'],
            ['_id' => 3, 'name' => 'CAFE'],
            ['_id' => 4, 'name' => 'CAFÉ'],
            ['_id' => 5, 'name' => 'tea'],
        ]);

        $users = DB::table('users')->where('name', 'café')
            ->orderBy('id')
            ->options(['collation' => ['locale' => 'en', 'strength' => $strength]])
            ->get();

        $this->assertSame($expectedNames, $users->pluck('name')->all());
    }

    public function testPipelineStagesRunAsAnAggregate()
    {
        DB::table('users')->insert([
            ['name' => 'Jane Doe'],
            ['name' => 'John Doe'],
        ]);

        $users = DB::table('users')
            ->addInternalStage(['$addFields' => ['__name' => ['$toUpper' => '$name']]])
            ->orderBy('__name', -1)
            ->addInternalFieldToUnset('__name')
            ->get();

        $this->assertSame(['John Doe', 'Jane Doe'], $users->pluck('name')->all());
        $this->assertArrayNotHasKey('__name', (array) $users->first());
    }

    public function testPipelineStagesFoldIntoTheCount()
    {
        DB::table('users')->insert([
            ['name' => 'Jane Doe'],
            ['name' => 'John Doe'],
        ]);

        $count = DB::table('users')
            ->addInternalStage(['$match' => ['name' => 'Jane Doe']])
            ->count();

        $this->assertSame(1, $count);
    }

    public function testPipelineStagesKeepTheOtherFieldsOfASliceProjection()
    {
        DB::table('items')->insert([
            ['name' => 'fork', 'tags' => ['sharp', 'pointy']],
        ]);

        $item = DB::table('items')
            ->project(['tags' => ['$slice' => 1]])
            ->addInternalStage(['$addFields' => ['__flag' => true]])
            ->get()
            ->first();

        $this->assertSame('fork', $item->name);
        $this->assertSame(['sharp'], $item->tags);
    }

    public function testPipelineStagesExcludeFieldsBesideASliceProjection()
    {
        DB::table('items')->insert([
            ['name' => 'fork', 'secret' => 'hidden', 'tags' => ['sharp', 'pointy']],
        ]);

        $item = DB::table('items')
            ->project(['tags' => ['$slice' => 1], 'secret' => 0])
            ->addInternalStage(['$addFields' => ['__flag' => true]])
            ->get()
            ->first();

        $this->assertSame('fork', $item->name);
        $this->assertSame(['sharp'], $item->tags);
        $this->assertArrayNotHasKey('secret', (array) $item);
    }

    public function testPipelineStagesSliceOnlyArrayFields()
    {
        DB::table('items')->insert([
            ['name' => 'fork', 'tags' => ['sharp', 'pointy']],
            ['name' => 'knife', 'tags' => null],
            ['name' => 'spoon', 'tags' => 'metal'],
            ['name' => 'spork'],
        ]);

        $items = DB::table('items')
            ->project(['tags' => ['$slice' => 1]])
            ->addInternalStage(['$addFields' => ['__flag' => true]])
            ->orderBy('name')
            ->get();

        $this->assertSame(['sharp'], $items[0]->tags);
        $this->assertNull($items[1]->tags);
        $this->assertSame('metal', $items[2]->tags);
        $this->assertArrayNotHasKey('tags', (array) $items[3]);
    }

    public function testPipelineStagesAcceptAStageBuilder()
    {
        DB::table('users')->insert([
            ['name' => 'Jane Doe'],
            ['name' => 'John Doe'],
        ]);

        $users = DB::table('users')
            ->addInternalStage(Stage::match(['name' => 'Jane Doe']))
            ->get();

        $this->assertSame(['Jane Doe'], $users->pluck('name')->all());
    }

    public function testPipelineStagesKeepAnObjectFormSort()
    {
        DB::table('items')->insert([
            ['name' => 'a'],
            ['name' => 'b'],
            ['name' => 'c'],
        ]);

        $item = DB::table('items')
            ->options(['sort' => (object) ['name' => -1], 'limit' => 1])
            ->addInternalStage(['$match' => ['name' => ['$ne' => 'zzz']]])
            ->first();

        $this->assertSame('c', $item->name);
    }

    public function testPipelineStagesKeepAnObjectFormProjection()
    {
        DB::table('items')->insert([
            ['name' => 'fork', 'secret' => 'hidden'],
        ]);

        $item = DB::table('items')
            ->options(['projection' => (object) ['secret' => 0]])
            ->addInternalStage(['$match' => ['name' => 'fork']])
            ->first();

        $this->assertSame('fork', $item->name);
        $this->assertArrayNotHasKey('secret', (array) $item);
    }

    public function testPipelineStagesRunAComputedProjection()
    {
        DB::table('items')->insert([
            ['name' => 'fork'],
        ]);

        $item = DB::table('items')
            ->project(['upper' => ['$toUpper' => '$name']])
            ->addInternalStage(['$match' => ['name' => 'fork']])
            ->first();

        $this->assertSame('FORK', $item->upper);
    }

    public function testPipelineStagesTranslateAnObjectFormSliceSpecification()
    {
        DB::table('items')->insert([
            ['name' => 'fork', 'tags' => ['sharp', 'pointy']],
        ]);

        $item = DB::table('items')
            ->project(['tags' => (object) ['$slice' => 1]])
            ->addInternalStage(['$match' => ['name' => 'fork']])
            ->get()
            ->first();

        $this->assertSame('fork', $item->name);
        $this->assertSame(['sharp'], $item->tags);
    }

    public function testPipelineStagesLetTheServerRejectANegativeLimit()
    {
        DB::table('items')->insert([
            ['name' => 'fork'],
        ]);

        $this->expectException(CommandException::class);
        $this->expectExceptionMessage('limit');

        DB::table('items')
            ->options(['limit' => -2])
            ->addInternalStage(['$match' => ['name' => 'fork']])
            ->get();
    }

    public function testPipelineStagesLetTheServerRejectAnInvalidLimit()
    {
        DB::table('items')->insert([
            ['name' => 'fork'],
        ]);

        $this->expectException(CommandException::class);
        $this->expectExceptionMessage('limit');

        DB::table('items')
            ->options(['limit' => 'invalid'])
            ->addInternalStage(['$match' => ['name' => 'fork']])
            ->get();
    }

    public function testPipelineStagesKeepTheOtherFieldsBesideAnIdInclusionAndAnExclusion()
    {
        DB::table('items')->insert([
            ['name' => 'fork', 'secret' => 'hidden', 'tags' => ['sharp', 'pointy']],
        ]);

        $item = DB::table('items')
            ->project(['tags' => ['$slice' => 1], '_id' => 1, 'secret' => 0])
            ->addInternalStage(['$match' => ['name' => 'fork']])
            ->get()
            ->first();

        $this->assertSame('fork', $item->name);
        $this->assertSame(['sharp'], $item->tags);
        $this->assertArrayNotHasKey('secret', (array) $item);
    }

    public function testPipelineStagesRejectASliceProjectionThroughAPath()
    {
        DB::table('items')->insert([
            ['name' => 'fork', 'sub' => [['tags' => ['sharp']]]],
        ]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The projection of "sub.tags" slices a field reached through a path');

        DB::table('items')
            ->project(['sub.tags' => ['$slice' => 1]])
            ->addInternalStage(['$match' => ['name' => 'fork']])
            ->get();
    }

    public function testPipelineStagesRunAFilterOnADescendantOfATemporaryFieldAfterTheStages()
    {
        DB::table('items')->insert([
            ['name' => 'a'],
            ['name' => 'b'],
        ]);

        $items = DB::table('items')
            ->addInternalStage(['$addFields' => ['__rel' => ['title' => 'Moby']]])
            ->addInternalFieldToUnset('__rel')
            ->where('__rel.title', 'Moby')
            ->get();

        $this->assertSame(['a', 'b'], $items->pluck('name')->all());
        $this->assertArrayNotHasKey('__rel', (array) $items->first());
    }

    public function testPipelineStagesRunAnExpressionOverATemporaryFieldAfterTheStages()
    {
        DB::table('items')->insert([
            ['name' => 'a', 'count' => 5],
            ['name' => 'b', 'count' => 1],
        ]);

        $items = DB::table('items')
            ->addInternalStage(['$addFields' => ['__double' => ['$multiply' => ['$count', 2]]]])
            ->addInternalFieldToUnset('__double')
            ->whereRaw(['$expr' => ['$gte' => ['$__double', 8]]])
            ->get();

        $this->assertSame(['a'], $items->pluck('name')->all());
        $this->assertArrayNotHasKey('__double', (array) $items->first());
    }

    public function testNoDocument()
    {
        $items = DB::table('items')->where('name', 'nothing')->get()->toArray();
        $this->assertEquals([], $items);

        $item = DB::table('items')->where('name', 'nothing')->first();
        $this->assertNull($item);

        $item = DB::table('items')->where('id', '51c33d8981fec6813e00000a')->first();
        $this->assertNull($item);
    }

    public function testInsert()
    {
        DB::table('users')->insert([
            'tags' => ['tag1', 'tag2'],
            'name' => 'John Doe',
        ]);

        $users = DB::table('users')->get();
        $this->assertCount(1, $users);

        $user = $users[0];
        $this->assertEquals('John Doe', $user->name);
        $this->assertIsArray($user->tags);
    }

    public function testWhereMatchesEmbeddedDocumentStoredInLegacyFieldOrder()
    {
        DB::connection('mongodb')->getCollection('users')->insertOne([
            'embed' => ['name' => 'Jane', '_id' => 30],
        ]);

        $users = DB::table('users')
            ->where('embed', '=', ['id' => 30, 'name' => 'Jane'])
            ->get();

        $this->assertCount(1, $users);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testInsertWithCustomId(bool $renameEmbeddedIdField)
    {
        $connection = DB::connection('mongodb');
        $connection->setRenameEmbeddedIdField($renameEmbeddedIdField);

        $data = ['id' => 'abcdef', 'name' => 'John Doe'];

        DB::table('users')->insert($data);

        $user = User::find('abcdef');
        $this->assertInstanceOf(User::class, $user);
        $this->assertSame('abcdef', $user->id);
    }

    public function testInsertGetId()
    {
        $id = DB::table('users')->insertGetId(['name' => 'John Doe']);
        $this->assertInstanceOf(ObjectId::class, $id);
    }

    public function testBatchInsert()
    {
        DB::table('users')->insert([
            [
                'tags' => ['tag1', 'tag2'],
                'name' => 'Jane Doe',
            ],
            [
                'tags' => ['tag3'],
                'name' => 'John Doe',
            ],
        ]);

        $users = DB::table('users')->get();
        $this->assertCount(2, $users);
        $this->assertIsArray($users[0]->tags);
    }

    public function testFind()
    {
        $id = DB::table('users')->insertGetId(['name' => 'John Doe']);

        $user = DB::table('users')->find($id);
        $this->assertEquals('John Doe', $user->name);
    }

    public function testFindWithTimeout()
    {
        $id = DB::table('users')->insertGetId(['name' => 'John Doe']);

        $subscriber = new class implements CommandSubscriber {
            public function commandStarted(CommandStartedEvent $event): void
            {
                if ($event->getCommandName() !== 'find') {
                    return;
                }

                // Expect the timeout to be converted to milliseconds
                Assert::assertSame(1000, $event->getCommand()->maxTimeMS);
            }

            public function commandFailed(CommandFailedEvent $event): void
            {
            }

            public function commandSucceeded(CommandSucceededEvent $event): void
            {
            }
        };

        DB::getMongoClient()->getManager()->addSubscriber($subscriber);
        try {
            DB::table('users')->timeout(1)->find($id);
        } finally {
            DB::getMongoClient()->getManager()->removeSubscriber($subscriber);
        }
    }

    public function testFindNull()
    {
        $user = DB::table('users')->find(null);
        $this->assertNull($user);
    }

    public function testFindRejectsOperatorId()
    {
        DB::table('users')->insert([['name' => 'Jane Doe'], ['name' => 'John Doe']]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The value used as a document id or relation key cannot contain the MongoDB operator "$ne"');

        DB::table('users')->find(['$ne' => null]);
    }

    public function testDeleteRejectsOperatorId()
    {
        DB::table('users')->insert([['name' => 'Jane Doe'], ['name' => 'John Doe']]);

        try {
            DB::table('users')->delete(['$ne' => null]);
            $this->fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('cannot contain the MongoDB operator "$ne"', $e->getMessage());
        }

        // No document was deleted by the injected operator.
        $this->assertEquals(2, DB::table('users')->count());
    }

    public function testCount()
    {
        DB::table('users')->insert([
            ['name' => 'Jane Doe'],
            ['name' => 'John Doe'],
        ]);

        $this->assertEquals(2, DB::table('users')->count());
    }

    public function testUpdate()
    {
        DB::table('users')->insert([
            ['name' => 'Jane Doe', 'age' => 20],
            ['name' => 'John Doe', 'age' => 21],
        ]);

        DB::table('users')->where('name', 'John Doe')->update(['age' => 100]);

        $john = DB::table('users')->where('name', 'John Doe')->first();
        $jane = DB::table('users')->where('name', 'Jane Doe')->first();
        $this->assertEquals(100, $john->age);
        $this->assertEquals(20, $jane->age);
    }

    public function testUpdateOperators()
    {
        DB::table('users')->insert([
            ['name' => 'Jane Doe', 'age' => 20],
            ['name' => 'John Doe', 'age' => 19],
        ]);

        DB::table('users')->where('name', 'John Doe')->update(
            [
                '$unset' => ['age' => 1],
                'ageless' => true,
            ],
        );
        DB::table('users')->where('name', 'Jane Doe')->update(
            [
                '$inc' => ['age' => 1],
                '$set' => ['pronoun' => 'she'],
                'ageless' => false,
            ],
        );

        $john = DB::table('users')->where('name', 'John Doe')->first();
        $jane = DB::table('users')->where('name', 'Jane Doe')->first();

        $this->assertObjectNotHasProperty('age', $john);
        $this->assertTrue($john->ageless);

        $this->assertEquals(21, $jane->age);
        $this->assertEquals('she', $jane->pronoun);
        $this->assertFalse($jane->ageless);
    }

    public function testDelete()
    {
        DB::table('users')->insert([
            ['name' => 'Jane Doe', 'age' => 20],
            ['name' => 'John Doe', 'age' => 25],
        ]);

        DB::table('users')->where('age', '<', 10)->delete();
        $this->assertEquals(2, DB::table('users')->count());

        DB::table('users')->where('age', '<', 25)->delete();
        $this->assertEquals(1, DB::table('users')->count());
    }

    public static function provideReadOperationsRestrictedByBeforeQuery(): array
    {
        return [
            'get' => [static fn (Builder $query) => $query->get()->count(), 0],
            'first' => [static fn (Builder $query) => $query->first(), null],
            'pluck' => [static fn (Builder $query) => $query->pluck('name')->count(), 0],
            'value' => [static fn (Builder $query) => $query->value('name'), null],
            'cursor' => [static fn (Builder $query) => $query->cursor()->count(), 0],
            'exists' => [static fn (Builder $query) => $query->exists(), false],
            'count' => [static fn (Builder $query) => $query->count(), 0],
        ];
    }

    #[DataProvider('provideReadOperationsRestrictedByBeforeQuery')]
    public function testBeforeQueryCallbackIsAppliedToReads(Closure $execute, mixed $expected): void
    {
        DB::table('users')->insert([
            ['name' => 'Visible', 'tenant_id' => 7],
            ['name' => 'Other tenant', 'tenant_id' => 999],
        ]);

        $query = DB::table('users')
            ->beforeQuery(static fn (Builder $query) => $query->where('tenant_id', 42));

        $this->assertSame($expected, $execute($query));
    }

    public function testBeforeQueryCallbackIsAppliedToFind(): void
    {
        $id = DB::table('users')->insertGetId(['name' => 'Other tenant', 'tenant_id' => 999]);

        $user = DB::table('users')
            ->beforeQuery(static fn (Builder $query) => $query->where('tenant_id', 42))
            ->find($id);

        $this->assertNull($user);
    }

    public function testBeforeQueryCallbackIsAppliedToUpdate(): void
    {
        DB::table('users')->insert([
            ['name' => 'Visible', 'tenant_id' => 7, 'reviewed' => false],
            ['name' => 'Other tenant', 'tenant_id' => 999, 'reviewed' => false],
        ]);

        $updated = DB::table('users')
            ->beforeQuery(static fn (Builder $query) => $query->where('tenant_id', 7))
            ->update(['reviewed' => true]);

        $this->assertSame(1, $updated);
        $this->assertSame(1, DB::table('users')->where('tenant_id', 7)->where('reviewed', true)->count());
        $this->assertSame(1, DB::table('users')->where('tenant_id', 999)->where('reviewed', false)->count());
    }

    public function testBeforeQueryCallbackIsAppliedToIncrement(): void
    {
        DB::table('users')->insert([
            ['name' => 'Visible', 'tenant_id' => 7, 'age' => 20],
            ['name' => 'Other tenant', 'tenant_id' => 999, 'age' => 20],
        ]);

        DB::table('users')
            ->beforeQuery(static fn (Builder $query) => $query->where('tenant_id', 7))
            ->increment('age');

        $this->assertSame(21, DB::table('users')->where('tenant_id', 7)->value('age'));
        $this->assertSame(20, DB::table('users')->where('tenant_id', 999)->value('age'));
    }

    public function testBeforeQueryCallbackIsAppliedToDelete(): void
    {
        DB::table('users')->insert([
            ['name' => 'Visible', 'tenant_id' => 7],
            ['name' => 'Other tenant', 'tenant_id' => 999],
        ]);

        $deleted = DB::table('users')
            ->beforeQuery(static fn (Builder $query) => $query->where('tenant_id', 42))
            ->delete();

        $this->assertSame(0, $deleted);
        $this->assertSame(2, DB::table('users')->count());
    }

    public static function provideInsertOperations(): array
    {
        return [
            'insert' => [static fn (Builder $query) => $query->insert(['name' => 'John Doe'])],
            'insertGetId' => [static fn (Builder $query) => $query->insertGetId(['name' => 'John Doe'])],
        ];
    }

    #[DataProvider('provideInsertOperations')]
    public function testBeforeQueryCallbackIsAppliedToInsert(Closure $insert): void
    {
        $this->expectException(RuntimeException::class);

        $insert(DB::table('users')->beforeQuery(static function (): void {
            throw new RuntimeException('Blocked by beforeQuery.');
        }));
    }

    public function testBeforeQueryCallbackIsAppliedToAggregationBuilder(): void
    {
        $this->expectException(RuntimeException::class);

        DB::table('users')->beforeQuery(static function (): void {
            throw new RuntimeException('Blocked by beforeQuery.');
        })->aggregate();
    }

    public function testTruncate()
    {
        DB::table('users')->insert(['name' => 'John Doe']);
        DB::table('users')->insert(['name' => 'John Doe']);
        $this->assertEquals(2, DB::table('users')->count());
        $result = DB::table('users')->truncate();
        $this->assertTrue($result);
        $this->assertEquals(0, DB::table('users')->count());
    }

    public function testSubKey()
    {
        DB::table('users')->insert([
            [
                'name' => 'John Doe',
                'address' => ['country' => 'Belgium', 'city' => 'Ghent'],
            ],
            [
                'name' => 'Jane Doe',
                'address' => ['country' => 'France', 'city' => 'Paris'],
            ],
        ]);

        $users = DB::table('users')->where('address.country', 'Belgium')->get();
        $this->assertCount(1, $users);
        $this->assertEquals('John Doe', $users[0]->name);
    }

    public function testInArray()
    {
        DB::table('items')->insert([
            [
                'tags' => ['tag1', 'tag2', 'tag3', 'tag4'],
            ],
            [
                'tags' => ['tag2'],
            ],
        ]);

        $items = DB::table('items')->where('tags', 'tag2')->get();
        $this->assertCount(2, $items);

        $items = DB::table('items')->where('tags', 'tag1')->get();
        $this->assertCount(1, $items);
    }

    public function testRaw()
    {
        DB::table('users')->insert([
            ['name' => 'Jane Doe', 'age' => 20],
            ['name' => 'John Doe', 'age' => 25],
        ]);

        $cursor = DB::table('users')->raw(function ($collection) {
            return $collection->find(['age' => 20]);
        });

        $this->assertInstanceOf(Cursor::class, $cursor);
        $this->assertCount(1, $cursor->toArray());

        $collection = DB::table('users')->raw();
        $this->assertInstanceOf(Collection::class, $collection);

        $collection = User::raw();
        $this->assertInstanceOf(Collection::class, $collection);

        $results = DB::table('users')->whereRaw(['age' => 20])->get();
        $this->assertCount(1, $results);
        $this->assertEquals('Jane Doe', $results[0]->name);
    }

    public function testRawResultRenameId()
    {
        $connection = DB::connection('mongodb');
        self::assertInstanceOf(Connection::class, $connection);

        $date = Carbon::createFromDate(1986, 12, 31)->setTime(12, 0, 0);
        User::insert([
            ['id' => 1, 'name' => 'Jane Doe', 'address' => ['id' => 11, 'city' => 'Ghent'], 'birthday' => $date],
            ['id' => 2, 'name' => 'John Doe', 'address' => ['id' => 12, 'city' => 'Brussels'], 'birthday' => $date],
        ]);

        // Using raw database query, result is not altered
        $results = $connection->table('users')->raw(fn (Collection $collection) => $collection->find([]));
        self::assertInstanceOf(CursorInterface::class, $results);
        $results = $results->toArray();
        self::assertCount(2, $results);

        self::assertObjectHasProperty('_id', $results[0]);
        self::assertObjectNotHasProperty('id', $results[0]);
        self::assertSame(1, $results[0]->_id);

        self::assertObjectHasProperty('_id', $results[0]->address);
        self::assertObjectNotHasProperty('id', $results[0]->address);
        self::assertSame(11, $results[0]->address->_id);

        self::assertInstanceOf(UTCDateTime::class, $results[0]->birthday);

        // Using Eloquent query, result is transformed
        self::assertTrue($connection->getRenameEmbeddedIdField());
        $results = User::raw(fn (Collection $collection) => $collection->find([]));
        self::assertInstanceOf(LaravelCollection::class, $results);
        self::assertCount(2, $results);

        $attributes = $results->first()->getAttributes();
        self::assertArrayHasKey('id', $attributes);
        self::assertArrayNotHasKey('_id', $attributes);
        self::assertSame(1, $attributes['id']);

        self::assertArrayHasKey('id', $attributes['address']);
        self::assertArrayNotHasKey('_id', $attributes['address']);
        self::assertSame(11, $attributes['address']['id']);

        self::assertEquals($date, $attributes['birthday']);

        // Single result
        $result = User::raw(fn (Collection $collection) => $collection->findOne([], ['typeMap' => ['root' => 'object', 'document' => 'array']]));
        self::assertInstanceOf(User::class, $result);

        $attributes = $result->getAttributes();
        self::assertArrayHasKey('id', $attributes);
        self::assertArrayNotHasKey('_id', $attributes);
        self::assertSame(1, $attributes['id']);

        self::assertArrayHasKey('id', $attributes['address']);
        self::assertArrayNotHasKey('_id', $attributes['address']);
        self::assertSame(11, $attributes['address']['id']);

        // Change the renameEmbeddedIdField option
        $connection->setRenameEmbeddedIdField(false);

        $results = User::raw(fn (Collection $collection) => $collection->find([]));
        self::assertInstanceOf(LaravelCollection::class, $results);
        self::assertCount(2, $results);

        $attributes = $results->first()->getAttributes();
        self::assertArrayHasKey('id', $attributes);
        self::assertArrayNotHasKey('_id', $attributes);
        self::assertSame(1, $attributes['id']);

        self::assertArrayHasKey('_id', $attributes['address']);
        self::assertArrayNotHasKey('id', $attributes['address']);
        self::assertSame(11, $attributes['address']['_id']);

        // Single result
        $result = User::raw(fn (Collection $collection) => $collection->findOne([]));
        self::assertInstanceOf(User::class, $result);

        $attributes = $result->getAttributes();
        self::assertArrayHasKey('id', $attributes);
        self::assertArrayNotHasKey('_id', $attributes);
        self::assertSame(1, $attributes['id']);

        self::assertArrayHasKey('_id', $attributes['address']);
        self::assertArrayNotHasKey('id', $attributes['address']);
        self::assertSame(11, $attributes['address']['_id']);
    }

    public function testPush()
    {
        $id = DB::table('users')->insertGetId([
            'name' => 'John Doe',
            'tags' => [],
            'messages' => [],
        ]);

        DB::table('users')->where('id', $id)->push('tags', 'tag1');

        $user = DB::table('users')->find($id);
        $this->assertIsArray($user->tags);
        $this->assertCount(1, $user->tags);
        $this->assertEquals('tag1', $user->tags[0]);

        DB::table('users')->where('id', $id)->push('tags', 'tag2');
        $user = DB::table('users')->find($id);
        $this->assertCount(2, $user->tags);
        $this->assertEquals('tag2', $user->tags[1]);

        // Add duplicate
        DB::table('users')->where('id', $id)->push('tags', 'tag2');
        $user = DB::table('users')->find($id);
        $this->assertCount(3, $user->tags);

        // Add unique
        DB::table('users')->where('id', $id)->push('tags', 'tag1', true);
        $user = DB::table('users')->find($id);
        $this->assertCount(3, $user->tags);

        $message = ['from' => 'Jane', 'body' => 'Hi John'];
        DB::table('users')->where('id', $id)->push('messages', $message);
        $user = DB::table('users')->find($id);
        $this->assertIsArray($user->messages);
        $this->assertCount(1, $user->messages);
        $this->assertEquals($message, $user->messages[0]);

        // Raw
        DB::table('users')->where('id', $id)->push([
            'tags' => 'tag3',
            'messages' => ['from' => 'Mark', 'body' => 'Hi John'],
        ]);
        $user = DB::table('users')->find($id);
        $this->assertCount(4, $user->tags);
        $this->assertCount(2, $user->messages);

        DB::table('users')->where('id', $id)->push([
            'messages' => [
                'date' => new DateTime(),
                'body' => 'Hi John',
            ],
        ]);
        $user = DB::table('users')->find($id);
        $this->assertCount(3, $user->messages);
    }

    public function testPushRefuses2ndArgumentWhen1stIsAnArray()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('2nd argument of MongoDB\Laravel\Query\Builder::push() must be "null" when 1st argument is an array. Got "string" instead.');

        DB::table('users')->push(['tags' => 'tag1'], 'tag2');
    }

    public function testPull()
    {
        $message1 = ['from' => 'Jane', 'body' => 'Hi John'];
        $message2 = ['from' => 'Mark', 'body' => 'Hi John'];

        $id = DB::table('users')->insertGetId([
            'name' => 'John Doe',
            'tags' => ['tag1', 'tag2', 'tag3', 'tag4'],
            'messages' => [$message1, $message2],
        ]);

        DB::table('users')->where('id', $id)->pull('tags', 'tag3');

        $user = DB::table('users')->find($id);
        $this->assertIsArray($user->tags);
        $this->assertCount(3, $user->tags);
        $this->assertEquals('tag4', $user->tags[2]);

        DB::table('users')->where('id', $id)->pull('messages', $message1);

        $user = DB::table('users')->find($id);
        $this->assertIsArray($user->messages);
        $this->assertCount(1, $user->messages);

        // Raw
        DB::table('users')->where('id', $id)->pull(['tags' => 'tag2', 'messages' => $message2]);
        $user = DB::table('users')->find($id);
        $this->assertCount(2, $user->tags);
        $this->assertCount(0, $user->messages);
    }

    public function testDistinct()
    {
        DB::table('items')->insert([
            ['name' => 'knife', 'type' => 'sharp'],
            ['name' => 'fork', 'type' => 'sharp'],
            ['name' => 'spoon', 'type' => 'round'],
            ['name' => 'spoon', 'type' => 'round'],
        ]);

        $items = DB::table('items')->distinct('name')->get()->toArray();
        sort($items);
        $this->assertCount(3, $items);
        $this->assertEquals(['fork', 'knife', 'spoon'], $items);

        $types = DB::table('items')->distinct('type')->get()->toArray();
        sort($types);
        $this->assertCount(2, $types);
        $this->assertEquals(['round', 'sharp'], $types);
    }

    public function testCustomId()
    {
        $tags = [['id' => 'sharp', 'name' => 'Sharp']];
        DB::table('items')->insert([
            ['id' => 'knife', 'type' => 'sharp', 'amount' => 34, 'tags' => $tags],
            ['id' => 'fork', 'type' => 'sharp', 'amount' => 20, 'tags' => $tags],
            ['id' => 'spoon', 'type' => 'round', 'amount' => 3],
        ]);

        $item = DB::table('items')->find('knife');
        $this->assertEquals('knife', $item->id);
        $this->assertObjectNotHasProperty('_id', $item);
        $this->assertEquals('sharp', $item->tags[0]['id']);
        $this->assertArrayNotHasKey('_id', $item->tags[0]);

        $item = DB::table('items')->where('id', 'fork')->first();
        $this->assertEquals('fork', $item->id);

        $item = DB::table('items')->where('_id', 'fork')->first();
        $this->assertEquals('fork', $item->id);

        // tags.id is translated into tags._id in query
        $items = DB::table('items')->whereIn('tags.id', ['sharp'])->get();
        $this->assertCount(2, $items);

        // Ensure the field _id is stored in the database
        $items = DB::table('items')->whereIn('tags._id', ['sharp'])->get();
        $this->assertCount(2, $items);

        DB::table('users')->insert([
            ['id' => 1, 'name' => 'Jane Doe'],
            ['id' => 2, 'name' => 'John Doe'],
        ]);

        $item = DB::table('users')->find(1);
        $this->assertEquals(1, $item->id);
        $this->assertObjectNotHasProperty('_id', $item);
    }

    public function testTake()
    {
        DB::table('items')->insert([
            ['name' => 'knife', 'type' => 'sharp', 'amount' => 34],
            ['name' => 'fork', 'type' => 'sharp', 'amount' => 20],
            ['name' => 'spoon', 'type' => 'round', 'amount' => 3],
            ['name' => 'spoon', 'type' => 'round', 'amount' => 14],
        ]);

        $items = DB::table('items')->orderBy('name')->take(2)->get();
        $this->assertCount(2, $items);
        $this->assertEquals('fork', $items[0]->name);
    }

    public function testSkip()
    {
        DB::table('items')->insert([
            ['name' => 'knife', 'type' => 'sharp', 'amount' => 34],
            ['name' => 'fork', 'type' => 'sharp', 'amount' => 20],
            ['name' => 'spoon', 'type' => 'round', 'amount' => 3],
            ['name' => 'spoon', 'type' => 'round', 'amount' => 14],
        ]);

        $items = DB::table('items')->orderBy('name')->skip(2)->get();
        $this->assertCount(2, $items);
        $this->assertEquals('spoon', $items[0]->name);
    }

    public function testPluck()
    {
        DB::table('users')->insert([
            ['name' => 'Jane Doe', 'age' => 20],
            ['name' => 'John Doe', 'age' => 25],
        ]);

        $age = DB::table('users')->where('name', 'John Doe')->pluck('age')->toArray();
        $this->assertEquals([25], $age);
    }

    public function testPluckObjectId()
    {
        $id = new ObjectId();
        DB::table('users')->insert([
            ['id' => $id, 'name' => 'Jane Doe'],
        ]);

        $names = DB::table('users')->pluck('name', 'id')->toArray();
        $this->assertEquals([(string) $id => 'Jane Doe'], $names);
    }

    public function testList()
    {
        DB::table('items')->insert([
            ['name' => 'knife', 'type' => 'sharp', 'amount' => 34],
            ['name' => 'fork', 'type' => 'sharp', 'amount' => 20],
            ['name' => 'spoon', 'type' => 'round', 'amount' => 3],
            ['name' => 'spoon', 'type' => 'round', 'amount' => 14],
        ]);

        $list = DB::table('items')->pluck('name')->toArray();
        sort($list);
        $this->assertCount(4, $list);
        $this->assertEquals(['fork', 'knife', 'spoon', 'spoon'], $list);

        $list = DB::table('items')->pluck('type', 'name')->toArray();
        $this->assertCount(3, $list);
        $this->assertEquals(['knife' => 'sharp', 'fork' => 'sharp', 'spoon' => 'round'], $list);

        $list = DB::table('items')->pluck('name', 'id')->toArray();
        $this->assertCount(4, $list);
        $this->assertEquals(24, strlen(key($list)));
    }

    public function testAggregate()
    {
        DB::table('items')->insert([
            ['name' => 'knife', 'type' => 'sharp', 'amount' => 34],
            ['name' => 'fork', 'type' => 'sharp', 'amount' => 20],
            ['name' => 'spoon', 'type' => 'round', 'amount' => 3],
            ['name' => 'spoon', 'type' => 'round', 'amount' => 14],
        ]);

        $this->assertEquals(71, DB::table('items')->sum('amount'));
        $this->assertEquals(4, DB::table('items')->count('amount'));
        $this->assertEquals(3, DB::table('items')->min('amount'));
        $this->assertEquals(34, DB::table('items')->max('amount'));
        $this->assertEquals(17.75, DB::table('items')->avg('amount'));

        $this->assertEquals(2, DB::table('items')->where('name', 'spoon')->count('amount'));
        $this->assertEquals(14, DB::table('items')->where('name', 'spoon')->max('amount'));
    }

    public function testSubdocumentAggregate()
    {
        DB::table('items')->insert([
            ['name' => 'knife', 'amount' => ['hidden' => 10, 'found' => 3]],
            ['name' => 'fork', 'amount' => ['hidden' => 35, 'found' => 12]],
            ['name' => 'spoon', 'amount' => ['hidden' => 14, 'found' => 21]],
            ['name' => 'spoon', 'amount' => ['hidden' => 6, 'found' => 4]],
        ]);

        $this->assertEquals(65, DB::table('items')->sum('amount.hidden'));
        $this->assertEquals(4, DB::table('items')->count('amount.hidden'));
        $this->assertEquals(6, DB::table('items')->min('amount.hidden'));
        $this->assertEquals(35, DB::table('items')->max('amount.hidden'));
        $this->assertEquals(16.25, DB::table('items')->avg('amount.hidden'));
    }

    public function testSubdocumentArrayAggregate()
    {
        DB::table('items')->insert([
            ['name' => 'knife', 'amount' => [['hidden' => 10, 'found' => 3], ['hidden' => 5, 'found' => 2]]],
            [
                'name' => 'fork',
                'amount' => [
                    ['hidden' => 35, 'found' => 12],
                    ['hidden' => 7, 'found' => 17],
                    ['hidden' => 1, 'found' => 19],
                ],
            ],
            ['name' => 'spoon', 'amount' => [['hidden' => 14, 'found' => 21]]],
            ['name' => 'teaspoon', 'amount' => []],
        ]);

        $this->assertEquals(72, DB::table('items')->sum('amount.*.hidden'));
        $this->assertEquals(6, DB::table('items')->count('amount.*.hidden'));
        $this->assertEquals(1, DB::table('items')->min('amount.*.hidden'));
        $this->assertEquals(35, DB::table('items')->max('amount.*.hidden'));
        $this->assertEquals(12, DB::table('items')->avg('amount.*.hidden'));
    }

    public function testAggregateGroupBy()
    {
        DB::table('users')->insert([
            ['name' => 'John Doe', 'role' => 'admin', 'score' => 1, 'active' => true],
            ['name' => 'Jane Doe', 'role' => 'admin', 'score' => 2, 'active' => true],
            ['name' => 'Robert Roe', 'role' => 'user', 'score' => 4],
        ]);

        $results = DB::table('users')->groupBy('role')->orderBy('role')->aggregateByGroup('count');
        $this->assertInstanceOf(LaravelCollection::class, $results);
        $this->assertEquals([(object) ['role' => 'admin', 'aggregate' => 2], (object) ['role' => 'user', 'aggregate' => 1]], $results->toArray());

        $results = DB::table('users')->groupBy('role')->orderBy('role')->aggregateByGroup('count', ['active']);
        $this->assertInstanceOf(LaravelCollection::class, $results);
        $this->assertEquals([(object) ['role' => 'admin', 'aggregate' => 1], (object) ['role' => 'user', 'aggregate' => 0]], $results->toArray());

        $results = DB::table('users')->groupBy('role')->orderBy('role')->aggregateByGroup('max', ['score']);
        $this->assertInstanceOf(LaravelCollection::class, $results);
        $this->assertEquals([(object) ['role' => 'admin', 'aggregate' => 2], (object) ['role' => 'user', 'aggregate' => 4]], $results->toArray());

        if (! method_exists(Builder::class, 'countByGroup')) {
            $this->markTestSkipped('*byGroup functions require Laravel v11.38+');
        }

        $results = DB::table('users')->groupBy('role')->orderBy('role')->countByGroup();
        $this->assertInstanceOf(LaravelCollection::class, $results);
        $this->assertEquals([(object) ['role' => 'admin', 'aggregate' => 2], (object) ['role' => 'user', 'aggregate' => 1]], $results->toArray());

        $results = DB::table('users')->groupBy('role')->orderBy('role')->maxByGroup('score');
        $this->assertInstanceOf(LaravelCollection::class, $results);
        $this->assertEquals([(object) ['role' => 'admin', 'aggregate' => 2], (object) ['role' => 'user', 'aggregate' => 4]], $results->toArray());

        $results = DB::table('users')->groupBy('role')->orderBy('role')->minByGroup('score');
        $this->assertInstanceOf(LaravelCollection::class, $results);
        $this->assertEquals([(object) ['role' => 'admin', 'aggregate' => 1], (object) ['role' => 'user', 'aggregate' => 4]], $results->toArray());

        $results = DB::table('users')->groupBy('role')->orderBy('role')->sumByGroup('score');
        $this->assertInstanceOf(LaravelCollection::class, $results);
        $this->assertEquals([(object) ['role' => 'admin', 'aggregate' => 3], (object) ['role' => 'user', 'aggregate' => 4]], $results->toArray());

        $results = DB::table('users')->groupBy('role')->orderBy('role')->avgByGroup('score');
        $this->assertInstanceOf(LaravelCollection::class, $results);
        $this->assertEquals([(object) ['role' => 'admin', 'aggregate' => 1.5], (object) ['role' => 'user', 'aggregate' => 4]], $results->toArray());
    }

    public function testAggregateByGroupException(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Aggregating by group requires zero or one columns.');

        DB::table('users')->aggregateByGroup('max', ['foo', 'bar']);
    }

    public function testUpdateWithUpsert()
    {
        DB::table('items')->where('name', 'knife')
            ->update(
                ['amount' => 1],
                ['upsert' => true],
            );

        $this->assertEquals(1, DB::table('items')->count());

        Item::where('name', 'spoon')
            ->update(
                ['amount' => 1],
                ['upsert' => true],
            );

        $this->assertEquals(2, DB::table('items')->count());
    }

    public function testUpsert()
    {
        /** @see DatabaseQueryBuilderTest::testUpsertMethod() */
        // Insert 2 documents
        $result = DB::table('users')->upsert([
            ['email' => 'foo', 'name' => 'bar'],
            ['name' => 'bar2', 'email' => 'foo2'],
        ], 'email', 'name');

        $this->assertSame(2, $result);
        $this->assertSame(2, DB::table('users')->count());
        $this->assertSame('bar', DB::table('users')->where('email', 'foo')->first()->name);

        // Update 1 document
        $result = DB::table('users')->upsert([
            ['email' => 'foo', 'name' => 'bar2'],
            ['name' => 'bar2', 'email' => 'foo2'],
        ], 'email', 'name');

        $this->assertSame(1, $result);
        $this->assertSame(2, DB::table('users')->count());
        $this->assertSame('bar2', DB::table('users')->where('email', 'foo')->first()->name);

        // If no update fields are specified, all fields are updated
        // Test single document update
        $result = DB::table('users')->upsert(['email' => 'foo', 'name' => 'bar3'], 'email');

        $this->assertSame(1, $result);
        $this->assertSame(2, DB::table('users')->count());
        $this->assertSame('bar3', DB::table('users')->where('email', 'foo')->first()->name);
    }

    public function testUpsertWithKeyedAndListedUpdateColumns(): void
    {
        $query = DB::table('users');

        self::assertSame(1, $query->upsert(
            [['email' => 'foo@example.com', 'name' => 'Original', 'role' => 'reader', 'note' => 'original note']],
            ['email'],
            ['name', 'active' => true, 'role' => null, 'label' => 'note'],
        ));

        $inserted = $query->first();
        self::assertObjectNotHasProperty('active', $inserted);
        self::assertSame('reader', $inserted->role);
        self::assertObjectNotHasProperty('label', $inserted);
        self::assertSame('Original', $inserted->name);

        self::assertSame(1, $query->upsert(
            [['email' => 'foo@example.com', 'name' => 'Changed', 'role' => 'reader', 'note' => 'changed note']],
            ['email'],
            ['name', 'active' => false, 'role' => 'editor', 'label' => 'note'],
        ));

        $updated = $query->sole();
        self::assertEquals($inserted->id, $updated->id);
        self::assertFalse($updated->active);
        self::assertSame('editor', $updated->role);
        self::assertSame('note', $updated->label);
        self::assertSame('Changed', $updated->name);
        self::assertSame('original note', $updated->note);
    }

    public function testUpsertBatchesKeyedUpdatesInInputOrder(): void
    {
        $query = DB::table('users');
        $query->insert(['email' => 'existing@example.com', 'role' => 'reader', 'note' => 'existing note']);
        $rows = [['email' => 'existing@example.com', 'name' => 'Updated', 'note' => 'ignored note']];
        for ($index = 1; $index < 999; $index++) {
            $rows[] = ['email' => $index . '@example.com', 'name' => 'First', 'note' => '$literal note'];
        }

        $rows[] = ['email' => '1@example.com', 'name' => 'Repeated', 'note' => 'ignored note'];

        DB::enableQueryLog();
        try {
            self::assertSame(1000, $query->upsert($rows, 'email', ['name', 'role' => '$editor']));
            self::assertCount(1, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }

        self::assertSame(999, $query->count());
        self::assertSame('$editor', (clone $query)->where('email', 'existing@example.com')->sole()->role);
        self::assertObjectNotHasProperty('role', (clone $query)->where('email', '2@example.com')->sole());

        $repeated = $query->where('email', '1@example.com')->sole();
        self::assertSame('$editor', $repeated->role);
        self::assertSame('Repeated', $repeated->name);
        self::assertSame('$literal note', $repeated->note);
    }

    public function testUpsertKeepsOrderWhenSomeRowsNeedModifierUpdates(): void
    {
        $query = DB::table('users');
        $rows = [
            ['email' => 'foo@example.com', 'name' => 'First', 'note' => 'first note'],
            ['email' => 'foo@example.com', 'name' => 'Second', 'profile.active' => true, 'note' => 'ignored note'],
            ['email' => 'foo@example.com', 'name' => 'Third', 'note' => 'ignored note'],
        ];

        self::assertSame(3, $query->upsert($rows, 'email', ['name', 'profile.active', 'role' => 'editor']));
        $row = $query->sole();
        self::assertSame('first note', $row->note);
        self::assertSame(['active' => true], $row->profile);
        self::assertSame('Third', $row->name);
    }

    #[TestWith(['address.country'])]
    #[TestWith(['address->country'])]
    public function testUpsertWithKeyedNestedUpdatePreservesSiblingFields(string $column): void
    {
        $query = DB::table('users');
        $values = ['email' => 'foo@example.com', 'address' => ['country' => 'Belgium', 'city' => 'Brussels']];
        $update = [$column => 'England'];

        self::assertSame(1, $query->upsert($values, 'email', $update));
        self::assertSame($values['address'], $query->sole()->address);

        $query->update(['address.city' => 'Ghent']);
        self::assertSame(1, $query->upsert($values, 'email', $update));
        self::assertSame(['country' => 'England', 'city' => 'Ghent'], $query->sole()->address);
    }

    public function testUpsertAcceptsTheIdAliasForAnExplicitPrimaryKeySelector(): void
    {
        $query = DB::table('users');
        $values = [['id' => 'user-id', 'name' => 'Original'], ['id' => 'user-id', 'name' => 'Changed']];

        self::assertSame(2, $query->upsert($values, '_id', ['name', '_id' => 'user-id']));

        $stored = $query->raw()->findOne();
        self::assertSame('user-id', $stored['_id']);
        self::assertArrayNotHasKey('id', $stored->getArrayCopy());
        self::assertSame('Changed', $stored['name']);
        self::assertSame(1, $query->count());
        self::assertSame(0, $query->upsert($values[1], '_id', ['name', '_id' => 'user-id']));
    }

    public function testUpsertPreservesExplicitStringIdEvenWhenAnObjectIdHasTheSameHexValue(): void
    {
        $query = DB::table('users');
        $objectId = new ObjectId();
        $stringId = (string) $objectId;
        $collection = $query->raw();
        $collection->insertMany([
            ['_id' => $stringId, 'name' => 'String'],
            ['_id' => $objectId, 'name' => 'ObjectId'],
        ]);

        self::assertSame(1, $query->upsert([['_id' => $stringId, 'name' => 'Updated']], '_id', ['name']));
        self::assertSame(1, $query->upsert([['name' => 'Updated']], 'name', ['_id' => $stringId, 'name' => 'Matched']));
        self::assertSame('Matched', $collection->findOne(['_id' => $stringId])['name']);
        self::assertSame('ObjectId', $collection->findOne(['_id' => $objectId])['name']);
        self::assertSame(2, $query->count());
    }

    public function testUpsertWithListedColumnsPreservesEmbeddedKeys(): void
    {
        $query = DB::table('users');
        $collection = $query->raw();
        $index = $collection->createIndex(['tenant' => 1], ['unique' => true]);

        try {
            $tenant = ['id' => 'sample-tenant'];
            $collection->insertOne(['tenant' => $tenant, 'name' => 'Original']);

            self::assertSame(1, $query->upsert([['tenant' => $tenant, 'name' => 'Updated']], 'tenant', ['name']));
            self::assertSame(1, $query->count());
            self::assertSame('Updated', $collection->findOne(['tenant' => $tenant])['name']);

            self::assertSame(1, $query->upsert([['tenant.id' => 'sample-tenant', 'name' => 'Matched by path']], 'tenant.id', ['name']));
            self::assertSame(1, $query->count());
            self::assertSame('Matched by path', $collection->findOne(['tenant' => $tenant])['name']);
        } finally {
            $collection->dropIndex($index);
        }
    }

    public function testUpsertWithLiteralIdIgnoresAnUnrelatedPrimaryKey(): void
    {
        $query = DB::table('users');
        $collection = $query->raw();
        $index = $collection->createIndex(['id' => 1], ['unique' => true]);

        try {
            $collection->insertMany([
                ['_id' => 'legacy', 'id' => 'sample-id', 'name' => 'Original'],
                ['_id' => 'sample-id', 'id' => 'other-id', 'name' => 'Canonical'],
            ]);

            self::assertSame(1, $query->upsert([['id' => 'sample-id', 'name' => 'Updated']], 'id', ['name']));
            self::assertSame('Updated', $collection->findOne(['_id' => 'legacy'])['name']);
            self::assertSame('Canonical', $collection->findOne(['_id' => 'sample-id'])['name']);

            self::assertSame(1, $query->upsert([['id' => 'new-id', 'name' => 'New']], 'id', ['name']));
            self::assertSame('New', $collection->findOne(['id' => 'new-id'])['name']);
            self::assertSame(3, $query->count());
        } finally {
            $collection->dropIndex($index);
        }
    }

    #[TestWith([['$ref' => 'items', '$id' => 'item']])]
    #[TestWith([['$kind' => 'local'], '5.0'])]
    public function testUpsertMatchesDocumentValuesInALiteralIdSelector(array $id, ?string $minimumVersion = null): void
    {
        if ($minimumVersion !== null && version_compare($this->getConnection('mongodb')->getServerVersion(), $minimumVersion, '<')) {
            self::markTestSkipped('Dollar-prefixed field names outside DBRefs require MongoDB 5.0.');
        }

        $query = DB::table('users');
        $collection = $query->raw();
        $collection->insertOne(['_id' => 'existing', 'id' => $id, 'name' => 'Original']);

        self::assertSame(1, $query->upsert(['id' => $id, 'name' => 'Listed'], 'id', ['name']));
        self::assertSame('Listed', $collection->findOne(['_id' => 'existing'])['name']);
        self::assertSame(1, $query->upsert(['id' => $id], 'id', ['name' => 'Keyed']));
        self::assertSame('Keyed', $collection->findOne(['_id' => 'existing'])['name']);
        self::assertSame(1, $query->count());
    }

    #[TestWith(['_id'])]
    #[TestWith(['id'])]
    public function testUpsertRejectsOperatorDocumentsForThePrimaryKey(string $field): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The value used as a document id or relation key cannot contain the MongoDB operator "$ne".');

        DB::table('users')->upsert([$field => ['$ne' => null], 'name' => 'Updated'], '_id', ['name']);
    }

    #[TestWith([['name']])]
    #[TestWith([['name', 'active' => true]])]
    public function testUpsertDoesNotMatchAPartialLegacySelector(array $update): void
    {
        $query = DB::table('users');
        $collection = $query->raw();
        $collection->insertMany([
            ['_id' => 'first', 'tenant' => 'acme', 'name' => 'First'],
            ['_id' => 'second', 'tenant' => 'acme', 'name' => 'Second'],
        ]);

        self::assertSame(1, $query->upsert(['id' => 'second', 'tenant' => 'acme', 'name' => 'Updated'], ['_id', 'tenant'], $update));
        self::assertSame('First', $collection->findOne(['_id' => 'first'])['name']);
        self::assertSame('Updated', $collection->findOne(['_id' => 'second'])['name']);
        self::assertSame(2, $query->count());
    }

    #[TestWith([['id', 'tenant'], ['_id' => 'second', 'tenant' => 'acme'], 'id'])]
    #[TestWith([['tenant.id'], ['tenant' => ['id' => 'acme']], 'tenant.id'])]
    public function testUpsertRejectsMissingSelectorFieldsBeforeWriting(array $selector, array $incompleteRow, string $missing): void
    {
        $query = DB::table('users');
        $query->raw()->insertOne(['_id' => 'first', 'id' => 'first', 'tenant' => ['id' => 'first'], 'name' => 'Original']);
        $firstRow = ['id' => 'first', 'tenant' => ['id' => 'first'], 'tenant.id' => 'first'];

        try {
            $query->upsert([$firstRow, $incompleteRow], $selector, ['name' => 'Wrong']);
            self::fail('The incomplete selector was accepted.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Missing upsert selector fields: ' . $missing, $e->getMessage());
        }

        self::assertSame('Original', $query->sole()->name);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testUpsertMatchesADateSelectorByItsBsonType(bool $keyed): void
    {
        $query = DB::table('users');
        $collection = $query->raw();
        $instant = new DateTimeImmutable('2026-01-01T12:00:00Z');
        $date = new UTCDateTime($instant);
        $collection->insertMany([
            ['_id' => 'document', 'key' => (object) [], 'name' => 'Document'],
            ['_id' => 'date', 'key' => $date, 'name' => 'Date'],
        ]);

        $update = $keyed ? ['name', 'active' => true] : ['name'];
        self::assertSame(1, $query->upsert(['key' => $keyed ? $instant : $date, 'name' => 'Updated'], 'key', $update));
        self::assertSame('Document', $collection->findOne(['_id' => 'document'])['name']);
        self::assertSame('Updated', $collection->findOne(['_id' => 'date'])['name']);
        self::assertSame(2, $query->count());
    }

    public function testListedUpsertPreservesLegacyDateSelectorEncoding(): void
    {
        $query = DB::table('users');
        $collection = $query->raw();
        $index = $collection->createIndex(['key' => 1], ['unique' => true]);
        $instant = new DateTimeImmutable('2026-01-01T12:00:00Z');

        try {
            // Older upserts handed the date straight to the driver, which stored an empty document.
            $collection->insertOne(['_id' => 'legacy', 'key' => (object) [], 'name' => 'Original']);

            self::assertSame(1, $query->upsert(['key' => $instant, 'name' => 'Updated'], 'key', ['name']));
            $stored = $collection->findOne(['_id' => 'legacy']);
            self::assertSame('Updated', $stored['name']);
            self::assertSame([], $stored['key']->getArrayCopy());
            self::assertSame(1, $query->count());
        } finally {
            $collection->dropIndex($index);
        }
    }

    #[TestWith(['kind'])]
    #[TestWith(['$kind'])]
    public function testListedAndKeyedUpsertsPreserveLiteralIdData(string $field): void
    {
        if ($field === '$kind' && version_compare($this->getConnection('mongodb')->getServerVersion(), '5.0', '<')) {
            self::markTestSkipped('Dollar-prefixed field names require MongoDB 5.0.');
        }

        $query = DB::table('users');
        $collection = $query->raw();
        $id = [$field => 'local'];

        self::assertSame(1, $query->upsert(['email' => 'list@example.com', 'id' => $id], 'email', ['id']));
        self::assertSame(1, $query->upsert(['email' => 'keyed@example.com', 'id' => $id], 'email', ['id' => 'matched']));
        foreach ($collection->find() as $row) {
            self::assertInstanceOf(ObjectId::class, $row['_id']);
            self::assertSame($id, $row['id']->getArrayCopy());
        }

        self::assertSame(1, $query->upsert(['email' => 'list@example.com'], 'email', ['id' => 'matched']));
        self::assertSame('matched', $collection->findOne(['email' => 'list@example.com'])['id']);
    }

    public function testKeyedUpsertDistinguishesNullFromMissingAndUndefinedSelectorFields(): void
    {
        $query = DB::table('users');
        $collection = $query->raw();
        $index = $collection->createIndex(['key' => 1], ['unique' => true, 'sparse' => true]);
        $collection->insertOne(['_id' => 'missing', 'name' => 'Missing']);
        $collection->insertOne(Document::fromJSON('{"_id": "undefined", "key": {"$undefined": true}, "name": "Undefined"}'));

        try {
            $row = ['key' => null, 'name' => 'Null'];
            self::assertSame(1, $query->upsert($row, 'key', ['name' => 'Matched']));
            self::assertSame('Null', $collection->findOne(['key' => ['$type' => 'null']])['name'] ?? null);
            self::assertSame(1, $query->upsert($row, 'key', ['name' => 'Matched']));
            self::assertSame('Matched', $collection->findOne(['key' => ['$type' => 'null']])['name']);
            self::assertSame('Missing', $collection->findOne(['_id' => 'missing'])['name']);
            self::assertSame('Undefined', $collection->findOne(['_id' => 'undefined'])['name']);
            self::assertSame(3, $query->count());
        } finally {
            $collection->dropIndex($index);
        }
    }

    public function testKeyedUpsertMatchesARegexAsLiteralBson(): void
    {
        $query = DB::table('users');
        $collection = $query->raw();
        $regex = new Regex('^example');
        $collection->insertMany([
            ['_id' => 'string', 'key' => 'example value', 'name' => 'String'],
            ['_id' => 'regex', 'key' => $regex, 'name' => 'Regex'],
        ]);

        self::assertSame(1, $query->upsert(['key' => $regex], 'key', ['name' => 'Matched']));
        self::assertSame('Matched', $collection->findOne(['_id' => 'regex'])['name']);
        self::assertSame('String', $collection->findOne(['_id' => 'string'])['name']);
        self::assertSame(2, $query->count());
    }

    #[TestWith([['label->text']])]
    #[TestWith([['label->text', 'active' => true]])]
    public function testUpsertPreservesLiteralListedArrowFieldNames(array $update): void
    {
        $query = DB::table('users');
        $collection = $query->raw();
        $collection->insertOne(['code->value' => 'key', 'label->text' => 'Original', 'label' => ['text' => 'Nested']]);

        self::assertSame(1, $query->upsert(['code->value' => 'key', 'label->text' => 'Updated'], 'code->value', $update));
        $stored = $collection->findOne(['code->value' => 'key']);
        self::assertSame('Updated', $stored['label->text']);
        self::assertSame('Nested', $stored['label']['text']);
        self::assertSame(1, $query->count());
    }

    public function testUpsertBatchesListedIdUpdatesWithoutReadCommands(): void
    {
        $query = DB::table('users');
        $rows = [];
        for ($index = 0; $index < 1000; $index++) {
            $rows[] = ['id' => 'raw-' . $index, 'name' => 'Original'];
        }

        DB::enableQueryLog();
        try {
            self::assertSame(1000, $query->upsert($rows, 'id', ['name']));
            self::assertCount(1, DB::getQueryLog());
            DB::flushQueryLog();

            self::assertSame(0, $query->upsert([['id' => 'raw-0', 'name' => 'Ignored']], 'id', []));
            self::assertCount(1, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }

        self::assertSame('Original', $query->raw()->findOne(['id' => 'raw-0'])['name']);
        self::assertSame(1000, $query->count());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testListedAndKeyedUpsertsShareTheLiteralIdIndex(bool $keyedFirst): void
    {
        $query = DB::table('users');
        $collection = $query->raw();
        $index = $collection->createIndex(['id' => 1], ['unique' => true]);
        $listed = ['name'];
        $keyed = ['name', 'active' => true];

        try {
            self::assertSame(1, $query->upsert(['id' => 'shared', 'name' => 'Original'], 'id', $keyedFirst ? $keyed : $listed));
            self::assertSame('Original', $collection->findOne(['id' => 'shared'])['name']);
            self::assertSame(1, $query->upsert(['id' => 'shared', 'name' => 'Updated'], 'id', $keyedFirst ? $listed : $keyed));
            self::assertSame('Updated', $collection->findOne(['id' => 'shared'])['name']);
            self::assertSame(1, $query->count());
        } finally {
            $collection->dropIndex($index);
        }
    }

    #[TestWith(['tenant.id'])]
    #[TestWith(['tenant->id'])]
    public function testKeyedUpsertUpdatesTheLegacyEmbeddedSelectorPath(string $column): void
    {
        $query = DB::table('users');
        $collection = $query->raw();
        $collection->insertOne(['tenant' => ['id' => 'old', 'name' => 'Acme']]);

        self::assertSame(1, $query->upsert(['tenant.id' => 'old'], 'tenant.id', [$column => 'new']));
        self::assertSame(0, $collection->countDocuments(['tenant.id' => 'old']));
        $row = $collection->findOne(['tenant.id' => 'new']);
        self::assertSame(['id' => 'new', 'name' => 'Acme'], $row['tenant']->getArrayCopy());
    }

    public function testKeyedUpsertMatchesLegacyEmbeddedKeys(): void
    {
        $query = DB::table('users');
        $tenant = ['id' => 'sample-tenant'];
        $query->raw()->insertOne(['tenant' => $tenant, 'name' => 'Original']);

        self::assertSame(1, $query->upsert(
            [['tenant' => $tenant, 'profile.active' => true]],
            'tenant',
            ['profile.active', 'tenant.id' => 'updated-tenant', 'name' => 'Updated'],
        ));
        self::assertSame(1, $query->count());
        $row = $query->raw()->findOne();
        self::assertSame('Updated', $row['name']);
        self::assertTrue($row['profile']['active']);
        self::assertSame(['id' => 'updated-tenant'], $row['tenant']->getArrayCopy());
    }

    #[TestWith(['id'])]
    #[TestWith(['_id'])]
    public function testListedAndKeyedUpsertsPreserveEmbeddedSelectorBson(string $idField): void
    {
        $query = DB::table('users');
        $collection = $query->raw();
        $index = $collection->createIndex(['tenant' => 1], ['unique' => true]);
        $tenant = [$idField => 'sample', 'region' => 'be'];

        try {
            self::assertSame(1, $query->upsert(['tenant' => $tenant, 'name' => 'Original'], 'tenant', ['name' => 'Keyed']));
            $storedTenant = $collection->findOne()['tenant']->getArrayCopy();
            self::assertSame($tenant, $storedTenant);
            self::assertSame(1, $query->upsert(['tenant' => $storedTenant, 'name' => 'Listed'], 'tenant', ['name']));
            self::assertSame(1, $query->upsert(['tenant' => $storedTenant], 'tenant', ['name' => 'Keyed']));
            self::assertSame('Keyed', $collection->findOne(['tenant' => $tenant])['name']);
            self::assertSame(1, $query->count());
        } finally {
            $collection->dropIndex($index);
        }
    }

    public function testKeyedUpsertProjectsListedFieldsExactlyWithCaseInsensitiveCollation(): void
    {
        $database = DB::connection('mongodb')->getDatabase();
        $database->createCollection('case_insensitive_upserts', ['collation' => ['locale' => 'en', 'strength' => 2]]);

        try {
            $query = DB::table('case_insensitive_upserts');
            $query->insert(['email' => 'foo@example.com', 'title' => 'Old title', 'TITLE' => 'Keep this']);

            self::assertSame(1, $query->upsert(
                [['email' => 'foo@example.com', 'title' => 'New title', 'TITLE' => 'Insert only']],
                'email',
                ['title', 'role' => 'editor'],
            ));
            $row = $query->sole();
            self::assertSame('New title', $row->title);
            self::assertSame('Keep this', $row->TITLE);
        } finally {
            $database->dropCollection('case_insensitive_upserts');
        }
    }

    public function testUpsertWithKeyedColumnsEncodesLargeListedValuesOnce(): void
    {
        $query = DB::table('users');
        $payload = new Binary(str_repeat('x', 9 * 1024 * 1024), Binary::TYPE_GENERIC);
        $row = ['email' => 'foo@example.com', 'payload' => $payload];
        $update = ['payload', 'role' => 'editor'];

        self::assertSame(1, $query->upsert([$row], 'email', $update));
        $query->update(['payload' => null]);
        self::assertSame(1, $query->upsert([$row], 'email', $update));
        $stored = $query->sole();
        self::assertEquals($payload, $stored->payload);
        self::assertSame('editor', $stored->role);
    }

    public function testKeyedUpsertFallsBackWhenBothBranchesExceedTheBsonLimitTogether(): void
    {
        $query = DB::table('users');
        $insert = new Binary(str_repeat('a', 9 * 1024 * 1024), Binary::TYPE_GENERIC);
        $update = new Binary(str_repeat('b', 9 * 1024 * 1024), Binary::TYPE_GENERIC);
        $row = ['email' => 'foo@example.com', 'payload' => $insert];

        self::assertSame(1, $query->upsert([$row], 'email', ['payload' => $update]));
        self::assertEquals($insert, $query->sole()->payload);
        self::assertSame(1, $query->upsert([$row], 'email', ['payload' => $update]));
        self::assertEquals($update, $query->sole()->payload);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testKeyedUpsertSendsTheSameBsonItMeasured(bool $oversizedPipeline): void
    {
        $query = DB::table('users');
        $insertedValue = $oversizedPipeline ? str_repeat('a', 9 * 1024 * 1024) : 'first';
        $fixedValue = $oversizedPipeline ? str_repeat('b', 9 * 1024 * 1024) : 'fixed';
        $payload = new class ($insertedValue) implements Serializable {
            public int $calls = 0;

            public function __construct(private readonly string $firstValue)
            {
            }

            public function bsonSerialize(): array
            {
                return ['value' => ++$this->calls === 1 ? $this->firstValue : str_repeat('x', 16 * 1024 * 1024)];
            }
        };

        self::assertSame(1, $query->upsert(['email' => 'foo@example.com', 'payload' => $payload], 'email', ['payload' => $fixedValue]));
        self::assertSame(1, $payload->calls);
        self::assertSame(['value' => $insertedValue], $query->sole()->payload);
    }

    #[TestWith([[]])]
    #[TestWith([''])]
    public function testUpsertWithEmptyValuesSkipsUniqueColumnValidation(array|string $uniqueBy): void
    {
        self::assertSame(0, DB::table('users')->upsert([], $uniqueBy));
    }

    #[TestWith([[]])]
    #[TestWith([''])]
    public function testUpsertWithEmptyUniqueColumnsUsesAnEmptyFilter(array|string $uniqueBy): void
    {
        $query = DB::table('users');

        self::assertSame(1, $query->upsert([['name' => 'New user']], $uniqueBy, ['name' => 'Matched user']));
        self::assertSame('New user', $query->sole()->name);
        self::assertSame(1, $query->upsert([['name' => 'Another user']], $uniqueBy, ['name' => 'Matched user']));
        self::assertSame('Matched user', $query->sole()->name);
    }

    public function testUpsertWithEmptyUpdateColumnsOnlyInsertsMissingDocuments(): void
    {
        $query = DB::table('users');

        self::assertSame(1, $query->upsert([['email' => 'foo@example.com', 'name' => 'Original']], 'email', []));
        self::assertSame(0, $query->upsert([['email' => 'foo@example.com', 'name' => 'Changed']], 'email', []));
        self::assertSame('Original', $query->sole()->name);
    }

    public function testUpsertRejectsQueryExpressionsAsFixedValues(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Upsert update values cannot be query expressions.');

        DB::table('users')->upsert([['email' => 'foo@example.com']], 'email', ['score' => DB::raw('score + 1')]);
    }

    #[TestWith([['name' => 'Fixed', 'name'], 'name'])]
    #[TestWith([['profile.active', 'profile->active' => true], 'profile.active'])]
    public function testUpsertRejectsColumnsThatAreBothListedAndAssigned(array $update, string $column): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Upsert columns cannot be both listed and assigned: ' . $column);

        DB::table('users')->upsert(['email' => 'foo@example.com'], 'email', $update);
    }

    public function testUnset()
    {
        $id1 = DB::table('users')->insertGetId(['name' => 'John Doe', 'note1' => 'ABC', 'note2' => 'DEF']);
        $id2 = DB::table('users')->insertGetId(['name' => 'Jane Doe', 'note1' => 'ABC', 'note2' => 'DEF']);

        DB::table('users')->where('name', 'John Doe')->unset('note1');

        $user1 = DB::table('users')->find($id1);
        $user2 = DB::table('users')->find($id2);

        $this->assertObjectNotHasProperty('note1', $user1);
        $this->assertObjectHasProperty('note2', $user1);
        $this->assertObjectHasProperty('note1', $user2);
        $this->assertObjectHasProperty('note2', $user2);

        DB::table('users')->where('name', 'Jane Doe')->unset(['note1', 'note2']);

        $user2 = DB::table('users')->find($id2);
        $this->assertObjectNotHasProperty('note1', $user2);
        $this->assertObjectNotHasProperty('note2', $user2);
    }

    public function testUpdateSubdocument()
    {
        $id = DB::table('users')->insertGetId(['name' => 'John Doe', 'address' => ['country' => 'Belgium']]);

        DB::table('users')->where('id', $id)->update(['address.country' => 'England']);

        $check = DB::table('users')->find($id);
        $this->assertEquals('England', $check->address['country']);
    }

    public function testDates()
    {
        DB::table('users')->insert([
            ['name' => 'John Doe', 'birthday' => Date::parse('1980-01-01 00:00:00')],
            ['name' => 'Robert Roe', 'birthday' => Date::parse('1982-01-01 00:00:00')],
            ['name' => 'Mark Moe', 'birthday' => Date::parse('1983-01-01 00:00:00.1')],
            ['name' => 'Frank White', 'birthday' => Date::parse('1975-01-01 12:12:12.1')],
        ]);

        $user = DB::table('users')
            ->where('birthday', Date::parse('1980-01-01 00:00:00'))
            ->first();
        $this->assertEquals('John Doe', $user->name);

        $user = DB::table('users')
            ->where('birthday', Date::parse('1975-01-01 12:12:12.1'))
            ->first();

        $this->assertEquals('Frank White', $user->name);
        $this->assertInstanceOf(Carbon::class, $user->birthday);
        $this->assertSame('1975-01-01 12:12:12.100000', $user->birthday->format('Y-m-d H:i:s.u'));

        $user = DB::table('users')->where('birthday', '=', new DateTime('1980-01-01 00:00:00'))->first();
        $this->assertEquals('John Doe', $user->name);
        $this->assertInstanceOf(Carbon::class, $user->birthday);
        $this->assertSame('1980-01-01 00:00:00.000000', $user->birthday->format('Y-m-d H:i:s.u'));

        $start = new UTCDateTime(new DateTime('1950-01-01 00:00:00'));
        $stop  = new UTCDateTime(new DateTime('1981-01-01 00:00:00'));

        $users = DB::table('users')->whereBetween('birthday', [$start, $stop])->get();
        $this->assertCount(2, $users);
    }

    public function testImmutableDates()
    {
        DB::table('users')->insert([
            ['name' => 'John Doe', 'birthday' => new UTCDateTime(Date::parse('1980-01-01 00:00:00'))],
            ['name' => 'Robert Roe', 'birthday' => new UTCDateTime(Date::parse('1982-01-01 00:00:00'))],
        ]);

        $users = DB::table('users')->where('birthday', '=', new DateTimeImmutable('1980-01-01 00:00:00'))->get();
        $this->assertCount(1, $users);

        $users = DB::table('users')->where('birthday', new DateTimeImmutable('1980-01-01 00:00:00'))->get();
        $this->assertCount(1, $users);

        $users = DB::table('users')->whereIn('birthday', [
            new DateTimeImmutable('1980-01-01 00:00:00'),
            new DateTimeImmutable('1982-01-01 00:00:00'),
        ])->get();
        $this->assertCount(2, $users);

        $users = DB::table('users')->whereBetween('birthday', [
            new DateTimeImmutable('1979-01-01 00:00:00'),
            new DateTimeImmutable('1983-01-01 00:00:00'),
        ])->get();

        $this->assertCount(2, $users);
    }

    public function testOperators()
    {
        DB::table('users')->insert([
            ['name' => 'John Doe', 'age' => 30],
            ['name' => 'Jane Doe'],
            ['name' => 'Robert Roe', 'age' => 'thirty-one'],
        ]);

        $results = DB::table('users')->where('age', 'exists', true)->get();
        $this->assertCount(2, $results);
        $resultsNames = [$results[0]->name, $results[1]->name];
        $this->assertContains('John Doe', $resultsNames);
        $this->assertContains('Robert Roe', $resultsNames);

        $results = DB::table('users')->where('age', 'exists', false)->get();
        $this->assertCount(1, $results);
        $this->assertEquals('Jane Doe', $results[0]->name);

        $results = DB::table('users')->where('age', 'type', 2)->get();
        $this->assertCount(1, $results);
        $this->assertEquals('Robert Roe', $results[0]->name);

        $results = DB::table('users')->where('age', 'mod', [15, 0])->get();
        $this->assertCount(1, $results);
        $this->assertEquals('John Doe', $results[0]->name);

        $results = DB::table('users')->where('age', 'mod', [29, 1])->get();
        $this->assertCount(1, $results);
        $this->assertEquals('John Doe', $results[0]->name);

        $results = DB::table('users')->where('age', 'mod', [14, 0])->get();
        $this->assertCount(0, $results);

        DB::table('items')->insert([
            ['name' => 'fork', 'tags' => ['sharp', 'pointy']],
            ['name' => 'spork', 'tags' => ['sharp', 'pointy', 'round', 'bowl']],
            ['name' => 'spoon', 'tags' => ['round', 'bowl']],
        ]);

        $results = DB::table('items')->where('tags', 'all', ['sharp', 'pointy'])->get();
        $this->assertCount(2, $results);

        $results = DB::table('items')->where('tags', 'all', ['sharp', 'round'])->get();
        $this->assertCount(1, $results);

        $results = DB::table('items')->where('tags', 'size', 2)->get();
        $this->assertCount(2, $results);

        $results = DB::table('items')->where('tags', '$size', 2)->get();
        $this->assertCount(2, $results);

        $results = DB::table('items')->where('tags', 'size', 3)->get();
        $this->assertCount(0, $results);

        $results = DB::table('items')->where('tags', 'size', 4)->get();
        $this->assertCount(1, $results);

        $regex   = new Regex('.*doe', 'i');
        $results = DB::table('users')->where('name', 'regex', $regex)->get();
        $this->assertCount(2, $results);

        $regex   = new Regex('.*doe', 'i');
        $results = DB::table('users')->where('name', 'regexp', $regex)->get();
        $this->assertCount(2, $results);

        $results = DB::table('users')->where('name', 'REGEX', $regex)->get();
        $this->assertCount(2, $results);

        $results = DB::table('users')->where('name', 'regexp', '/.*doe/i')->get();
        $this->assertCount(2, $results);

        $results = DB::table('users')->where('name', 'not regexp', '/.*doe/i')->get();
        $this->assertCount(1, $results);

        DB::table('users')->insert([
            [
                'name' => 'John Doe',
                'addresses' => [
                    ['city' => 'Ghent'],
                    ['city' => 'Paris'],
                ],
            ],
            [
                'name' => 'Jane Doe',
                'addresses' => [
                    ['city' => 'Brussels'],
                    ['city' => 'Paris'],
                ],
            ],
        ]);

        $users = DB::table('users')->where('addresses', 'elemMatch', ['city' => 'Brussels'])->get();
        $this->assertCount(1, $users);
        $this->assertEquals('Jane Doe', $users[0]->name);
    }

    public function testIncrement()
    {
        DB::table('users')->insert([
            ['name' => 'John Doe', 'age' => 30, 'note' => 'adult'],
            ['name' => 'Jane Doe', 'age' => 10, 'note' => 'minor'],
            ['name' => 'Robert Roe', 'age' => null],
            ['name' => 'Mark Moe'],
        ]);

        $user = DB::table('users')->where('name', 'John Doe')->first();
        $this->assertEquals(30, $user->age);

        DB::table('users')->where('name', 'John Doe')->increment('age');
        $user = DB::table('users')->where('name', 'John Doe')->first();
        $this->assertEquals(31, $user->age);

        DB::table('users')->where('name', 'John Doe')->decrement('age');
        $user = DB::table('users')->where('name', 'John Doe')->first();
        $this->assertEquals(30, $user->age);

        DB::table('users')->where('name', 'John Doe')->increment('age', 5);
        $user = DB::table('users')->where('name', 'John Doe')->first();
        $this->assertEquals(35, $user->age);

        DB::table('users')->where('name', 'John Doe')->decrement('age', 5);
        $user = DB::table('users')->where('name', 'John Doe')->first();
        $this->assertEquals(30, $user->age);

        DB::table('users')->where('name', 'Jane Doe')->increment('age', 10, ['note' => 'adult']);
        $user = DB::table('users')->where('name', 'Jane Doe')->first();
        $this->assertEquals(20, $user->age);
        $this->assertEquals('adult', $user->note);

        DB::table('users')->where('name', 'John Doe')->decrement('age', 20, ['note' => 'minor']);
        $user = DB::table('users')->where('name', 'John Doe')->first();
        $this->assertEquals(10, $user->age);
        $this->assertEquals('minor', $user->note);

        DB::table('users')->increment('age');
        $user = DB::table('users')->where('name', 'John Doe')->first();
        $this->assertEquals(11, $user->age);
        $user = DB::table('users')->where('name', 'Jane Doe')->first();
        $this->assertEquals(21, $user->age);
        $user = DB::table('users')->where('name', 'Robert Roe')->first();
        $this->assertNull($user->age);
        $user = DB::table('users')->where('name', 'Mark Moe')->first();
        $this->assertEquals(1, $user->age);
    }

    public function testMultiplyAndDivide()
    {
        DB::table('users')->insert([
            ['name' => 'John Doe', 'salary' => 88000, 'note' => 'senior'],
            ['name' => 'Jane Doe', 'salary' => 64000, 'note' => 'junior'],
            ['name' => 'Robert Roe', 'salary' => null],
            ['name' => 'Mark Moe'],
        ]);

        $user = DB::table('users')->where('name', 'John Doe')->first();
        $this->assertEquals(88000, $user->salary);

        DB::table('users')->where('name', 'John Doe')->multiply('salary', 1);
        $user = DB::table('users')->where('name', 'John Doe')->first();
        $this->assertEquals(88000, $user->salary);

        DB::table('users')->where('name', 'John Doe')->divide('salary', 1);
        $user = DB::table('users')->where('name', 'John Doe')->first();
        $this->assertEquals(88000, $user->salary);

        DB::table('users')->where('name', 'John Doe')->multiply('salary', 2);
        $user = DB::table('users')->where('name', 'John Doe')->first();
        $this->assertEquals(176000, $user->salary);

        DB::table('users')->where('name', 'John Doe')->divide('salary', 2);
        $user = DB::table('users')->where('name', 'John Doe')->first();
        $this->assertEquals(88000, $user->salary);

        DB::table('users')->where('name', 'Jane Doe')->multiply('salary', 10, ['note' => 'senior']);
        $user = DB::table('users')->where('name', 'Jane Doe')->first();
        $this->assertEquals(640000, $user->salary);
        $this->assertEquals('senior', $user->note);

        DB::table('users')->where('name', 'John Doe')->divide('salary', 2, ['note' => 'junior']);
        $user = DB::table('users')->where('name', 'John Doe')->first();
        $this->assertEquals(44000, $user->salary);
        $this->assertEquals('junior', $user->note);

        DB::table('users')->multiply('salary', 1);
        $user = DB::table('users')->where('name', 'John Doe')->first();
        $this->assertEquals(44000, $user->salary);
        $user = DB::table('users')->where('name', 'Jane Doe')->first();
        $this->assertEquals(640000, $user->salary);
        $user = DB::table('users')->where('name', 'Robert Roe')->first();
        $this->assertNull($user->salary);
        $user = DB::table('users')->where('name', 'Mark Moe')->first();
        $this->assertFalse(isset($user->salary));
    }

    public function testProjections()
    {
        DB::table('items')->insert([
            ['name' => 'fork', 'tags' => ['sharp', 'pointy']],
            ['name' => 'spork', 'tags' => ['sharp', 'pointy', 'round', 'bowl']],
            ['name' => 'spoon', 'tags' => ['round', 'bowl']],
        ]);

        $results = DB::table('items')->project(['tags' => ['$slice' => 1]])->get();

        foreach ($results as $result) {
            $this->assertEquals(1, count($result->tags));
        }
    }

    public function testValue()
    {
        DB::table('books')->insert([
            ['title' => 'Moby-Dick', 'author' => ['first_name' => 'Herman', 'last_name' => 'Melville']],
        ]);

        $this->assertEquals('Moby-Dick', DB::table('books')->value('title'));
        $this->assertEquals(['first_name' => 'Herman', 'last_name' => 'Melville'], DB::table('books')
            ->value('author'));
        $this->assertEquals('Herman', DB::table('books')->value('author.first_name'));
        $this->assertEquals('Melville', DB::table('books')->value('author.last_name'));
    }

    public function testHintOptions()
    {
        DB::table('items')->insert([
            ['name' => 'fork', 'tags' => ['sharp', 'pointy']],
            ['name' => 'spork', 'tags' => ['sharp', 'pointy', 'round', 'bowl']],
            ['name' => 'spoon', 'tags' => ['round', 'bowl']],
        ]);

        $results = DB::table('items')->hint(['$natural' => -1])->get();

        $this->assertEquals('spoon', $results[0]->name);
        $this->assertEquals('spork', $results[1]->name);
        $this->assertEquals('fork', $results[2]->name);

        $results = DB::table('items')->hint(['$natural' => 1])->get();

        $this->assertEquals('spoon', $results[2]->name);
        $this->assertEquals('spork', $results[1]->name);
        $this->assertEquals('fork', $results[0]->name);
    }

    public function testCursor()
    {
        $data = [
            ['name' => 'fork', 'tags' => ['sharp', 'pointy']],
            ['name' => 'spork', 'tags' => ['sharp', 'pointy', 'round', 'bowl']],
            ['name' => 'spoon', 'tags' => ['round', 'bowl']],
        ];
        DB::table('items')->insert($data);

        $results = DB::table('items')->orderBy('id', 'asc')->cursor();

        $this->assertInstanceOf(LazyCollection::class, $results);
        foreach ($results as $i => $result) {
            $this->assertEquals($data[$i]['name'], $result->name);
        }
    }

    public function testStringableColumn()
    {
        DB::table('users')->insert([
            ['name' => 'Jane Doe', 'age' => 36, 'birthday' => new UTCDateTime(new DateTime('1987-01-01 00:00:00'))],
            ['name' => 'John Doe', 'age' => 28, 'birthday' => new UTCDateTime(new DateTime('1995-01-01 00:00:00'))],
        ]);

        $nameColumn = Str::of('name');
        $this->assertInstanceOf(Stringable::class, $nameColumn, 'Ensure we are testing the feature with a Stringable instance');

        $user = DB::table('users')->where($nameColumn, 'John Doe')->first();
        $this->assertEquals('John Doe', $user->name);

        // Test this other document to be sure this is not a random success to data order
        $user = DB::table('users')->where($nameColumn, 'Jane Doe')->orderBy('natural')->first();
        $this->assertEquals('Jane Doe', $user->name);

        // With an operator
        $user = DB::table('users')->where($nameColumn, '!=', 'Jane Doe')->first();
        $this->assertEquals('John Doe', $user->name);

        // whereIn and whereNotIn
        $user = DB::table('users')->whereIn($nameColumn, ['John Doe'])->first();
        $this->assertEquals('John Doe', $user->name);

        $user = DB::table('users')->whereNotIn($nameColumn, ['John Doe'])->first();
        $this->assertEquals('Jane Doe', $user->name);

        $ageColumn = Str::of('age');
        // whereBetween and whereNotBetween
        $user = DB::table('users')->whereBetween($ageColumn, [30, 40])->first();
        $this->assertEquals('Jane Doe', $user->name);

        // whereBetween and whereNotBetween
        $user = DB::table('users')->whereNotBetween($ageColumn, [30, 40])->first();
        $this->assertEquals('John Doe', $user->name);

        $birthdayColumn = Str::of('birthday');
        // whereDate
        $user = DB::table('users')->whereDate($birthdayColumn, '1995-01-01')->first();
        $this->assertEquals('John Doe', $user->name);

        $user = DB::table('users')->whereDate($birthdayColumn, '<', '1990-01-01')
            ->orderBy($birthdayColumn, 'desc')->first();
        $this->assertEquals('Jane Doe', $user->name);

        $user = DB::table('users')->whereDate($birthdayColumn, '>', '1990-01-01')
            ->orderBy($birthdayColumn, 'asc')->first();
        $this->assertEquals('John Doe', $user->name);

        $user = DB::table('users')->whereDate($birthdayColumn, '!=', '1987-01-01')->first();
        $this->assertEquals('John Doe', $user->name);

        // increment
        DB::table('users')->where($ageColumn, 28)->increment($ageColumn, 1);
        $user = DB::table('users')->where($ageColumn, 29)->first();
        $this->assertEquals('John Doe', $user->name);
    }

    public function testIncrementEach()
    {
        DB::table('users')->insert([
            ['name' => 'John Doe', 'age' => 30, 'note' => 5],
            ['name' => 'Jane Doe', 'age' => 10, 'note' => 6],
            ['name' => 'Robert Roe', 'age' => null],
        ]);

        DB::table('users')->incrementEach([
            'age' => 1,
            'note' => 2,
        ]);
        $user = DB::table('users')->where('name', 'John Doe')->first();
        $this->assertEquals(31, $user->age);
        $this->assertEquals(7, $user->note);

        $user = DB::table('users')->where('name', 'Jane Doe')->first();
        $this->assertEquals(11, $user->age);
        $this->assertEquals(8, $user->note);

        $user = DB::table('users')->where('name', 'Robert Roe')->first();
        $this->assertSame(1, $user->age);
        $this->assertSame(2, $user->note);

        DB::table('users')->where('name', 'Jane Doe')->incrementEach([
            'age' => 1,
            'note' => 2,
        ], ['extra' => 'foo']);

        $user = DB::table('users')->where('name', 'Jane Doe')->first();
        $this->assertEquals(12, $user->age);
        $this->assertEquals(10, $user->note);
        $this->assertEquals('foo', $user->extra);

        $user = DB::table('users')->where('name', 'John Doe')->first();
        $this->assertEquals(31, $user->age);
        $this->assertEquals(7, $user->note);
        $this->assertObjectNotHasProperty('extra', $user);

        DB::table('users')->decrementEach([
            'age' => 1,
            'note' => 2,
        ], ['extra' => 'foo']);

        $user = DB::table('users')->where('name', 'John Doe')->first();
        $this->assertEquals(30, $user->age);
        $this->assertEquals(5, $user->note);
        $this->assertEquals('foo', $user->extra);
    }

    public function testIncrementEachStoresExtraValues(): void
    {
        DB::table('users')->insert(['name' => 'John Doe', 'age' => 30]);

        DB::table('users')->incrementEach(['age' => 1], ['note' => 'John Doe', 'meta' => ['draft' => true]]);

        $user = DB::table('users')->where('name', 'John Doe')->first();
        $this->assertSame(31, $user->age);
        $this->assertSame('John Doe', $user->note);
        $this->assertSame(['draft' => true], (array) $user->meta);
    }

    #[TestWith(['$name'])]
    #[TestWith(['$$ROOT'])]
    #[TestWith([['$ne' => 1]])]
    #[TestWith([['a', '$name']])]
    #[TestWith([['a' => ['b' => '$c']]])]
    public function testIncrementEachRejectsExpressionValues(mixed $value): void
    {
        $this->assertIncrementEachRejects($value);
    }

    public static function objectExpressionValues(): iterable
    {
        yield 'stdClass operator' => [(object) ['$concat' => ['$secret', '']]];
        yield 'stdClass string' => [(object) ['a' => '$secret']];
        yield 'nested stdClass' => [['a' => (object) ['$ne' => 1]]];
        yield 'BSON document' => [Document::fromPHP(['$concat' => ['$secret', '']])];
        yield 'nested BSON document' => [['a' => Document::fromPHP(['b' => '$secret'])]];
        yield 'BSON array' => [PackedArray::fromPHP(['$secret'])];
        yield 'serializable' => [self::serializableOperatorDocument()];
        yield 'plain object' => [self::plainObjectWithFieldPath()];
        yield 'nested plain object' => [['a' => self::plainObjectWithFieldPath()]];
    }

    private static function plainObjectWithFieldPath(): object
    {
        return new class () {
            public string $note = '$secret';
        };
    }

    private static function serializableOperatorDocument(): Serializable
    {
        return new class () implements Serializable {
            /** @return array<string, mixed> */
            public function bsonSerialize(): array
            {
                return ['$concat' => ['$secret', '']];
            }
        };
    }

    public function testIncrementEachStoresBsonTypesAndPlainObjectsWithoutExpressions(): void
    {
        $id = new ObjectId();
        $when = new UTCDateTime();
        DB::table('users')->insert(['name' => 'John Doe', 'age' => 30]);

        DB::table('users')->incrementEach(['age' => 1], [
            'ref' => $id,
            'at' => $when,
            'meta' => (object) ['draft' => true],
        ]);

        $user = DB::table('users')->where('name', 'John Doe')->first();
        $this->assertSame(31, $user->age);
        $this->assertEquals($id, $user->ref);
        $this->assertSame($when->toDateTime()->format('Uv'), $user->at->format('Uv'));
        $this->assertSame(['draft' => true], (array) $user->meta);
    }

    #[DataProvider('objectExpressionValues')]
    public function testIncrementEachRejectsObjectExpressionValues(mixed $value): void
    {
        $this->assertIncrementEachRejects($value);
    }

    private function assertIncrementEachRejects(mixed $value): void
    {
        DB::table('users')->insert(['name' => 'John Doe', 'age' => 30, 'secret' => 'TOP-SECRET']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The value of the extra column "note" cannot contain a MongoDB operator or a "$"-prefixed string.');

        DB::table('users')->incrementEach(['age' => 1], ['note' => $value]);
    }

    #[TestWith(['$name'])]
    #[TestWith([['$ne' => 1]])]
    public function testDecrementEachRejectsExpressionValues(mixed $value): void
    {
        DB::table('users')->insert(['name' => 'John Doe', 'age' => 30, 'secret' => 'TOP-SECRET']);

        $this->expectException(InvalidArgumentException::class);

        DB::table('users')->decrementEach(['age' => 1], ['note' => $value]);
    }

    #[TestWith(['id', 'id'])]
    #[TestWith(['id', '_id'])]
    #[TestWith(['_id', 'id'])]
    #[TestWith(['_id', '_id'])]
    public function testIdAlias($insertId, $queryId): void
    {
        DB::table('items')->insert([$insertId => 'abc', 'name' => 'Karting']);
        $item = DB::table('items')->where($queryId, '=', 'abc')->first();
        $this->assertNotNull($item);
        $this->assertSame('abc', $item->id);
        $this->assertSame('Karting', $item->name);

        DB::table('items')->where($insertId, '=', 'abc')->update(['name' => 'Bike']);
        $item = DB::table('items')->where($queryId, '=', 'abc')->first();
        $this->assertSame('Bike', $item->name);

        $result = DB::table('items')->where($queryId, '=', 'abc')->delete();
        $this->assertSame(1, $result);
    }
}
