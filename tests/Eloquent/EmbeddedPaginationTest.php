<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Tests\Eloquent;

use MongoDB\Laravel\Tests\Models\User;
use MongoDB\Laravel\Tests\TestCase;

class EmbeddedPaginationTest extends TestCase
{
    public function testEmbedsManyPaginationUsesTheCustomPageNameInLinks(): void
    {
        $user = (new User())->setRawAttributes([
            'addresses' => [
                ['city' => 'New York'],
                ['city' => 'Paris'],
                ['city' => 'Brussels'],
            ],
        ]);
        $this->app['request']->query->set('address_page', '2');

        $results = $user->addresses()->paginate(1, pageName: 'address_page');

        self::assertSame(2, $results->currentPage());
        self::assertSame('Paris', $results->getCollection()->first()->city);
        self::assertSame($results->path() . '?address_page=3', $results->nextPageUrl());
    }
}
