<?php

declare(strict_types=1);

namespace MongoDB\Laravel;

use Illuminate\Contracts\Database\LostConnectionDetector as LostConnectionDetectorContract;
use MongoDB\Driver\Exception\AuthenticationException;
use MongoDB\Driver\Exception\ConnectionException;
use MongoDB\Driver\Exception\ServerException;
use Throwable;

/**
 * Reports MongoDB driver connection errors as lost connections, delegating
 * every other exception to the inner detector. Consumers of the detector
 * contract, like the queue worker, stop cleanly instead of crashing.
 */
final class MongoDbLostConnectionDetector implements LostConnectionDetectorContract
{
    public function __construct(private readonly LostConnectionDetectorContract $detector)
    {
    }

    public function causedByLostConnection(Throwable $e): bool
    {
        if ($e instanceof ConnectionException && ! $e instanceof AuthenticationException) {
            return true;
        }

        // Write operations report a connection failure as a ServerException
        // (for example BulkWriteException), with the connection error as the
        // previous exception.
        if ($e instanceof ServerException) {
            $previous = $e->getPrevious();

            if ($previous instanceof ConnectionException && ! $previous instanceof AuthenticationException) {
                return true;
            }
        }

        return $this->detector->causedByLostConnection($e);
    }
}
