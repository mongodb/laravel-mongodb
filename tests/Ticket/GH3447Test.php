<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Tests\Ticket;

use Illuminate\Support\Facades\DB;
use MongoDB\Laravel\Tests\TestCase;

use function uniqid;

/** @see https://github.com/mongodb/laravel-mongodb/issues/3447 */
class GH3447Test extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('database.connections.mongodb.database', 'gh3447_' . uniqid());
    }

    protected function setUp(): void
    {
        parent::setUp();

        // The "migrate:fresh" command and the DatabaseMigrations and
        // RefreshDatabase traits run this command, which disconnects.
        $this->artisan('db:wipe', ['--database' => 'mongodb', '--force' => true])->assertSuccessful();
    }

    protected function tearDown(): void
    {
        DB::connection('mongodb')->getDatabase()->drop();

        parent::tearDown();
    }

    public function testQueryLogAfterDbWipe(): void
    {
        DB::enableQueryLog();
        DB::table('items')->insert(['name' => 'foo']);

        $this->assertCount(1, DB::getQueryLog());
    }

    public function testTransactionAfterDbWipe(): void
    {
        DB::transaction(fn () => DB::table('items')->insert(['name' => 'foo']));

        $this->assertSame(1, DB::table('items')->count());
    }
}
