<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Tests\Eloquent;

use Carbon\Carbon;
use MongoDB\Laravel\Tests\Models\Item;
use MongoDB\Laravel\Tests\TestCase;

class ReorderRecordsTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Item::truncate();

        parent::tearDown();
    }

    public function testRecordsTakeTheirPositionInTheGivenOrder(): void
    {
        $first = Item::create(['name' => 'first']);
        $second = Item::create(['name' => 'second']);
        $third = Item::create(['name' => 'third']);

        Item::query()->reorderRecords('_id', 'position', [$third->getKey(), $first->getKey(), $second->getKey()]);

        $this->assertSame(
            ['third', 'first', 'second'],
            Item::orderBy('position')->pluck('name')->all(),
        );
        $this->assertSame([1, 2, 3], Item::orderBy('position')->pluck('position')->all());
    }

    public function testRecordsOutsideTheQueryAreLeftUntouched(): void
    {
        $sharp = Item::create(['name' => 'sharp', 'type' => 'sharp']);
        $blunt = Item::create(['name' => 'blunt', 'type' => 'blunt']);

        Item::where('type', 'sharp')->reorderRecords('_id', 'position', [$blunt->getKey(), $sharp->getKey()]);

        $this->assertSame(2, $sharp->fresh()->position);
        $this->assertNull($blunt->fresh()->position);
    }

    public function testUpdatedAtIsRefreshed(): void
    {
        Carbon::setTestNow('2026-01-01 10:00:00');
        $item = Item::create(['name' => 'item']);

        Carbon::setTestNow('2026-01-02 10:00:00');
        Item::query()->reorderRecords('_id', 'position', [$item->getKey()]);

        $this->assertEquals(Carbon::parse('2026-01-02 10:00:00'), $item->fresh()->updated_at);
    }
}
