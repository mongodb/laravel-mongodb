<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Tests;

use Illuminate\Contracts\Database\LostConnectionDetector as LostConnectionDetectorContract;
use Illuminate\Database\LostConnectionDetector;
use MongoDB\Driver\Command;
use MongoDB\Driver\Exception\AuthenticationException;
use MongoDB\Driver\Exception\BulkWriteException;
use MongoDB\Driver\Exception\ConnectionTimeoutException;
use MongoDB\Driver\Manager;
use MongoDB\Laravel\MongoDbLostConnectionDetector;
use RuntimeException;

class MongoDbLostConnectionDetectorTest extends TestCase
{
    public function testTheServiceProviderDecoratesTheDetectorContract(): void
    {
        $detector = $this->app->make(LostConnectionDetectorContract::class);

        $this->assertInstanceOf(MongoDbLostConnectionDetector::class, $detector);
    }

    public function testClaimsDriverConnectionExceptions(): void
    {
        $detector = new MongoDbLostConnectionDetector(new LostConnectionDetector());

        // A closed port raises a connection timeout after 200 ms.
        $manager = new Manager('mongodb://127.0.0.1:1/?serverSelectionTimeoutMS=200');
        try {
            $manager->executeCommand('admin', new Command(['ping' => 1]));
            $this->fail('The connection to a closed port must fail.');
        } catch (ConnectionTimeoutException $e) {
            $this->assertTrue($detector->causedByLostConnection($e));
        }
    }

    public function testClaimsServerExceptionsWrappingAConnectionError(): void
    {
        $detector = new MongoDbLostConnectionDetector(new LostConnectionDetector());

        // Write operations report the connection error as the previous
        // exception of a BulkWriteException.
        $write = new BulkWriteException('bulk write failed', 0, new ConnectionTimeoutException('No suitable servers found'));

        $this->assertTrue($detector->causedByLostConnection($write));
    }

    public function testDoesNotClaimServerExceptionsWithoutAConnectionError(): void
    {
        $detector = new MongoDbLostConnectionDetector(new LostConnectionDetector());

        $write = new BulkWriteException('command not allowed', 0);

        $this->assertFalse($detector->causedByLostConnection($write));
    }

    public function testDoesNotClaimAuthenticationExceptions(): void
    {
        $detector = new MongoDbLostConnectionDetector(new LostConnectionDetector());

        $this->assertFalse($detector->causedByLostConnection(new AuthenticationException('Denied')));
    }

    public function testDelegatesOtherExceptionsToTheInnerDetector(): void
    {
        $detector = new MongoDbLostConnectionDetector(new LostConnectionDetector());

        // The message matching of the inner detector still applies.
        $this->assertTrue($detector->causedByLostConnection(new RuntimeException('SQLSTATE[HY000] [2002] Connection refused')));
        $this->assertFalse($detector->causedByLostConnection(new RuntimeException('Syntax error')));
    }
}
