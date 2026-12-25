<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Tests;

use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use MongoDB\BSON\ObjectId;
use MongoDB\Driver\Exception\BulkWriteException;
use MongoDB\Driver\Exception\CommandException;
use MongoDB\Driver\Server;
use MongoDB\Driver\WriteConcern;
use MongoDB\Laravel\Connection;
use MongoDB\Laravel\Eloquent\Model;
use MongoDB\Laravel\Tests\Models\User;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

use function assert;

class TransactionTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        if ($this->getPrimaryServerType() === Server::TYPE_STANDALONE) {
            $this->markTestSkipped('Transactions are not supported on standalone servers');
        }

        User::truncate();
    }

    public function tearDown(): void
    {
        User::truncate();

        parent::tearDown();
    }

    public function testCreateWithCommit(): void
    {
        DB::beginTransaction();
        $klinson = User::create(['name' => 'klinson', 'age' => 20, 'title' => 'admin']);
        $this->assertInstanceOf(User::class, $klinson);
        DB::commit();

        $this->assertTrue(Model::isDocumentModel($klinson));
        $this->assertTrue($klinson->exists);
        $this->assertEquals('klinson', $klinson->name);

        $check = User::find($klinson->id);
        $this->assertInstanceOf(User::class, $check);
        $this->assertEquals($klinson->name, $check->name);
    }

    public function testCreateRollBack(): void
    {
        DB::beginTransaction();
        $klinson = User::create(['name' => 'klinson', 'age' => 20, 'title' => 'admin']);
        $this->assertInstanceOf(User::class, $klinson);
        DB::rollBack();

        $this->assertTrue(Model::isDocumentModel($klinson));
        $this->assertTrue($klinson->exists);
        $this->assertEquals('klinson', $klinson->name);

        $this->assertFalse(User::where('id', $klinson->id)->exists());
    }

    public function testInsertWithCommit(): void
    {
        DB::beginTransaction();
        DB::table('users')->insert(['name' => 'klinson', 'age' => 20, 'title' => 'admin']);
        DB::commit();

        $this->assertTrue(DB::table('users')->where('name', 'klinson')->exists());
    }

    public function testInsertWithRollBack(): void
    {
        DB::beginTransaction();
        DB::table('users')->insert(['name' => 'klinson', 'age' => 20, 'title' => 'admin']);
        DB::rollBack();

        $this->assertFalse(DB::table('users')->where('name', 'klinson')->exists());
    }

    public function testEloquentCreateWithCommit(): void
    {
        DB::beginTransaction();
        $klinson = User::getModel();
        $this->assertInstanceOf(User::class, $klinson);
        $klinson->name = 'klinson';
        $klinson->save();
        DB::commit();

        $this->assertTrue($klinson->exists);
        $this->assertNotNull($klinson->getIdAttribute());

        $check = User::find($klinson->id);
        $this->assertInstanceOf(User::class, $check);
        $this->assertEquals($check->name, $klinson->name);
    }

    public function testEloquentCreateWithRollBack(): void
    {
        DB::beginTransaction();
        $klinson = User::getModel();
        $this->assertInstanceOf(User::class, $klinson);
        $klinson->name = 'klinson';
        $klinson->save();
        DB::rollBack();

        $this->assertTrue($klinson->exists);
        $this->assertNotNull($klinson->getIdAttribute());

        $this->assertFalse(User::where('id', $klinson->id)->exists());
    }

    public function testInsertGetIdWithCommit(): void
    {
        DB::beginTransaction();
        $userId = DB::table('users')->insertGetId(['name' => 'klinson', 'age' => 20, 'title' => 'admin']);
        DB::commit();

        $this->assertInstanceOf(ObjectId::class, $userId);

        $user = DB::table('users')->find((string) $userId);
        $this->assertEquals('klinson', $user->name);
    }

    public function testInsertGetIdWithRollBack(): void
    {
        DB::beginTransaction();
        $userId = DB::table('users')->insertGetId(['name' => 'klinson', 'age' => 20, 'title' => 'admin']);
        DB::rollBack();

        $this->assertInstanceOf(ObjectId::class, $userId);
        $this->assertFalse(DB::table('users')->where('id', (string) $userId)->exists());
    }

    public function testUpdateWithCommit(): void
    {
        User::create(['name' => 'klinson', 'age' => 20, 'title' => 'admin']);

        DB::beginTransaction();
        $updated = DB::table('users')->where('name', 'klinson')->update(['age' => 21]);
        DB::commit();

        $this->assertEquals(1, $updated);
        $this->assertTrue(DB::table('users')->where('name', 'klinson')->where('age', 21)->exists());
    }

    public function testUpdateWithRollback(): void
    {
        User::create(['name' => 'klinson', 'age' => 20, 'title' => 'admin']);

        DB::beginTransaction();
        $updated = DB::table('users')->where('name', 'klinson')->update(['age' => 21]);
        DB::rollBack();

        $this->assertEquals(1, $updated);
        $this->assertFalse(DB::table('users')->where('name', 'klinson')->where('age', 21)->exists());
    }

    public function testEloquentUpdateWithCommit(): void
    {
        $klinson = User::create(['name' => 'klinson', 'age' => 20, 'title' => 'admin']);
        $this->assertInstanceOf(User::class, $klinson);
        $alcaeus = User::create(['name' => 'alcaeus', 'age' => 38, 'title' => 'admin']);
        $this->assertInstanceOf(User::class, $alcaeus);

        DB::beginTransaction();
        $klinson->age = 21;
        $klinson->update();

        $alcaeus->update(['age' => 39]);
        DB::commit();

        $this->assertEquals(21, $klinson->age);
        $this->assertEquals(39, $alcaeus->age);

        $this->assertTrue(User::where('id', $klinson->id)->where('age', 21)->exists());
        $this->assertTrue(User::where('id', $alcaeus->id)->where('age', 39)->exists());
    }

    public function testEloquentUpdateWithRollBack(): void
    {
        $klinson = User::create(['name' => 'klinson', 'age' => 20, 'title' => 'admin']);
        $this->assertInstanceOf(User::class, $klinson);
        $alcaeus = User::create(['name' => 'alcaeus', 'age' => 38, 'title' => 'admin']);
        $this->assertInstanceOf(User::class, $alcaeus);

        DB::beginTransaction();
        $klinson->age = 21;
        $klinson->update();

        $alcaeus->update(['age' => 39]);
        DB::rollBack();

        $this->assertEquals(21, $klinson->age);
        $this->assertEquals(39, $alcaeus->age);

        $this->assertFalse(User::where('id', $klinson->id)->where('age', 21)->exists());
        $this->assertFalse(User::where('id', $alcaeus->id)->where('age', 39)->exists());
    }

    public function testDeleteWithCommit(): void
    {
        User::create(['name' => 'klinson', 'age' => 20, 'title' => 'admin']);

        DB::beginTransaction();
        $deleted = User::where(['name' => 'klinson'])->delete();
        DB::commit();

        $this->assertEquals(1, $deleted);
        $this->assertFalse(User::where(['name' => 'klinson'])->exists());
    }

    public function testDeleteWithRollBack(): void
    {
        User::create(['name' => 'klinson', 'age' => 20, 'title' => 'admin']);

        DB::beginTransaction();
        $deleted = User::where(['name' => 'klinson'])->delete();
        DB::rollBack();

        $this->assertEquals(1, $deleted);
        $this->assertTrue(User::where(['name' => 'klinson'])->exists());
    }

    public function testEloquentDeleteWithCommit(): void
    {
        $klinson = User::create(['name' => 'klinson', 'age' => 20, 'title' => 'admin']);
        $this->assertInstanceOf(User::class, $klinson);

        DB::beginTransaction();
        $klinson->delete();
        DB::commit();

        $this->assertFalse(User::where('id', $klinson->id)->exists());
    }

    public function testEloquentDeleteWithRollBack(): void
    {
        $klinson = User::create(['name' => 'klinson', 'age' => 20, 'title' => 'admin']);
        $this->assertInstanceOf(User::class, $klinson);

        DB::beginTransaction();
        $klinson->delete();
        DB::rollBack();

        $this->assertTrue(User::where('id', $klinson->id)->exists());
    }

    public function testIncrementWithCommit(): void
    {
        User::create(['name' => 'klinson', 'age' => 20, 'title' => 'admin']);

        DB::beginTransaction();
        DB::table('users')->where('name', 'klinson')->increment('age');
        DB::commit();

        $this->assertTrue(DB::table('users')->where('name', 'klinson')->where('age', 21)->exists());
    }

    public function testIncrementWithRollBack(): void
    {
        User::create(['name' => 'klinson', 'age' => 20, 'title' => 'admin']);

        DB::beginTransaction();
        DB::table('users')->where('name', 'klinson')->increment('age');
        DB::rollBack();

        $this->assertTrue(DB::table('users')->where('name', 'klinson')->where('age', 20)->exists());
    }

    public function testDecrementWithCommit(): void
    {
        User::create(['name' => 'klinson', 'age' => 20, 'title' => 'admin']);

        DB::beginTransaction();
        DB::table('users')->where('name', 'klinson')->decrement('age');
        DB::commit();

        $this->assertTrue(DB::table('users')->where('name', 'klinson')->where('age', 19)->exists());
    }

    public function testDecrementWithRollBack(): void
    {
        User::create(['name' => 'klinson', 'age' => 20, 'title' => 'admin']);

        DB::beginTransaction();
        DB::table('users')->where('name', 'klinson')->decrement('age');
        DB::rollBack();

        $this->assertTrue(DB::table('users')->where('name', 'klinson')->where('age', 20)->exists());
    }

    public function testQuery()
    {
        /** rollback test */
        DB::beginTransaction();
        $count = DB::table('users')->count();
        $this->assertEquals(0, $count);
        DB::table('users')->insert(['name' => 'klinson', 'age' => 20, 'title' => 'admin']);
        $count = DB::table('users')->count();
        $this->assertEquals(1, $count);
        DB::rollBack();

        $count = DB::table('users')->count();
        $this->assertEquals(0, $count);

        /** commit test */
        DB::beginTransaction();
        $count = DB::table('users')->count();
        $this->assertEquals(0, $count);
        DB::table('users')->insert(['name' => 'klinson', 'age' => 20, 'title' => 'admin']);
        $count = DB::table('users')->count();
        $this->assertEquals(1, $count);
        DB::commit();

        $count = DB::table('users')->count();
        $this->assertEquals(1, $count);
    }

    public function testTransaction(): void
    {
        User::create(['name' => 'klinson', 'age' => 20, 'title' => 'admin']);

        // The $connection parameter may be unused, but is implicitly used to
        // test that the closure is executed with the connection as an argument.
        DB::transaction(function (Connection $connection): void {
            User::create(['name' => 'alcaeus', 'age' => 38, 'title' => 'admin']);
            User::where(['name' => 'klinson'])->update(['age' => 21]);
        });

        $count = User::count();
        $this->assertEquals(2, $count);

        $this->assertTrue(User::where('name', 'alcaeus')->exists());
        $this->assertTrue(User::where(['name' => 'klinson'])->where('age', 21)->exists());
    }

    public function testTransactionLevelInsideClosure(): void
    {
        $connection = DB::connection('mongodb');
        assert($connection instanceof Connection);

        $this->assertSame(0, $connection->transactionLevel());

        $levelInsideClosure = null;
        $connection->transaction(function () use ($connection, &$levelInsideClosure): void {
            $levelInsideClosure = $connection->transactionLevel();
        });

        $this->assertSame(1, $levelInsideClosure);
        $this->assertSame(0, $connection->transactionLevel());
    }

    public function testTransactionRepeatsOnTransientFailure(): void
    {
        User::create(['name' => 'klinson', 'age' => 20, 'title' => 'admin']);

        $timesRun = 0;

        DB::transaction(function () use (&$timesRun): void {
            $timesRun++;

            // Run a query to start the transaction on the server
            User::create(['name' => 'alcaeus', 'age' => 38, 'title' => 'admin']);

            // Update user outside of the session
            if ($timesRun === 1) {
                DB::getCollection('users')->updateOne(['name' => 'klinson'], ['$set' => ['age' => 22]]);
            }

            // This update will create a write conflict, aborting the transaction
            User::where(['name' => 'klinson'])->update(['age' => 21]);
        }, 2);

        $this->assertSame(2, $timesRun);
        $this->assertTrue(User::where(['name' => 'klinson'])->where('age', 21)->exists());
    }

    public function testTransactionRespectsRepetitionLimit(): void
    {
        $klinson = User::create(['name' => 'klinson', 'age' => 20, 'title' => 'admin']);

        $timesRun = 0;

        try {
            DB::transaction(function () use (&$timesRun): void {
                $timesRun++;

                // Run a query to start the transaction on the server
                User::create(['name' => 'alcaeus', 'age' => 38, 'title' => 'admin']);

                // Update user outside of the session
                DB::getCollection('users')->updateOne(['name' => 'klinson'], ['$inc' => ['age' => 2]]);

                // This update will create a write conflict, aborting the transaction
                User::where(['name' => 'klinson'])->update(['age' => 21]);
            }, 2);

            $this->fail('Expected exception during transaction');
        } catch (BulkWriteException $e) {
            $this->assertInstanceOf(BulkWriteException::class, $e);
        }

        $this->assertSame(2, $timesRun);

        $check = User::find($klinson->id);
        $this->assertInstanceOf(User::class, $check);

        // Age is expected to be 24: the callback is executed twice, incrementing age by 2 every time
        $this->assertSame(24, $check->age);
    }

    public function testTransactionThrowsWhenCommitIsAborted(): void
    {
        $committed = false;
        $exception = null;

        try {
            DB::transaction(function () use (&$committed): string {
                User::create(['name' => 'klinson']);
                DB::afterCommit(function () use (&$committed): void {
                    $committed = true;
                });
                $this->abortTransactionOnServer();

                return 'saved';
            });
        } catch (RuntimeException $exception) {
        }

        $this->assertNotNull($exception, 'Expected exception during transaction');
        $this->assertStringContainsString('aborted by the server on commit', $exception->getMessage());
        $this->assertSame(0, User::count());
        $this->assertFalse($committed);
        $this->assertSame(0, DB::transactionLevel());
    }

    public function testTransactionStateIsResetWhenCommitFails(): void
    {
        $committed = [];
        $rolledBack = 0;
        Event::listen(TransactionRolledBack::class, function () use (&$rolledBack): void {
            $rolledBack++;
        });

        try {
            // No replica set has enough members for this write concern
            DB::transaction(function () use (&$committed): void {
                User::create(['name' => 'klinson']);
                DB::afterCommit(function () use (&$committed): void {
                    $committed[] = 'failed';
                });
            }, 1, ['writeConcern' => new WriteConcern(50)]);

            $this->fail('Expected exception during transaction');
        } catch (CommandException) {
            $this->assertSame(0, DB::transactionLevel());
        }

        // The server saves the changes before it reports the write concern error
        $this->assertSame(1, User::count());
        $this->assertSame(0, $rolledBack);

        DB::transaction(function () use (&$committed): void {
            DB::afterCommit(function () use (&$committed): void {
                $committed[] = 'successful';
            });
        });

        $this->assertSame(['successful'], $committed);
    }

    #[TestWith(['callback'])]
    #[TestWith(['commit'])]
    public function testAfterCommitCallbacksOfAbortedAttemptAreDiscarded(string $failure): void
    {
        User::create(['name' => 'klinson', 'age' => 20]);

        $attempt = 0;
        $committed = [];
        $rolledBack = 0;
        Event::listen(TransactionRolledBack::class, function () use (&$rolledBack): void {
            $rolledBack++;
        });

        DB::transaction(function () use ($failure, &$attempt, &$committed): void {
            $current = ++$attempt;
            User::create(['name' => 'alcaeus']);
            DB::afterCommit(function () use ($current, &$committed): void {
                $committed[] = $current;
            });

            if ($current > 1) {
                return;
            }

            if ($failure === 'commit') {
                $this->abortTransactionOnServer();

                return;
            }

            // Update the user outside of the session, to create a write conflict
            DB::getCollection('users')->updateOne(['name' => 'klinson'], ['$inc' => ['age' => 2]]);
            User::where(['name' => 'klinson'])->update(['age' => 21]);
        }, 2);

        $this->assertSame(2, $attempt);
        $this->assertSame(1, User::where('name', 'alcaeus')->count());
        $this->assertSame([2], $committed);
        $this->assertSame(1, $rolledBack);
    }

    #[TestWith(['mongodb'])]
    #[TestWith(['sqlite'])]
    public function testAfterCommitCallbacksAreDiscardedWhenCallbackThrows(string $name): void
    {
        $connection = DB::connection($name);
        $committed = [];

        try {
            $connection->transaction(function () use ($connection, &$committed): void {
                $connection->afterCommit(function () use (&$committed): void {
                    $committed[] = 'failed';
                });

                throw new RuntimeException('Payment failed');
            });

            $this->fail('Expected exception during transaction');
        } catch (RuntimeException $exception) {
            $this->assertSame('Payment failed', $exception->getMessage());
        }

        $this->assertSame(0, $connection->transactionLevel());

        $connection->transaction(function () use ($connection, &$committed): void {
            $connection->afterCommit(function () use (&$committed): void {
                $committed[] = 'successful';
            });
        });

        $this->assertSame(['successful'], $committed);
    }

    public function testNestedTransactionFailureKeepsManualTransaction(): void
    {
        DB::beginTransaction();
        User::create(['name' => 'klinson']);

        try {
            DB::transaction(function (): void {
            });

            $this->fail('Expected exception during transaction');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Transaction already in progress', $exception->getMessage());
        }

        $this->assertSame(1, DB::transactionLevel());

        DB::commit();

        $this->assertSame(1, User::count());
    }

    public function testTransactionReturnsCallbackResult(): void
    {
        $result = DB::transaction(function (): User {
            return User::create(['name' => 'klinson', 'age' => 20, 'title' => 'admin']);
        });

        $this->assertInstanceOf(User::class, $result);
        $this->assertEquals($result->title, 'admin');
        $this->assertSame(1, User::count());
    }

    public function testNestedTransactionsCauseException(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Transaction already in progress');

        DB::beginTransaction();
        DB::beginTransaction();
        DB::commit();
        DB::rollBack();
    }

    public function testNestingTransactionInManualTransaction()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Transaction already in progress');

        DB::beginTransaction();
        DB::transaction(function (): void {
        });
        DB::rollBack();
    }

    public function testCommitWithoutSession(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('There is no active session.');

        DB::commit();
    }

    public function testRollBackWithoutSession(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('There is no active session.');

        DB::rollback();
    }

    /** Aborts the active transaction from another session, as the server does when it expires */
    private function abortTransactionOnServer(): void
    {
        DB::getDatabase('admin')->command(['killSessions' => [DB::getSession()->getLogicalSessionId()]]);
    }

    private function getPrimaryServerType(): int
    {
        return DB::getMongoClient()->getManager()->selectServer()->getType();
    }
}
