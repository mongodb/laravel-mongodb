<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Tests;

use Illuminate\Database\Events\MigrationEnded;
use Illuminate\Database\Events\MigrationFailed;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Event;
use RuntimeException;

use function bin2hex;
use function file_put_contents;
use function is_file;
use function mkdir;
use function random_bytes;
use function rmdir;
use function sys_get_temp_dir;
use function unlink;
use function version_compare;

class MigrationEventTest extends TestCase
{
    private string $migrationPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migrationPath = sys_get_temp_dir() . '/laravel-mongodb-migrations-' . bin2hex(random_bytes(8));
        mkdir($this->migrationPath, 0o777, true);
    }

    protected function tearDown(): void
    {
        $this->getConnection('mongodb')->getCollection('migrations')->drop();

        foreach (['2026_01_01_000001_empty.php', '2026_01_01_000002_failing.php'] as $file) {
            $path = $this->migrationPath . '/' . $file;
            if (is_file($path)) {
                unlink($path);
            }
        }

        rmdir($this->migrationPath);

        parent::tearDown();
    }

    public function testMigrationFailedIsDispatched(): void
    {
        if (version_compare(Application::VERSION, '13.41.0', '<')) {
            $this->markTestSkipped('MigrationFailed is dispatched from Laravel 13.41');
        }

        file_put_contents($this->migrationPath . '/2026_01_01_000002_failing.php', <<<'PHP'
<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        throw new RuntimeException('This migration fails');
    }

    public function down(): void
    {
    }
};
PHP,);

        $events = [];
        Event::listen(MigrationFailed::class, static function (MigrationFailed $event) use (&$events) {
            $events[] = $event;
        });

        $migrator = $this->app['migrator'];

        try {
            $migrator->run([$this->migrationPath]);
            $this->fail('A failing migration must propagate its exception.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('This migration fails', $e->getMessage());
        }

        $this->assertCount(1, $events);
        $this->assertSame('up', $events[0]->method);
        $this->assertSame('2026_01_01_000002_failing', $events[0]->name);
        $this->assertSame('This migration fails', $events[0]->exception->getMessage());
    }

    public function testMigrationEndedCarriesDuration(): void
    {
        if (version_compare(Application::VERSION, '13.45.0', '<')) {
            $this->markTestSkipped('MigrationEnded carries a duration from Laravel 13.45');
        }

        file_put_contents($this->migrationPath . '/2026_01_01_000001_empty.php', <<<'PHP'
<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
    }

    public function down(): void
    {
    }
};
PHP,);

        $events = [];
        Event::listen(MigrationEnded::class, static function (MigrationEnded $event) use (&$events) {
            $events[] = $event;
        });

        $migrator = $this->app['migrator'];
        $migrator->run([$this->migrationPath]);

        $this->assertCount(1, $events);
        $this->assertSame('up', $events[0]->method);
        $this->assertSame('2026_01_01_000001_empty', $events[0]->name);
        $this->assertIsFloat($events[0]->duration);
        $this->assertGreaterThanOrEqual(0.0, $events[0]->duration);
    }
}
