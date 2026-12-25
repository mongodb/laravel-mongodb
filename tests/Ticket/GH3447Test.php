<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Tests\Ticket;

use Illuminate\Support\Facades\DB;
use MongoDB\Laravel\Tests\TestCase;

/** @see https://github.com/mongodb/laravel-mongodb/issues/3447 */
class GH3447Test extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The "migrate:fresh" command and the DatabaseMigrations and
        // RefreshDatabase traits run this command, which disconnects.
        $this->artisan('db:wipe', ['--database' => 'mongodb', '--force' => true])->assertSuccessful();
    }

    protected function tearDown(): void
    {
        DB::table('items')->truncate();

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
