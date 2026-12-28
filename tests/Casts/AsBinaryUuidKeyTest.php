<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Tests\Casts;

use Generator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use MongoDB\BSON\Binary;
use MongoDB\Laravel\Tests\Models\IdIsAsBinaryUuid;
use MongoDB\Laravel\Tests\Models\IdIsBinaryUuid;
use MongoDB\Laravel\Tests\Models\OwnerOfBinaryUuidAddresses;
use MongoDB\Laravel\Tests\Models\User;
use MongoDB\Laravel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

use function hex2bin;
use function random_bytes;

class AsBinaryUuidKeyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        IdIsAsBinaryUuid::truncate();
        IdIsBinaryUuid::truncate();
        User::truncate();
    }

    public function testWhereLikeOnTheKeyKeepsTheLiteralPattern(): void
    {
        $this->insertWithUuidKey(random_bytes(16));

        $this->assertSame(0, IdIsAsBinaryUuid::whereLike('id', '6708e2cbd36a9f4b8a3c1e2f')->count());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testWhereLikeOnTheEmbeddedKeyKeepsTheLiteralPattern(bool $renameEmbeddedIdField): void
    {
        DB::connection('mongodb')->setRenameEmbeddedIdField($renameEmbeddedIdField);
        OwnerOfBinaryUuidAddresses::truncate();
        OwnerOfBinaryUuidAddresses::create(['name' => 'John'])->addresses()->create(['id' => random_bytes(16), 'street' => 'Main']);

        $owners = OwnerOfBinaryUuidAddresses::whereHas('addresses', fn ($query) => $query->whereLike('id', '6708e2cbd36a9f4b8a3c1e2f'));

        $this->assertSame(0, $owners->count());
    }

    #[DataProvider('provideUuidBytes')]
    public function testTheKeyOfAModelRoundTripsThroughKeyLookups(string $bytes): void
    {
        $this->insertWithUuidKey($bytes);
        $key = IdIsAsBinaryUuid::firstOrFail()->getKey();

        $this->assertSame('p', IdIsAsBinaryUuid::find($key)?->name);
        $this->assertSame(1, IdIsAsBinaryUuid::whereKey($key)->count());
        $this->assertSame(1, IdIsAsBinaryUuid::whereKey([$key])->count());
        $this->assertSame(1, IdIsAsBinaryUuid::where('id', $key)->count());
        $this->assertSame(1, IdIsAsBinaryUuid::whereIn('_id', [$key])->count());
        $this->assertSame('p', IdIsAsBinaryUuid::firstOrNew(['id' => $key])->name);
        $this->assertSame('p', IdIsAsBinaryUuid::firstOrFail()->fresh()?->name);
    }

    public static function provideUuidBytes(): Generator
    {
        yield 'printable bytes' => ['aaaaaaaaaaaaaaaa'];
        yield 'random bytes' => [hex2bin('0c103357380648c9a84b867dcb625cfb')];
    }

    public function testAKeyAlreadyHeldAsBinaryIsLeftAlone(): void
    {
        $this->insertWithUuidKey('aaaaaaaaaaaaaaaa');

        $this->assertSame(1, IdIsAsBinaryUuid::whereKey(new Binary('aaaaaaaaaaaaaaaa', Binary::TYPE_UUID))->count());
    }

    public function testAnOperatorDocumentIsStillRejectedAsAKey(): void
    {
        $this->expectException(InvalidArgumentException::class);

        IdIsAsBinaryUuid::where('id', ['$ne' => 'aaaaaaaaaaaaaaaa'])->count();
    }

    public function testTheBinaryUuidCastOnTheKeyKeepsTheShapeBasedConversion(): void
    {
        $collection = $this->getConnection('mongodb')->getCollection('id_is_binary_uuids');
        $collection->insertOne(['_id' => '11111111-2222-3333-4444-555555555555', 'name' => 'p']);
        $collection->insertOne(['_id' => new Binary('aaaaaaaaaaaaaaaa', Binary::TYPE_UUID), 'name' => 'q']);

        $this->assertSame('p', IdIsBinaryUuid::find('11111111-2222-3333-4444-555555555555')?->name);
        $this->assertNull(IdIsBinaryUuid::find('aaaaaaaaaaaaaaaa'));
    }

    public function testAModelWithoutTheDeclarationKeepsTheShapeBasedConversion(): void
    {
        $this->getConnection('mongodb')->getCollection('users')->insertOne(['_id' => 'aaaaaaaaaaaaaaaa', 'name' => 'p']);

        $this->assertSame('p', User::find('aaaaaaaaaaaaaaaa')?->name);
    }

    private function insertWithUuidKey(string $bytes): void
    {
        $this->getConnection('mongodb')
            ->getCollection('id_is_as_binary_uuids')
            ->insertOne(['_id' => new Binary($bytes, Binary::TYPE_UUID), 'name' => 'p']);
    }
}
