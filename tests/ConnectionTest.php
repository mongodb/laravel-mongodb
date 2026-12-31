<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Tests;

use Closure;
use Generator;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use MongoDB\BSON\ObjectId;
use MongoDB\Client;
use MongoDB\Collection;
use MongoDB\Database;
use MongoDB\Driver\Exception\BulkWriteException;
use MongoDB\Driver\Exception\ConnectionTimeoutException;
use MongoDB\Driver\Monitoring\CommandFailedEvent;
use MongoDB\Driver\Monitoring\CommandStartedEvent;
use MongoDB\Driver\Monitoring\CommandSubscriber as MonitoringCommandSubscriber;
use MongoDB\Driver\Monitoring\CommandSucceededEvent;
use MongoDB\Driver\WriteConcern;
use MongoDB\Laravel\CommandSubscriber;
use MongoDB\Laravel\Connection;
use MongoDB\Laravel\Query\Builder;
use MongoDB\Laravel\Schema\Builder as SchemaBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;

use function env;
use function MongoDB\Driver\Monitoring\addSubscriber;
use function MongoDB\Driver\Monitoring\removeSubscriber;
use function spl_object_hash;

class ConnectionTest extends TestCase
{
    public function testConnection()
    {
        $connection = DB::connection('mongodb');
        $this->assertInstanceOf(Connection::class, $connection);

        $this->assertSame('mongodb', $connection->getDriverName());
        $this->assertSame('MongoDB', $connection->getDriverTitle());
    }

    public function testReconnect()
    {
        $c1 = DB::connection('mongodb');
        $c2 = DB::connection('mongodb');
        $this->assertEquals(spl_object_hash($c1), spl_object_hash($c2));

        $c1 = DB::connection('mongodb');
        DB::purge('mongodb');
        $c2 = DB::connection('mongodb');
        $this->assertNotEquals(spl_object_hash($c1), spl_object_hash($c2));
    }

    public function testDisconnectAndCreateNewConnection()
    {
        $connection = DB::connection('mongodb');
        $this->assertInstanceOf(Connection::class, $connection);
        $client = $connection->getClient();
        $this->assertInstanceOf(Client::class, $client);
        $connection->disconnect();
        $client = $connection->getClient();
        $this->assertNull($client);
        DB::purge('mongodb');
        $connection = DB::connection('mongodb');
        $this->assertInstanceOf(Connection::class, $connection);
        $client = $connection->getClient();
        $this->assertInstanceOf(Client::class, $client);
    }

    public function testDb()
    {
        $connection = DB::connection('mongodb');
        $this->assertInstanceOf(Database::class, $connection->getDatabase());
        $this->assertInstanceOf(Client::class, $connection->getClient());
    }

    public static function dataConnectionConfig(): Generator
    {
        yield 'Single host' => [
            'expectedUri' => 'mongodb://some-host',
            'expectedDatabaseName' => 'tests',
            'config' => [
                'host' => 'some-host',
                'database' => 'tests',
            ],
        ];

        yield 'Host and port' => [
            'expectedUri' => 'mongodb://some-host:12345',
            'expectedDatabaseName' => 'tests',
            'config' => [
                'host' => 'some-host',
                'port' => 12345,
                'database' => 'tests',
            ],
        ];

        yield 'IPv4' => [
            'expectedUri' => 'mongodb://1.2.3.4',
            'expectedDatabaseName' => 'tests',
            'config' => [
                'host' => '1.2.3.4',
                'database' => 'tests',
            ],
        ];

        yield 'IPv4 and port' => [
            'expectedUri' => 'mongodb://1.2.3.4:1234',
            'expectedDatabaseName' => 'tests',
            'config' => [
                'host' => '1.2.3.4',
                'port' => 1234,
                'database' => 'tests',
            ],
        ];

        yield 'IPv6' => [
            'expectedUri' => 'mongodb://[2001:db8:3333:4444:5555:6666:7777:8888]',
            'expectedDatabaseName' => 'tests',
            'config' => [
                'host' => '2001:db8:3333:4444:5555:6666:7777:8888',
                'database' => 'tests',
            ],
        ];

        yield 'IPv6 and port' => [
            'expectedUri' => 'mongodb://[2001:db8:3333:4444:5555:6666:7777:8888]:1234',
            'expectedDatabaseName' => 'tests',
            'config' => [
                'host' => '2001:db8:3333:4444:5555:6666:7777:8888',
                'port' => 1234,
                'database' => 'tests',
            ],
        ];

        yield 'multiple IPv6' => [
            'expectedUri' => 'mongodb://[::1],[2001:db8::1:0:0:1]',
            'expectedDatabaseName' => 'tests',
            'config' => [
                'host' => ['::1', '2001:db8::1:0:0:1'],
                'port' => null,
                'database' => 'tests',
            ],
        ];

        yield 'Port in host name takes precedence' => [
            'expectedUri' => 'mongodb://some-host:12345',
            'expectedDatabaseName' => 'tests',
            'config' => [
                'host' => 'some-host:12345',
                'port' => 54321,
                'database' => 'tests',
            ],
        ];

        yield 'Multiple hosts' => [
            'expectedUri' => 'mongodb://host-1,host-2',
            'expectedDatabaseName' => 'tests',
            'config' => [
                'host' => ['host-1', 'host-2'],
                'database' => 'tests',
            ],
        ];

        yield 'Multiple hosts with same port' => [
            'expectedUri' => 'mongodb://host-1:12345,host-2:12345',
            'expectedDatabaseName' => 'tests',
            'config' => [
                'host' => ['host-1', 'host-2'],
                'port' => 12345,
                'database' => 'tests',
            ],
        ];

        yield 'Multiple hosts with port' => [
            'expectedUri' => 'mongodb://host-1:12345,host-2:54321',
            'expectedDatabaseName' => 'tests',
            'config' => [
                'host' => ['host-1:12345', 'host-2:54321'],
                'database' => 'tests',
            ],
        ];

        yield 'DSN takes precedence over host/port config' => [
            'expectedUri' => 'mongodb://some-host:12345/auth-database',
            'expectedDatabaseName' => 'tests',
            'config' => [
                'dsn' => 'mongodb://some-host:12345/auth-database',
                'host' => 'wrong-host',
                'port' => 54321,
                'database' => 'tests',
            ],
        ];

        yield 'Database is extracted from DSN if not specified' => [
            'expectedUri' => 'mongodb://some-host:12345/tests',
            'expectedDatabaseName' => 'tests',
            'config' => ['dsn' => 'mongodb://some-host:12345/tests'],
        ];

        yield 'Database is extracted from DSN with CA path in options' => [
            'expectedUri' => 'mongodb://some-host:12345/tests?tls=true&tlsCAFile=/path/to/ca.pem&retryWrites=false',
            'expectedDatabaseName' => 'tests',
            'config' => ['dsn' => 'mongodb://some-host:12345/tests?tls=true&tlsCAFile=/path/to/ca.pem&retryWrites=false'],
        ];
    }

    #[DataProvider('dataConnectionConfig')]
    public function testConnectionConfig(string $expectedUri, string $expectedDatabaseName, array $config): void
    {
        $connection = new Connection($config);
        $client     = $connection->getClient();

        $this->assertSame($expectedUri, (string) $client);
        $this->assertSame($expectedDatabaseName, $connection->getDatabase()->getDatabaseName());
        $this->assertSame('foo', $connection->getCollection('foo')->getCollectionName());
        $this->assertSame('foo', $connection->table('foo')->raw()->getCollectionName());
    }

    public function testLegacyGetMongoClient(): void
    {
        $connection = DB::connection('mongodb');
        $expected = $connection->getClient();

        $this->assertSame($expected, $connection->getMongoClient());
    }

    public function testLegacyGetMongoDB(): void
    {
        $connection = DB::connection('mongodb');
        $expected = $connection->getDatabase();

        $this->assertSame($expected, $connection->getMongoDB());
    }

    public function testGetDatabase(): void
    {
        $connection = DB::connection('mongodb');
        $defaultName = env('MONGODB_DATABASE', 'unittest');
        $database = $connection->getDatabase();

        $this->assertInstanceOf(Database::class, $database);
        $this->assertSame($defaultName, $database->getDatabaseName());
        $this->assertSame($database, $connection->getDatabase($defaultName), 'Same instance for the default database');
    }

    public function testGetOtherDatabase(): void
    {
        $connection = DB::connection('mongodb');
        $name = 'other_random_database';
        $database = $connection->getDatabase($name);

        $this->assertInstanceOf(Database::class, $database);
        $this->assertSame($name, $database->getDatabaseName($name));
    }

    public function testConnectionWithoutConfiguredDatabase(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Database is not properly configured.');

        new Connection(['dsn' => 'mongodb://some-host']);
    }

    public function testConnectionWithoutConfiguredDsnOrHost(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('MongoDB connection configuration requires "dsn" or "host" key.');

        new Connection(['database' => 'hello']);
    }

    public function testCollection()
    {
        $collection = DB::connection('mongodb')->getCollection('unittest');
        $this->assertInstanceOf(Collection::class, $collection);

        $collection = DB::connection('mongodb')->table('unittests');
        $this->assertInstanceOf(Builder::class, $collection);
    }

    public function testPrefix()
    {
        $config = [
            'dsn' => 'mongodb://127.0.0.1/',
            'database' => 'tests',
            'prefix' => 'prefix_',
        ];

        $connection = new Connection($config);

        $this->assertSame('prefix_foo', $connection->getCollection('foo')->getCollectionName());
        $this->assertSame('prefix_foo', $connection->table('foo')->raw()->getCollectionName());
    }

    public function testQueryLog()
    {
        DB::enableQueryLog();

        $this->assertCount(0, DB::getQueryLog());

        DB::table('items')->get();
        $this->assertCount(1, $logs = DB::getQueryLog());
        $this->assertJsonStringEqualsJsonString('{"find":"items","filter":{}}', $logs[0]['query']);
        $this->assertLessThan(10, $logs[0]['time'], 'Query time is in milliseconds');
        $this->assertGreaterThan(0.01, $logs[0]['time'], 'Query time is in milliseconds');

        DB::table('items')->insert(['id' => $id = new ObjectId(), 'name' => 'test']);
        $this->assertCount(2, $logs = DB::getQueryLog());
        $this->assertJsonStringEqualsJsonString('{"insert":"items","ordered":true,"documents":[{"name":"test","_id":{"$oid":"' . $id . '"}}]}', $logs[1]['query']);

        DB::table('items')->count();
        $this->assertCount(3, DB::getQueryLog());

        DB::table('items')->where('name', 'test')->update(['name' => 'test']);
        $this->assertCount(4, DB::getQueryLog());

        DB::table('items')->where('name', 'test')->delete();
        $this->assertCount(5, DB::getQueryLog());

        // Error
        try {
            DB::table('items')->where('name', 'test')->update(
                ['$set' => ['embed' => ['foo' => 'bar']], '$unset' => ['embed' => ['foo']]],
            );
            self::fail('Expected BulkWriteException');
        } catch (BulkWriteException) {
            $this->assertCount(6, DB::getQueryLog());
        }
    }

    public function testQueryLogWithMultipleClients()
    {
        $connection = DB::connection('mongodb');
        $this->assertInstanceOf(Connection::class, $connection);

        // Create a second connection with the same config as the first
        // Make sure to change the name as it's used as a connection identifier
        $config = $connection->getConfig();
        $config['name'] = 'mongodb2';
        $secondConnection = new Connection($config);

        $connection->enableQueryLog();
        $secondConnection->enableQueryLog();

        $this->assertCount(0, $connection->getQueryLog());
        $this->assertCount(0, $secondConnection->getQueryLog());

        $connection->table('items')->get();

        $this->assertCount(1, $connection->getQueryLog());
        $this->assertCount(0, $secondConnection->getQueryLog());

        $secondConnection->table('items')->get();

        $this->assertCount(1, $connection->getQueryLog());
        $this->assertCount(1, $secondConnection->getQueryLog());
    }

    public function testDisableQueryLog()
    {
        // Disabled by default
        DB::table('items')->get();
        $this->assertCount(0, DB::getQueryLog());

        DB::enableQueryLog();
        DB::table('items')->get();
        $this->assertCount(1, DB::getQueryLog());

        // Enable twice should only log once
        DB::enableQueryLog();
        DB::table('items')->get();
        $this->assertCount(2, DB::getQueryLog());

        DB::disableQueryLog();
        DB::table('items')->get();
        $this->assertCount(2, DB::getQueryLog());

        // Disable twice should not log
        DB::disableQueryLog();
        DB::table('items')->get();
        $this->assertCount(2, DB::getQueryLog());
    }

    public function testQueryEventsAreDispatchedWithoutEnablingTheQueryLog()
    {
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries[] = $query->sql;
        });

        DB::table('items')->get();

        $this->assertCount(1, $queries);
        $this->assertJsonStringEqualsJsonString('{"find":"items","filter":{}}', $queries[0]);

        // Listening to the event does not enable the query log.
        $this->assertCount(0, DB::getQueryLog());
    }

    public function testDisableQueryLogStopsRecordingButKeepsDispatchingEvents()
    {
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries[] = $query->sql;
        });

        DB::enableQueryLog();
        DB::table('items')->get();
        $this->assertCount(1, DB::getQueryLog());

        DB::disableQueryLog();
        DB::table('items')->get();

        $this->assertCount(1, DB::getQueryLog(), 'The query log stops recording');
        $this->assertCount(2, $queries, 'The query events keep being dispatched');
    }

    public function testCommandSubscriberIsAttachedOnlyWhenQueriesAreConsumed()
    {
        $connection = DB::connection('mongodb');
        $subscriber = new ReflectionProperty(Connection::class, 'commandSubscriber');

        // Nothing consumes the query events, the subscriber is not needed.
        $connection->table('items')->get();
        $this->assertNull($subscriber->getValue($connection));

        // The query log is a consumer.
        $connection->enableQueryLog();
        $connection->table('items')->get();
        $this->assertInstanceOf(CommandSubscriber::class, $subscriber->getValue($connection));

        // No consumer left.
        $connection->disableQueryLog();
        $connection->table('items')->get();
        $this->assertNull($subscriber->getValue($connection));
    }

    public function testQueryEventsAreDispatchedForABuilderCreatedBeforeTheListener()
    {
        // The builder resolves its collection when it is created, before the
        // listener exists.
        $builder = DB::table('items');

        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $builder->get();

        $this->assertCount(1, $queries);
        $this->assertJsonStringEqualsJsonString('{"find":"items","filter":{}}', $queries[0]);
    }

    public function testDisconnectRemovesTheSubscriberFromTheClient()
    {
        $connection = DB::connection('mongodb');

        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $connection->table('items')->get();
        $this->assertCount(1, $queries);

        $database = $connection->getDatabase();
        $connection->disconnect();

        // The client is still usable, but it must not report commands anymore.
        $database->selectCollection('items')->findOne();

        $this->assertCount(1, $queries);
    }

    #[DataProvider('provideOperations')]
    public function testReconnectAfterDisconnect(Closure $operation)
    {
        $connection = DB::connection('mongodb');
        $expected = $operation($connection);

        $connection->disconnect();
        $this->assertNull($connection->getClient());

        $this->assertSame($expected, $operation($connection));
        $this->assertInstanceOf(Client::class, $connection->getClient());
    }

    public static function provideOperations(): Generator
    {
        yield 'getCollection' => [static fn (Connection $connection) => $connection->getCollection('items')->getNamespace()];
        yield 'getDatabase' => [static fn (Connection $connection) => $connection->getDatabase()->getDatabaseName()];
        yield 'getDatabase with a name' => [static fn (Connection $connection) => $connection->getDatabase('other')->getDatabaseName()];
        yield 'ping' => [static fn (Connection $connection) => $connection->ping()];
        yield 'supportsRelationLookup' => [static fn (Connection $connection) => $connection->supportsRelationLookup()];
        yield 'transaction' => [static fn (Connection $connection) => $connection->transaction(static fn () => 'result')];

        yield 'query log of a database command' => [
            static function (Connection $connection) {
                $connection->flushQueryLog();
                $connection->enableQueryLog();
                $connection->command(['ping' => 1]);

                return $connection->getRawQueryLog()[0]['raw_query'] ?? null;
            },
        ];
    }

    public function testDisconnectDiscardsTheTransaction()
    {
        $connection = DB::connection('mongodb');
        $connection->table('items')->truncate();
        $connection->beginTransaction();
        $connection->table('items')->insert(['name' => 'discarded']);

        $connection->disconnect();
        $this->assertSame(0, $connection->transactionLevel());

        $connection->transaction(static fn () => $connection->table('items')->insert(['name' => 'committed']));
        $this->assertSame(['committed'], $connection->table('items')->pluck('name')->all());

        $connection->table('items')->truncate();
    }

    #[TestWith([false, 'rollBack'])]
    #[TestWith([false, 'commit'])]
    #[TestWith([true, 'rollBack'])]
    public function testEndTransactionAfterDisconnect(bool $reconnect, string $method)
    {
        $connection = DB::connection('mongodb');
        $connection->beginTransaction();
        $connection->disconnect();

        if ($reconnect) {
            $this->assertSame(0, $connection->table('items')->count());
        }

        // The RefreshDatabase trait does this at the end of each test.
        $connection->$method();
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertFalse($connection->getSession()->isInTransaction());
    }

    public function testReconnectKeepsTheDatabaseSetWithSetDatabase()
    {
        $connection = DB::connection('mongodb');
        $writeConcern = new WriteConcern(WriteConcern::MAJORITY);
        $connection->setDatabase($connection->getDatabase('other')->withOptions(['writeConcern' => $writeConcern]));
        $connection->disconnect();

        $reconnected = $connection->getDatabase();
        $this->assertSame('other', $reconnected->getDatabaseName());
        $this->assertSame(WriteConcern::MAJORITY, $reconnected->getWriteConcern()->getW());

        $otherClient = new Client(env('MONGODB_URI', 'mongodb://127.0.0.1/'));
        $otherDb = $otherClient->getDatabase('external');
        $connection->setDatabase($otherDb);
        $connection->disconnect();

        $this->assertSame($otherDb, $connection->getDatabase());

        // setDatabase() called while disconnected still preserves an external client's Database.
        $connection->disconnect();
        $connection->setDatabase($otherDb);
        $this->assertSame($otherDb, $connection->getDatabase());
    }

    public function testBuilderCreatedBeforeDisconnectUsesNewClientOnReconnect()
    {
        $connection = DB::connection('mongodb');
        $connection->table('items')->truncate();

        $builder = $connection->table('items');
        $connection->disconnect();
        $connection->enableQueryLog();

        $builder->insert(['name' => 'reused']);

        $this->assertNotNull($connection->getClient());
        $this->assertCount(1, $connection->getQueryLog());
        $this->assertSame(['reused'], $connection->table('items')->pluck('name')->all());

        $connection->table('items')->truncate();
    }

    public function testBuilderIncrementEachAfterTransactionDisconnectUsesNewSession()
    {
        $connection = DB::connection('mongodb');
        $connection->table('items')->truncate();
        $connection->table('items')->insert(['name' => 'counter', 'count' => 1]);

        $builder = $connection->table('items')->where('name', 'counter');
        $connection->beginTransaction();
        $oldSessionId = $connection->getSession()->getLogicalSessionId();
        $connection->disconnect();

        $updateLsid = null;
        $subscriber = new class ($updateLsid) implements MonitoringCommandSubscriber {
            public function __construct(private mixed &$updateLsid)
            {
            }

            public function commandStarted(CommandStartedEvent $event): void
            {
                if ($event->getCommandName() === 'update') {
                    $this->updateLsid = $event->getCommand()->lsid ?? null;
                }
            }

            public function commandSucceeded(CommandSucceededEvent $event): void
            {
            }

            public function commandFailed(CommandFailedEvent $event): void
            {
            }
        };

        addSubscriber($subscriber);
        try {
            $this->assertSame(1, $builder->incrementEach(['count' => 2]));
            $newSession = $connection->getSession();
            $this->assertNotNull($newSession);
            $newSessionId = $newSession->getLogicalSessionId();
            $this->assertNotEquals($oldSessionId, $newSessionId);
            $this->assertEquals($newSessionId, $updateLsid);
            $this->assertSame(3, $connection->table('items')->where('name', 'counter')->value('count'));
        } finally {
            removeSubscriber($subscriber);
            $connection->table('items')->truncate();
        }
    }

    public function testTransactionClosureDisconnectAbortsPreDisconnectWrites()
    {
        $connection = DB::connection('mongodb');
        $connection->table('items')->truncate();
        $committingFired = false;
        $connection->getEventDispatcher()->listen(TransactionCommitting::class, static function () use (&$committingFired) {
            $committingFired = true;
        });

        $connection->transaction(static function () use ($connection) {
            $connection->table('items')->insert(['name' => 'before']);
            $connection->disconnect();
            $connection->table('items')->insert(['name' => 'after']);
        });

        $this->assertFalse($committingFired);
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertSame(['after'], $connection->table('items')->pluck('name')->all());

        $connection->table('items')->truncate();
    }

    public function testDisconnectClearsAfterCommitCallbacksOnReconnect()
    {
        $connection = DB::connection('mongodb');
        $connection->table('items')->truncate();
        $called = false;

        $connection->beginTransaction();
        $connection->afterCommit(static function () use (&$called) {
            $called = true;
        });
        $connection->disconnect();

        // Trigger reconnect, then commit a new transaction.
        $this->assertSame(0, $connection->table('items')->count());
        $connection->beginTransaction();
        $connection->commit();

        $this->assertFalse($called);
    }

    public function testQueryEventsAreDispatchedForADatabaseCommand()
    {
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries[] = $query->sql;
        });

        // The command is the first operation of the connection, so no other
        // method had the chance to attach the subscriber.
        DB::connection('mongodb')->command(['ping' => 1]);

        $this->assertCount(1, $queries);
        $this->assertJsonStringEqualsJsonString('{"ping":{"$numberInt":"1"}}', $queries[0]);
    }

    public function testQueryEventsAreDispatchedForAnAggregationBuilderCreatedBeforeTheListener()
    {
        // The aggregation builder is created before the listener exists.
        $builder = DB::table('items')->aggregate();

        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $builder->match(name: 'test')->get();

        $this->assertCount(1, $queries);
        $this->assertJsonStringEqualsJsonString('{"aggregate":"items","pipeline":[{"$match":{"name":"test"}}],"cursor":{}}', $queries[0]);
    }

    public function testCommandSubscriberIsDetachedWhenTheLastListenerIsRemoved()
    {
        $connection = DB::connection('mongodb');
        $subscriber = new ReflectionProperty(Connection::class, 'commandSubscriber');

        DB::listen(static function (QueryExecuted $query) {
        });

        $connection->table('items')->get();
        $this->assertInstanceOf(CommandSubscriber::class, $subscriber->getValue($connection));

        // Nothing consumes the query events anymore.
        Event::forget(QueryExecuted::class);

        $connection->table('items')->get();
        $this->assertNull($subscriber->getValue($connection));
    }

    public function testSchemaBuilder()
    {
        $schema = DB::connection('mongodb')->getSchemaBuilder();
        $this->assertInstanceOf(SchemaBuilder::class, $schema);
    }

    public function testDriverName()
    {
        $driver = DB::connection('mongodb')->getDriverName();
        $this->assertEquals('mongodb', $driver);
    }

    public function testPingMethod()
    {
        $config = [
            'name'     => 'mongodb',
            'driver'   => 'mongodb',
            'dsn'      => env('MONGODB_URI', 'mongodb://127.0.0.1/'),
            'database' => 'unittest',
            'options'  => [
                'connectTimeoutMS'         => 1000,
                'serverSelectionTimeoutMS' => 6000,
            ],
        ];

        $instance = new Connection($config);
        $instance->ping();

        $this->expectException(ConnectionTimeoutException::class);
        $this->expectExceptionMessage("No suitable servers found (`serverSelectionTryOnce` set): [Failed to resolve 'wrong-host']");

        $config['dsn'] = 'mongodb://wrong-host/';

        $instance = new Connection($config);
        $instance->ping();
    }

    public function testServerVersion()
    {
        $version = DB::connection('mongodb')->getServerVersion();
        $this->assertIsString($version);
    }

    public function testThreadsCount()
    {
        $threads = DB::connection('mongodb')->threadCount();

        $this->assertIsInt($threads);
        $this->assertGreaterThanOrEqual(1, $threads);
    }
}
