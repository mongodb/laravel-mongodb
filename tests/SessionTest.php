<?php

namespace MongoDB\Laravel\Tests;

use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\DB;
use MongoDB\Laravel\Session\MongoDbSessionHandler;
use PHPUnit\Framework\Attributes\TestWith;
use SessionHandlerInterface;

use function iterator_to_array;

class SessionTest extends TestCase
{
    protected function tearDown(): void
    {
        DB::connection('mongodb')->getCollection('sessions')->drop();

        parent::tearDown();
    }

    /** @param class-string<SessionHandlerInterface> $class */
    #[TestWith([DatabaseSessionHandler::class])]
    #[TestWith([MongoDbSessionHandler::class])]
    public function testSessionHandlerFunctionality(string $class)
    {
        $handler = new $class(
            $this->app['db']->connection('mongodb'),
            'sessions',
            10,
        );

        $sessionId = '123';

        $handler->write($sessionId, 'foo');
        $this->assertEquals('foo', $handler->read($sessionId));

        $handler->write($sessionId, 'bar');
        $this->assertEquals('bar', $handler->read($sessionId));

        $handler->destroy($sessionId);
        $this->assertEmpty($handler->read($sessionId));

        $handler->write($sessionId, 'bar');
        $handler->gc(-1);
        $this->assertEmpty($handler->read($sessionId));
    }

    public function testDatabaseSessionHandlerRegistration()
    {
        $this->app['config']->set('session.driver', 'database');
        $this->app['config']->set('session.connection', 'mongodb');

        $session = $this->app['session'];
        $this->assertInstanceOf(SessionManager::class, $session);
        $this->assertInstanceOf(DatabaseSessionHandler::class, $session->getHandler());

        $this->assertSessionCanStoreInMongoDB($session);
    }

    public function testMongoDBSessionHandlerRegistration()
    {
        $this->app['config']->set('session.driver', 'mongodb');
        $this->app['config']->set('session.connection', 'mongodb');

        $session = $this->app['session'];
        $this->assertInstanceOf(SessionManager::class, $session);
        $this->assertInstanceOf(MongoDbSessionHandler::class, $session->getHandler());

        $this->assertSessionCanStoreInMongoDB($session);
    }

    public function testTTLIndex(): void
    {
        $handler = new MongoDbSessionHandler(DB::connection('mongodb'), 'sessions', 10);
        $handler->createTTLIndex();

        $indexes = iterator_to_array(DB::connection('mongodb')->getCollection('sessions')->listIndexes(), false);
        $this->assertCount(2, $indexes);
        $this->assertSame(['expires_at' => 1], $indexes[1]->getKey());
        $this->assertTrue($indexes[1]->isTtl());
    }

    private function assertSessionCanStoreInMongoDB(SessionManager $session): void
    {
        $session->put('foo', 'bar');
        $session->save();

        $this->assertNotNull($session->getId());

        $data = DB::connection('mongodb')
            ->getCollection('sessions')
            ->findOne(['_id' => $session->getId()]);

        self::assertIsObject($data);
        self::assertSame($session->getId(), $data->_id);

        $session->remove('foo');
        $data = DB::connection('mongodb')
            ->getCollection('sessions')
            ->findOne(['_id' => $session->getId()]);

        self::assertIsObject($data);
        self::assertSame($session->getId(), $data->_id);
    }
}
