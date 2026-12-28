<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Tests;

use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Mockery;
use MongoDB\BSON\ObjectId;
use MongoDB\Driver\Monitoring\CommandFailedEvent;
use MongoDB\Driver\Monitoring\CommandStartedEvent;
use MongoDB\Driver\Monitoring\CommandSubscriber;
use MongoDB\Driver\Monitoring\CommandSucceededEvent;
use MongoDB\Laravel\Relations\MorphTo;
use MongoDB\Laravel\Tests\Models\Address;
use MongoDB\Laravel\Tests\Models\Book;
use MongoDB\Laravel\Tests\Models\Client;
use MongoDB\Laravel\Tests\Models\Comment;
use MongoDB\Laravel\Tests\Models\CustomMorphClassUser;
use MongoDB\Laravel\Tests\Models\Group;
use MongoDB\Laravel\Tests\Models\Item;
use MongoDB\Laravel\Tests\Models\Label;
use MongoDB\Laravel\Tests\Models\Photo;
use MongoDB\Laravel\Tests\Models\Post;
use MongoDB\Laravel\Tests\Models\Role;
use MongoDB\Laravel\Tests\Models\Scoped;
use MongoDB\Laravel\Tests\Models\Skill;
use MongoDB\Laravel\Tests\Models\Soft;
use MongoDB\Laravel\Tests\Models\SqlUser;
use MongoDB\Laravel\Tests\Models\Studio;
use MongoDB\Laravel\Tests\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

use function collect;
use function restore_error_handler;
use function set_error_handler;

use const E_USER_DEPRECATED;

class RelationsTest extends TestCase
{
    public function tearDown(): void
    {
        Mockery::close();

        Relation::morphMap([], false);

        User::truncate();
        Client::truncate();
        Address::truncate();
        Book::truncate();
        Item::truncate();
        Role::truncate();
        Scoped::truncate();
        Group::truncate();
        Photo::truncate();
        Label::truncate();
        Skill::truncate();
        Soft::truncate();
        Studio::truncate();
        Post::truncate();
        Comment::truncate();

        parent::tearDown();
    }

    public function testHasMany(): void
    {
        $author = User::create(['name' => 'George R. R. Martin']);
        Book::create(['title' => 'A Game of Thrones', 'author_id' => $author->id]);
        Book::create(['title' => 'A Clash of Kings', 'author_id' => $author->id]);

        $books = $author->books;
        $this->assertCount(2, $books);

        $user = User::create(['name' => 'John Doe']);
        Item::create(['type' => 'knife', 'user_id' => $user->id]);
        Item::create(['type' => 'shield', 'user_id' => $user->id]);
        Item::create(['type' => 'sword', 'user_id' => $user->id]);
        Item::create(['type' => 'bag', 'user_id' => null]);

        $items = $user->items;
        $this->assertCount(3, $items);
    }

    public function testHasManyWithTrashed(): void
    {
        $user   = User::create(['name' => 'George R. R. Martin']);
        $first  = Soft::create(['title' => 'A Game of Thrones', 'user_id' => $user->id]);
        $second = Soft::create(['title' => 'The Witcher', 'user_id' => $user->id]);

        self::assertNull($first->deleted_at);
        self::assertEquals($user->id, $first->user->id);
        self::assertEquals([$first->id, $second->id], $user->softs->pluck('id')->toArray());

        $first->delete();
        $user->refresh();

        self::assertNotNull($first->deleted_at);
        self::assertEquals([$second->id], $user->softs->pluck('id')->toArray());
        self::assertEquals([$first->id, $second->id], $user->softsWithTrashed->pluck('id')->toArray());
    }

    #[DataProvider('provideCreateOrFindRelatedDocumentCases')]
    public function testCreateOrFindRelatedDocument(string $relationType, bool $uniqueIndex, bool $trashed): void
    {
        $studio = Studio::create();
        $user = User::create(['studio_id' => $studio->id]);
        $relation = match ($relationType) {
            'hasMany' => $user->softs(),
            'hasManyThrough' => $studio->hasManyThrough(Soft::class, User::class),
            'belongsToMany' => $user->belongsToMany(Soft::class),
        };

        $collection = (new Soft())->getConnection()->getCollection('soft');
        $index = $uniqueIndex ? $collection->createIndex(['title' => 1], ['unique' => true]) : null;

        try {
            $existing = $user->softs()->create(['title' => 'Original']);
            if ($relation instanceof BelongsToMany) {
                $relation->attach($existing);
            }

            $attributes = $uniqueIndex ? ['title' => $existing->title] : ['id' => $existing->id];
            $values = ['user_id' => $user->id, 'description' => 'Only used when creating'];

            if ($trashed) {
                $existing->delete();
                $result = $relation->createOrRestore($attributes, $values);
            } else {
                $result = $relation->createOrFirst($attributes, $values);
            }

            self::assertTrue($result->is($existing));
            self::assertFalse($result->wasRecentlyCreated);
            self::assertNull($result->description);
            self::assertFalse($result->fresh()->trashed());
            self::assertSame(1, Soft::withTrashed()->count());
            self::assertSame($existing->id, (clone $relation)->withoutTrashed()->firstOrFail()->id);
        } finally {
            if ($index !== null) {
                $collection->dropIndex($index);
            }
        }
    }

    public static function provideCreateOrFindRelatedDocumentCases(): iterable
    {
        foreach (['hasMany', 'hasManyThrough', 'belongsToMany'] as $relation) {
            yield $relation . ' createOrFirst by id' => [$relation, false, false];
            yield $relation . ' createOrFirst by unique title' => [$relation, true, false];
            yield $relation . ' createOrRestore by id' => [$relation, false, true];
            yield $relation . ' createOrRestore by unique title' => [$relation, true, true];
        }
    }

    public function testCreateOrRestoreByNonUniqueAttributeCreatesANewDocument(): void
    {
        $user = User::create();
        $existing = $user->softs()->create(['title' => 'Original']);
        $existing->delete();

        $result = $user->softs()->createOrRestore(['title' => $existing->title], ['user_id' => $user->id]);

        self::assertFalse($result->is($existing));
        self::assertTrue($result->wasRecentlyCreated);
        self::assertTrue($existing->fresh()->trashed());
        self::assertSame(2, $user->softs()->withTrashed()->count());
    }

    public function testCreateOrFirstRethrowsConflictOutsideTheRelation(): void
    {
        $existing = User::create()->softs()->create(['title' => 'Original']);
        $user = User::create();

        $this->expectException(UniqueConstraintViolationException::class);

        $user->softs()->createOrFirst(['id' => $existing->id]);
    }

    public function testBelongsTo(): void
    {
        $user = User::create(['name' => 'George R. R. Martin']);
        Book::create(['title' => 'A Game of Thrones', 'author_id' => $user->id]);
        $book = Book::create(['title' => 'A Clash of Kings', 'author_id' => $user->id]);

        $author = $book->author;
        $this->assertEquals('George R. R. Martin', $author->name);

        $user = User::create(['name' => 'John Doe']);
        $item = Item::create(['type' => 'sword', 'user_id' => $user->id]);

        $owner = $item->user;
        $this->assertEquals('John Doe', $owner->name);

        $book = Book::create(['title' => 'A Clash of Kings']);
        $this->assertNull($book->author);
    }

    public function testHasOne(): void
    {
        $user = User::create(['name' => 'John Doe']);
        Role::create(['type' => 'admin', 'user_id' => $user->id]);

        $role = $user->role;
        $this->assertEquals('admin', $role->type);
        $this->assertEquals($user->id, $role->user_id);

        $user = User::create(['name' => 'Jane Doe']);
        $role = new Role(['type' => 'user']);
        $user->role()->save($role);

        $role = $user->role;
        $this->assertEquals('user', $role->type);
        $this->assertEquals($user->id, $role->user_id);

        $user = User::where('name', 'Jane Doe')->first();
        $role = $user->role;
        $this->assertEquals('user', $role->type);
        $this->assertEquals($user->id, $role->user_id);
    }

    public function testWithBelongsTo(): void
    {
        $user = User::create(['name' => 'John Doe']);
        Item::create(['type' => 'knife', 'user_id' => $user->id]);
        Item::create(['type' => 'shield', 'user_id' => $user->id]);
        Item::create(['type' => 'sword', 'user_id' => $user->id]);
        Item::create(['type' => 'bag', 'user_id' => null]);

        $items = Item::with('user')->orderBy('user_id', 'desc')->get();

        $user = $items[0]->getRelation('user');
        $this->assertInstanceOf(User::class, $user);
        $this->assertEquals('John Doe', $user->name);
        $this->assertCount(1, $items[0]->getRelations());
        $this->assertNull($items[3]->getRelation('user'));
    }

    public function testWithHashMany(): void
    {
        $user = User::create(['name' => 'John Doe']);
        Item::create(['type' => 'knife', 'user_id' => $user->id]);
        Item::create(['type' => 'shield', 'user_id' => $user->id]);
        Item::create(['type' => 'sword', 'user_id' => $user->id]);
        Item::create(['type' => 'bag', 'user_id' => null]);

        $user = User::with('items')->find($user->id);

        $items = $user->getRelation('items');
        $this->assertCount(3, $items);
        $this->assertInstanceOf(Item::class, $items[0]);
    }

    public function testWithHasOne(): void
    {
        $user = User::create(['name' => 'John Doe']);
        Role::create(['type' => 'admin', 'user_id' => $user->id]);
        Role::create(['type' => 'guest', 'user_id' => $user->id]);

        $user = User::with('role')->find($user->id);

        $role = $user->getRelation('role');
        $this->assertInstanceOf(Role::class, $role);
        $this->assertEquals('admin', $role->type);
    }

    public function testEasyRelation(): void
    {
        // Has Many
        $user = User::create(['name' => 'John Doe']);
        $item = Item::create(['type' => 'knife']);
        $user->items()->save($item);

        $user  = User::find($user->id);
        $items = $user->items;
        $this->assertCount(1, $items);
        $this->assertInstanceOf(Item::class, $items[0]);
        $this->assertEquals($user->id, $items[0]->user_id);

        // Has one
        $user = User::create(['name' => 'John Doe']);
        $role = Role::create(['type' => 'admin']);
        $user->role()->save($role);

        $user = User::find($user->id);
        $role = $user->role;
        $this->assertInstanceOf(Role::class, $role);
        $this->assertEquals('admin', $role->type);
        $this->assertEquals($user->id, $role->user_id);
    }

    public function testBelongsToMany(): void
    {
        $user = User::create(['name' => 'John Doe']);

        // Add 2 clients
        $user->clients()->save(new Client(['name' => 'Pork Pies Ltd.']));
        $user->clients()->create(['name' => 'Buffet Bar Inc.']);

        // Refetch
        $user   = User::with('clients')->find($user->id);
        $client = Client::with('users')->first();

        // Check for relation attributes
        $this->assertArrayHasKey('user_ids', $client->getAttributes());
        $this->assertArrayHasKey('client_ids', $user->getAttributes());

        $clients = $user->getRelation('clients');
        $users   = $client->getRelation('users');

        $this->assertInstanceOf(Collection::class, $users);
        $this->assertInstanceOf(Collection::class, $clients);
        $this->assertInstanceOf(Client::class, $clients[0]);
        $this->assertInstanceOf(User::class, $users[0]);
        $this->assertCount(2, $user->clients);
        $this->assertCount(1, $client->users);

        // Now create a new user to an existing client
        $user = $client->users()->create(['name' => 'Jane Doe']);

        $this->assertInstanceOf(Collection::class, $user->clients);
        $this->assertInstanceOf(Client::class, $user->clients->first());
        $this->assertCount(1, $user->clients);

        // Get user and unattached client
        $user   = User::where('name', '=', 'Jane Doe')->first();
        $client = Client::Where('name', '=', 'Buffet Bar Inc.')->first();

        // Check the models are what they should be
        $this->assertInstanceOf(Client::class, $client);
        $this->assertInstanceOf(User::class, $user);

        // Assert they are not attached
        $this->assertNotContains($client->id, $user->client_ids);
        $this->assertNotContains($user->id, $client->user_ids);
        $this->assertCount(1, $user->clients);
        $this->assertCount(1, $client->users);

        // Attach the client to the user
        $user->clients()->attach($client);

        // Get the new user model
        $user   = User::where('name', '=', 'Jane Doe')->first();
        $client = Client::Where('name', '=', 'Buffet Bar Inc.')->first();

        // Assert they are attached
        $this->assertContains($client->id, $user->client_ids);
        $this->assertContains($user->id, $client->user_ids);
        $this->assertCount(2, $user->clients);
        $this->assertCount(2, $client->users);

        // Detach clients from user
        $user->clients()->sync([]);

        // Get the new user model
        $user   = User::where('name', '=', 'Jane Doe')->first();
        $client = Client::Where('name', '=', 'Buffet Bar Inc.')->first();

        // Assert they are not attached
        $this->assertNotContains($client->id, $user->client_ids);
        $this->assertNotContains($user->id, $client->user_ids);
        $this->assertCount(0, $user->clients);
        $this->assertCount(1, $client->users);
    }

    /** @param list<null> $arguments */
    #[TestWith([[]], 'omitted IDs')]
    #[TestWith([[null]], 'explicit null')]
    public function testBelongsToManyDetachAllClearsBothSides(array $arguments): void
    {
        $user = User::create(['name' => 'Before detach']);
        $staleUser = User::query()->findOrFail($user->id);
        $first = Client::create(['name' => 'First client']);
        $second = Client::create(['name' => 'Second client']);
        $user->clients()->attach([$first->id, $second->id]);

        $detached = $staleUser->clients()->detach(...$arguments);
        self::assertCount(0, $user->clients()->get());

        $user->update(['name' => 'After detach']);
        self::assertCount(0, $first->users()->get());
        self::assertCount(0, $second->users()->get());
        self::assertSame([], $user->refresh()->client_ids);
        self::assertSame([], $first->refresh()->user_ids);
        self::assertSame([], $second->refresh()->user_ids);
        self::assertSame(2, $detached);
    }

    /**
     * @param class-string<Model> $parentClass
     * @param class-string<Model> $relatedClass
     */
    #[TestWith([User::class, 'clients', Client::class, 'users'], 'belongs to many')]
    #[TestWith([User::class, 'labels', Label::class, 'users'], 'morph to many')]
    #[TestWith([Label::class, 'users', User::class, 'labels'], 'morphed by many')]
    public function testDetachEmptyArrayDoesNotWrite(
        string $parentClass,
        string $relation,
        string $relatedClass,
        string $inverse,
    ): void {
        $parent = $parentClass::create(['name' => 'Parent']);
        $related = $relatedClass::create(['name' => 'Related']);
        $parent->{$relation}()->attach($related);

        $subscriber = new class implements CommandSubscriber {
            public array $updates = [];

            public function commandStarted(CommandStartedEvent $event): void
            {
                if ($event->getCommandName() === 'update') {
                    $this->updates[] = $event->getCommand();
                }
            }

            public function commandFailed(CommandFailedEvent $event): void
            {
            }

            public function commandSucceeded(CommandSucceededEvent $event): void
            {
            }
        };

        $manager = $this->getConnection('mongodb')->getMongoClient()->getManager();
        $manager->addSubscriber($subscriber);
        try {
            self::assertSame(0, $parent->{$relation}()->detach([]));
        } finally {
            $manager->removeSubscriber($subscriber);
        }

        self::assertCount(0, $subscriber->updates);
        self::assertCount(1, $parent->refresh()->{$relation}()->get());
        self::assertCount(1, $related->refresh()->{$inverse}()->get());
    }

    public function testBelongsToManyDetachesEloquentCollectionWithCustomKeys(): void
    {
        $client = Client::create(['cclient_id' => 'client']);
        $first = Skill::create(['cskill_id' => 'php', 'name' => 'PHP']);
        $second = Skill::create(['cskill_id' => 'laravel', 'name' => 'Laravel']);
        $client->skillsWithCustomKeys()->attach([$first->cskill_id, $second->cskill_id]);

        self::assertSame(1, $client->skillsWithCustomKeys()->detach(new Collection([$first])));
        self::assertSame([$second->cskill_id], $client->refresh()->cskill_ids);
        self::assertSame([], $first->refresh()->cclient_ids);
        self::assertSame([$client->cclient_id], $second->refresh()->cclient_ids);
    }

    #[DataProvider('provideWritesWithPivotAttributes')]
    public function testBelongsToManyDeprecatesPivotAttributes(Closure $write): void
    {
        $user = User::create(['name' => 'John Doe']);
        $client = Client::create(['name' => 'Pork Pies Ltd.']);

        $deprecations = $this->collectDeprecations(fn () => $write($user->clients(), $client));

        $this->assertCount(1, $deprecations);
        $this->assertStringContainsString('[price]', $deprecations[0]);
    }

    public function testBelongsToManyDeprecatesOncePerRecordWithPivotAttributesInSync(): void
    {
        $user = User::create(['name' => 'John Doe']);
        $first = Client::create(['name' => 'Pork Pies Ltd.']);
        $second = Client::create(['name' => 'Buffet Bar Inc.']);

        $deprecations = $this->collectDeprecations(fn () => $user->clients()->sync([
            $first->id => ['price' => 200],
            $second->id => ['price' => 300],
            Client::create(['name' => 'Acme'])->id => [],
        ]));

        $this->assertCount(2, $deprecations);
    }

    public function testBelongsToManyStillAttachesWhenPivotAttributesAreIgnored(): void
    {
        $user = User::create(['name' => 'John Doe']);
        $client = Client::create(['name' => 'Pork Pies Ltd.']);

        $this->collectDeprecations(fn () => $user->clients()->attach($client, ['price' => 200]));

        $this->assertSame([$client->id], $user->fresh()->client_ids);
    }

    public function testBelongsToManyAdvisesAnEmbeddedRelationForADocumentParent(): void
    {
        $user = User::create(['name' => 'John Doe']);
        $client = Client::create(['name' => 'Pork Pies Ltd.']);

        $deprecations = $this->collectDeprecations(fn () => $user->clients()->attach($client, ['price' => 200]));

        $this->assertStringContainsString('embedsMany', $deprecations[0]);
    }

    public function testBelongsToManyDoesNotAdviseAnEmbeddedRelationForASqlParent(): void
    {
        $user = new SqlUser();
        $skill = Skill::create(['name' => 'Laravel']);

        $deprecations = $this->collectDeprecations(fn () => $user->skills()->attach($skill, ['level' => 3]));

        $this->assertStringNotContainsString('embedsMany', $deprecations[0]);
        $this->assertStringContainsString('a model of its own', $deprecations[0]);
    }

    public function testBelongsToManyDoesNotDeprecateWithoutPivotAttributes(): void
    {
        $user = User::create(['name' => 'John Doe']);
        $client = Client::create(['name' => 'Pork Pies Ltd.']);

        $deprecations = $this->collectDeprecations(fn () => $user->clients()->attach($client));

        $this->assertSame([], $deprecations);
    }

    #[DataProvider('provideMorphToManyWritesWithPivotAttributes')]
    public function testMorphToManyDeprecatesPivotAttributes(Closure $write): void
    {
        $user = User::create(['name' => 'John Doe']);
        $label = Label::create(['name' => 'ddd']);

        $deprecations = $this->collectDeprecations(fn () => $write($user->labels(), $label));

        $this->assertCount(1, $deprecations);
        $this->assertStringContainsString('[price]', $deprecations[0]);
    }

    public static function provideMorphToManyWritesWithPivotAttributes(): iterable
    {
        yield 'attach' => [fn (MorphToMany $relation, Label $label) => $relation->attach($label, ['price' => 200])];
        yield 'save' => [fn (MorphToMany $relation, Label $label) => $relation->save($label, ['price' => 200])];
        yield 'create' => [fn (MorphToMany $relation) => $relation->create(['name' => 'Acme'], ['price' => 200])];
        yield 'sync' => [fn (MorphToMany $relation, Label $label) => $relation->sync([$label->id => ['price' => 200]])];
        yield 'syncWithPivotValues' => [fn (MorphToMany $relation, Label $label) => $relation->syncWithPivotValues([$label->id], ['price' => 200])];
        yield 'updateExistingPivot' => [fn (MorphToMany $relation, Label $label) => $relation->updateExistingPivot($label->id, ['price' => 200])];
    }

    public function testMorphToManyDeprecatesOncePerRecordWithPivotAttributesInSync(): void
    {
        $user = User::create(['name' => 'John Doe']);
        $first = Label::create(['name' => 'ddd']);
        $second = Label::create(['name' => 'cqrs']);

        $deprecations = $this->collectDeprecations(fn () => $user->labels()->sync([
            $first->id => ['price' => 200],
            $second->id => ['price' => 300],
            Label::create(['name' => 'acme'])->id => [],
        ]));

        $this->assertCount(2, $deprecations);
    }

    public function testBelongsToManyHydratesAnEmptyPivot(): void
    {
        $user = User::create(['name' => 'John Doe']);
        $user->clients()->attach(Client::create(['name' => 'Pork Pies Ltd.']));

        $client = $user->clients()->first();

        $this->assertSame([], $client->pivot->attributesToArray());
    }

    public function testMorphToManyHydratesAnEmptyPivot(): void
    {
        $user = User::create(['name' => 'John Doe']);
        $user->labels()->attach(Label::create(['name' => 'ddd']));

        $label = $user->labels()->first();

        $this->assertSame(['labelled_type' => User::class], $label->pivot->attributesToArray());
    }

    public function testBelongsToManySyncsABaseCollectionOfIds(): void
    {
        $user = User::create(['name' => 'John Doe']);
        $client = Client::create(['name' => 'Pork Pies Ltd.']);

        $user->clients()->sync(collect([$client->id]));

        $this->assertSame([$client->id], $user->fresh()->client_ids);
    }

    public static function provideWritesWithPivotAttributes(): iterable
    {
        yield 'attach' => [fn (BelongsToMany $relation, Client $client) => $relation->attach($client, ['price' => 200])];
        yield 'save' => [fn (BelongsToMany $relation, Client $client) => $relation->save($client, ['price' => 200])];
        yield 'create' => [fn (BelongsToMany $relation) => $relation->create(['name' => 'Acme'], ['price' => 200])];
        yield 'sync' => [fn (BelongsToMany $relation, Client $client) => $relation->sync([$client->id => ['price' => 200]])];
        yield 'syncWithPivotValues' => [fn (BelongsToMany $relation, Client $client) => $relation->syncWithPivotValues([$client->id], ['price' => 200])];
        yield 'updateExistingPivot' => [fn (BelongsToMany $relation, Client $client) => $relation->updateExistingPivot($client->id, ['price' => 200])];
    }

    /** @return list<string> */
    private function collectDeprecations(Closure $callback): array
    {
        $deprecations = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$deprecations): bool {
            $deprecations[] = $errstr;

            return true;
        }, E_USER_DEPRECATED);

        try {
            $callback();
        } finally {
            restore_error_handler();
        }

        return $deprecations;
    }

    public function testBelongsToManyAttachesExistingModels(): void
    {
        $user = User::create(['name' => 'John Doe', 'client_ids' => ['1234523']]);

        $clients = [
            Client::create(['name' => 'Pork Pies Ltd.'])->id,
            Client::create(['name' => 'Buffet Bar Inc.'])->id,
        ];

        $moreClients = [
            Client::create(['name' => 'synced Boloni Ltd.'])->id,
            Client::create(['name' => 'synced Meatballs Inc.'])->id,
        ];

        // Sync multiple records
        $user->clients()->sync($clients);

        $user = User::with('clients')->find($user->id);

        // Assert non attached ID's are detached successfully
        $this->assertNotContains('1234523', $user->client_ids);

        // Assert there are two client objects in the relationship
        $this->assertCount(2, $user->clients);

        // Add more clients
        $user->clients()->sync($moreClients);

        // Refetch
        $user = User::with('clients')->find($user->id);

        // Assert there are now still 2 client objects in the relationship
        $this->assertCount(2, $user->clients);

        // Assert that the new relationships name start with synced
        $this->assertStringStartsWith('synced', $user->clients[0]->name);
        $this->assertStringStartsWith('synced', $user->clients[1]->name);
    }

    public function testBelongsToManySync(): void
    {
        // create test instances
        $user    = User::create(['name' => 'Hans Thomas']);
        $client1 = Client::create(['name' => 'Pork Pies Ltd.']);
        $client2 = Client::create(['name' => 'Buffet Bar Inc.']);

        // Sync multiple
        $user->clients()->sync([$client1->id, $client2->id]);
        $this->assertCount(2, $user->clients);

        // Sync single wrapped by an array
        $user->clients()->sync([$client1->id]);
        $user->load('clients');

        $this->assertCount(1, $user->clients);
        self::assertTrue($user->clients->first()->is($client1));

        // Sync single model
        $user->clients()->sync($client2);
        $user->load('clients');

        $this->assertCount(1, $user->clients);
        self::assertTrue($user->clients->first()->is($client2));
    }

    public function testBelongsToManyAttachArray(): void
    {
        $user    = User::create(['name' => 'John Doe']);
        $client1 = Client::create(['name' => 'Test 1'])->id;
        $client2 = Client::create(['name' => 'Test 2'])->id;

        $user->clients()->attach([$client1, $client2]);
        $this->assertCount(2, $user->clients);
    }

    public function testBelongsToManyAttachEloquentCollection(): void
    {
        User::create(['name' => 'John Doe']);
        $client1    = Client::create(['name' => 'Test 1']);
        $client2    = Client::create(['name' => 'Test 2']);
        $collection = new Collection([$client1, $client2]);

        $user = User::where('name', '=', 'John Doe')->first();
        $user->clients()->attach($collection);
        $this->assertCount(2, $user->clients);
    }

    public function testBelongsToManySyncWithCustomKeys(): void
    {
        $client = Client::create(['cclient_id' => (string) (new ObjectId()), 'years' => '5']);
        $skill1    = Skill::create(['cskill_id' => (string) (new ObjectId()), 'name' => 'PHP']);
        $skill2    = Skill::create(['cskill_id' => (string) (new ObjectId()), 'name' => 'Laravel']);

        $client = Client::query()->find($client->id);
        $client->skillsWithCustomKeys()->sync([$skill1->cskill_id, $skill2->cskill_id]);
        $this->assertCount(2, $client->skillsWithCustomKeys);

        self::assertIsString($skill1->cskill_id);
        self::assertContains($skill1->cskill_id, $client->skillsWithCustomKeys->pluck('cskill_id'));
        self::assertNotContains($skill1->id, $client->skillsWithCustomKeys->pluck('cskill_id'));

        self::assertIsString($skill2->cskill_id);
        self::assertContains($skill2->cskill_id, $client->skillsWithCustomKeys->pluck('cskill_id'));
        self::assertNotContains($skill2->id, $client->skillsWithCustomKeys->pluck('cskill_id'));

        $check = Skill::query()->find($skill1->id);
        self::assertIsString($check->cskill_id);
        self::assertContains($check->cskill_id, $client->skillsWithCustomKeys->pluck('cskill_id'));
        self::assertNotContains($check->id, $client->skillsWithCustomKeys->pluck('cskill_id'));

        $check = Skill::query()->find($skill2->id);
        self::assertIsString($check->cskill_id);
        self::assertContains($check->cskill_id, $client->skillsWithCustomKeys->pluck('cskill_id'));
        self::assertNotContains($check->id, $client->skillsWithCustomKeys->pluck('cskill_id'));
    }

    public function testBelongsToManySyncModelWithCustomKeys(): void
    {
        $client = Client::create(['cclient_id' => (string) (new ObjectId()), 'years' => '5']);
        $skill1    = Skill::create(['cskill_id' => (string) (new ObjectId()), 'name' => 'PHP']);

        $client = Client::query()->find($client->id);
        $client->skillsWithCustomKeys()->sync($skill1);
        $this->assertCount(1, $client->skillsWithCustomKeys);

        self::assertIsString($skill1->cskill_id);
        self::assertContains($skill1->cskill_id, $client->skillsWithCustomKeys->pluck('cskill_id'));
        self::assertNotContains($skill1->id, $client->skillsWithCustomKeys->pluck('cskill_id'));

        $check = Skill::query()->find($skill1->id);
        self::assertIsString($check->id);
        self::assertContains($check->cskill_id, $client->skillsWithCustomKeys->pluck('cskill_id'));
        self::assertNotContains($check->id, $client->skillsWithCustomKeys->pluck('cskill_id'));
    }

    public function testBelongsToManySyncEloquentCollectionWithCustomKeys(): void
    {
        $client = Client::create(['cclient_id' => (string) (new ObjectId()), 'years' => '5']);
        $skill1    = Skill::create(['cskill_id' => (string) (new ObjectId()), 'name' => 'PHP']);
        $skill2    = Skill::create(['cskill_id' => (string) (new ObjectId()), 'name' => 'Laravel']);
        $collection = new Collection([$skill1, $skill2]);

        $client = Client::query()->find($client->id);
        $client->skillsWithCustomKeys()->sync($collection);
        $this->assertCount(2, $client->skillsWithCustomKeys);

        self::assertIsString($skill1->cskill_id);
        self::assertContains($skill1->cskill_id, $client->skillsWithCustomKeys->pluck('cskill_id'));
        self::assertNotContains($skill1->id, $client->skillsWithCustomKeys->pluck('cskill_id'));

        self::assertIsString($skill2->cskill_id);
        self::assertContains($skill2->cskill_id, $client->skillsWithCustomKeys->pluck('cskill_id'));
        self::assertNotContains($skill2->id, $client->skillsWithCustomKeys->pluck('cskill_id'));

        $check = Skill::query()->find($skill1->id);
        self::assertIsString($check->cskill_id);
        self::assertContains($check->cskill_id, $client->skillsWithCustomKeys->pluck('cskill_id'));
        self::assertNotContains($check->id, $client->skillsWithCustomKeys->pluck('cskill_id'));

        $check = Skill::query()->find($skill2->id);
        self::assertIsString($check->cskill_id);
        self::assertContains($check->cskill_id, $client->skillsWithCustomKeys->pluck('cskill_id'));
        self::assertNotContains($check->id, $client->skillsWithCustomKeys->pluck('cskill_id'));
    }

    public function testBelongsToManyAttachWithCustomKeys(): void
    {
        $client = Client::create(['cclient_id' => (string) (new ObjectId()), 'years' => '5']);
        $skill1    = Skill::create(['cskill_id' => (string) (new ObjectId()), 'name' => 'PHP']);
        $skill2    = Skill::create(['cskill_id' => (string) (new ObjectId()), 'name' => 'Laravel']);

        $client = Client::query()->find($client->id);
        $client->skillsWithCustomKeys()->attach([$skill1->cskill_id, $skill2->cskill_id]);
        $this->assertCount(2, $client->skillsWithCustomKeys);

        self::assertIsString($skill1->cskill_id);
        self::assertContains($skill1->cskill_id, $client->skillsWithCustomKeys->pluck('cskill_id'));
        self::assertNotContains($skill1->id, $client->skillsWithCustomKeys->pluck('cskill_id'));

        self::assertIsString($skill2->cskill_id);
        self::assertContains($skill2->cskill_id, $client->skillsWithCustomKeys->pluck('cskill_id'));
        self::assertNotContains($skill2->id, $client->skillsWithCustomKeys->pluck('cskill_id'));

        $check = Skill::query()->find($skill1->id);
        self::assertIsString($check->cskill_id);
        self::assertContains($check->cskill_id, $client->skillsWithCustomKeys->pluck('cskill_id'));
        self::assertNotContains($check->id, $client->skillsWithCustomKeys->pluck('cskill_id'));

        $check = Skill::query()->find($skill2->id);
        self::assertIsString($check->cskill_id);
        self::assertContains($check->cskill_id, $client->skillsWithCustomKeys->pluck('cskill_id'));
        self::assertNotContains($check->id, $client->skillsWithCustomKeys->pluck('cskill_id'));
    }

    public function testBelongsToManyAttachModelWithCustomKeys(): void
    {
        $client = Client::create(['cclient_id' => (string) (new ObjectId()), 'years' => '5']);
        $skill1    = Skill::create(['cskill_id' => (string) (new ObjectId()), 'name' => 'PHP']);

        $client = Client::query()->find($client->id);
        $client->skillsWithCustomKeys()->attach($skill1);
        $this->assertCount(1, $client->skillsWithCustomKeys);

        self::assertIsString($skill1->cskill_id);
        self::assertContains($skill1->cskill_id, $client->skillsWithCustomKeys->pluck('cskill_id'));
        self::assertNotContains($skill1->id, $client->skillsWithCustomKeys->pluck('cskill_id'));

        $check = Skill::query()->find($skill1->id);
        self::assertIsString($check->id);
        self::assertContains($check->cskill_id, $client->skillsWithCustomKeys->pluck('cskill_id'));
        self::assertNotContains($check->id, $client->skillsWithCustomKeys->pluck('cskill_id'));
    }

    public function testBelongsToManyRejectsOperatorForeignKey(): void
    {
        $client = Client::create(['cclient_id' => (string) (new ObjectId()), 'years' => '5']);

        // An operator document planted into the custom parent key (as request input
        // parsed to a PHP array would be) must not resolve into an arbitrary document.
        $client->cclient_id = ['$ne' => null];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot contain the MongoDB operator "$ne"');

        $client->skillsWithCustomKeys()->get();
    }

    public function testBelongsToManyAttachEloquentCollectionWithCustomKeys(): void
    {
        $client = Client::create(['cclient_id' => (string) (new ObjectId()), 'years' => '5']);
        $skill1    = Skill::create(['cskill_id' => (string) (new ObjectId()), 'name' => 'PHP']);
        $skill2    = Skill::create(['cskill_id' => (string) (new ObjectId()), 'name' => 'Laravel']);
        $collection = new Collection([$skill1, $skill2]);

        $client = Client::query()->find($client->id);
        $client->skillsWithCustomKeys()->attach($collection);
        $this->assertCount(2, $client->skillsWithCustomKeys);

        self::assertIsString($skill1->cskill_id);
        self::assertContains($skill1->cskill_id, $client->skillsWithCustomKeys->pluck('cskill_id'));
        self::assertNotContains($skill1->id, $client->skillsWithCustomKeys->pluck('cskill_id'));

        self::assertIsString($skill2->cskill_id);
        self::assertContains($skill2->cskill_id, $client->skillsWithCustomKeys->pluck('cskill_id'));
        self::assertNotContains($skill2->id, $client->skillsWithCustomKeys->pluck('cskill_id'));

        $check = Skill::query()->find($skill1->id);
        self::assertIsString($check->cskill_id);
        self::assertContains($check->cskill_id, $client->skillsWithCustomKeys->pluck('cskill_id'));
        self::assertNotContains($check->id, $client->skillsWithCustomKeys->pluck('cskill_id'));

        $check = Skill::query()->find($skill2->id);
        self::assertIsString($check->cskill_id);
        self::assertContains($check->cskill_id, $client->skillsWithCustomKeys->pluck('cskill_id'));
        self::assertNotContains($check->id, $client->skillsWithCustomKeys->pluck('cskill_id'));
    }

    public function testBelongsToManyDetachWithCustomKeys(): void
    {
        $client = Client::create(['cclient_id' => (string) (new ObjectId()), 'years' => '5']);
        $skill1    = Skill::create(['cskill_id' => (string) (new ObjectId()), 'name' => 'PHP']);
        $skill2    = Skill::create(['cskill_id' => (string) (new ObjectId()), 'name' => 'Laravel']);

        $client = Client::query()->find($client->id);
        $client->skillsWithCustomKeys()->sync([$skill1->cskill_id, $skill2->cskill_id]);
        $this->assertCount(2, $client->skillsWithCustomKeys);

        $client->skillsWithCustomKeys()->detach($skill1->cskill_id);
        $client->load('skillsWithCustomKeys'); // Reload the relationship based on the latest pivot column's data
        $this->assertCount(1, $client->skillsWithCustomKeys);

        self::assertIsString($skill1->cskill_id);
        self::assertNotContains($skill1->cskill_id, $client->skillsWithCustomKeys->pluck('cskill_id'));
        self::assertNotContains($skill1->id, $client->skillsWithCustomKeys->pluck('cskill_id'));

        self::assertIsString($skill2->cskill_id);
        self::assertContains($skill2->cskill_id, $client->skillsWithCustomKeys->pluck('cskill_id'));
        self::assertNotContains($skill2->id, $client->skillsWithCustomKeys->pluck('cskill_id'));

        $check = Skill::query()->find($skill1->id);
        self::assertIsString($check->cskill_id);
        self::assertNotContains($check->cskill_id, $client->skillsWithCustomKeys->pluck('cskill_id'));
        self::assertNotContains($check->id, $client->skillsWithCustomKeys->pluck('cskill_id'));

        $check = Skill::query()->find($skill2->id);
        self::assertIsString($check->cskill_id);
        self::assertContains($check->cskill_id, $client->skillsWithCustomKeys->pluck('cskill_id'));
        self::assertNotContains($check->id, $client->skillsWithCustomKeys->pluck('cskill_id'));
    }

    public function testBelongsToManyDetachModelWithCustomKeys(): void
    {
        $client = Client::create(['cclient_id' => (string) (new ObjectId()), 'years' => '5']);
        $skill1    = Skill::create(['cskill_id' => (string) (new ObjectId()), 'name' => 'PHP']);
        $skill2    = Skill::create(['cskill_id' => (string) (new ObjectId()), 'name' => 'Laravel']);

        $client = Client::query()->find($client->id);
        $client->skillsWithCustomKeys()->sync([$skill1->cskill_id, $skill2->cskill_id]);
        $this->assertCount(2, $client->skillsWithCustomKeys);

        $client->skillsWithCustomKeys()->detach($skill1);
        $client->load('skillsWithCustomKeys'); // Reload the relationship based on the latest pivot column's data
        $this->assertCount(1, $client->skillsWithCustomKeys);

        self::assertIsString($skill1->cskill_id);
        self::assertNotContains($skill1->cskill_id, $client->skillsWithCustomKeys->pluck('cskill_id'));
        self::assertNotContains($skill1->id, $client->skillsWithCustomKeys->pluck('cskill_id'));

        self::assertIsString($skill2->cskill_id);
        self::assertContains($skill2->cskill_id, $client->skillsWithCustomKeys->pluck('cskill_id'));
        self::assertNotContains($skill2->id, $client->skillsWithCustomKeys->pluck('cskill_id'));

        $check = Skill::query()->find($skill1->id);
        self::assertIsString($check->cskill_id);
        self::assertNotContains($check->cskill_id, $client->skillsWithCustomKeys->pluck('cskill_id'));
        self::assertNotContains($check->id, $client->skillsWithCustomKeys->pluck('cskill_id'));

        $check = Skill::query()->find($skill2->id);
        self::assertIsString($check->cskill_id);
        self::assertContains($check->cskill_id, $client->skillsWithCustomKeys->pluck('cskill_id'));
        self::assertNotContains($check->id, $client->skillsWithCustomKeys->pluck('cskill_id'));
    }

    public function testBelongsToManySyncAlreadyPresent(): void
    {
        $user    = User::create(['name' => 'John Doe']);
        $client1 = Client::create(['name' => 'Test 1'])->id;
        $client2 = Client::create(['name' => 'Test 2'])->id;

        $user->clients()->sync([$client1, $client2]);
        $this->assertCount(2, $user->clients);

        $user = User::where('name', '=', 'John Doe')->first();
        $user->clients()->sync([$client1]);
        $this->assertCount(1, $user->clients);

        $user = User::where('name', '=', 'John Doe')->first()->toArray();
        $this->assertCount(1, $user['client_ids']);
    }

    public function testBelongsToManyCustom(): void
    {
        $user  = User::create(['name' => 'John Doe']);
        $group = $user->groups()->create(['name' => 'Admins']);

        // Refetch
        $user  = User::find($user->id);
        $group = Group::find($group->id);

        // Check for custom relation attributes
        $this->assertArrayHasKey('users', $group->getAttributes());
        $this->assertArrayHasKey('groups', $user->getAttributes());

        // Assert they are attached
        $this->assertContains($group->id, $user->groups->pluck('id')->toArray());
        $this->assertContains($user->id, $group->users->pluck('id')->toArray());
        $this->assertEquals($group->id, $user->groups()->first()->id);
        $this->assertEquals($user->id, $group->users()->first()->id);
    }

    public function testMorph(): void
    {
        $user   = User::create(['name' => 'John Doe']);
        $client = Client::create(['name' => 'Jane Doe']);

        $photo = Photo::create(['url' => 'http://graph.facebook.com/john.doe/picture']);
        $photo = $user->photos()->save($photo);

        $this->assertEquals(1, $user->photos->count());
        $this->assertEquals($photo->id, $user->photos->first()->id);

        $user = User::find($user->id);
        $this->assertEquals(1, $user->photos->count());
        $this->assertEquals($photo->id, $user->photos->first()->id);

        $photo = Photo::create(['url' => 'http://graph.facebook.com/jane.doe/picture']);
        $client->photo()->save($photo);

        $this->assertNotNull($client->photo);
        $this->assertEquals($photo->id, $client->photo->id);

        $client = Client::find($client->id);
        $this->assertNotNull($client->photo);
        $this->assertEquals($photo->id, $client->photo->id);

        $photo = Photo::first();
        $this->assertEquals($photo->hasImage->name, $user->name);

        // eager load
        $user      = User::with('photos')->find($user->id);
        $relations = $user->getRelations();
        $this->assertArrayHasKey('photos', $relations);
        $this->assertEquals(1, $relations['photos']->count());

        // inverse eager load
        $photos    = Photo::with('hasImage')->get();
        $relations = $photos[0]->getRelations();
        $this->assertArrayHasKey('hasImage', $relations);
        $this->assertInstanceOf(User::class, $photos[0]->hasImage);

        $relations = $photos[1]->getRelations();
        $this->assertArrayHasKey('hasImage', $relations);
        $this->assertInstanceOf(Client::class, $photos[1]->hasImage);

        // inverse relationship
        $photo = Photo::query()->create(['url' => 'https://graph.facebook.com/hans.thomas/picture']);
        $client = Client::create(['name' => 'Hans Thomas']);
        $photo->hasImage()->associate($client)->save();

        $this->assertCount(1, $photo->hasImage()->get());
        $this->assertInstanceOf(Client::class, $photo->hasImage);
        $this->assertEquals($client->id, $photo->hasImage->id);

        // inverse with custom ownerKey
        $photo = Photo::query()->create(['url' => 'https://graph.facebook.com/young.gerald/picture']);
        $client = Client::create(['cclient_id' => (string) (new ObjectId()), 'name' => 'Young Gerald']);
        $photo->hasImageWithCustomOwnerKey()->associate($client)->save();

        $this->assertCount(1, $photo->hasImageWithCustomOwnerKey()->get());
        $this->assertInstanceOf(Client::class, $photo->hasImageWithCustomOwnerKey);
        $this->assertEquals($client->cclient_id, $photo->has_image_with_custom_owner_key_id);
        $this->assertEquals($client->id, $photo->hasImageWithCustomOwnerKey->id);

        // inverse eager load with custom ownerKey
        $photos    = Photo::with('hasImageWithCustomOwnerKey')->get();
        $check = $photos->last();
        $relations = $check->getRelations();
        $this->assertArrayHasKey('hasImageWithCustomOwnerKey', $relations);
        $this->assertInstanceOf(Client::class, $check->hasImageWithCustomOwnerKey);
    }

    public function testMorphToRejectsOperatorForeignKey(): void
    {
        $user  = User::create(['name' => 'Secret User']);
        $photo = Photo::create(['url' => 'http://example.com/p.jpg']);
        $photo->hasImage()->associate($user)->save();

        // An operator document planted into the raw morph foreign key (as request input
        // parsed to a PHP array would be) must not resolve into an arbitrary document.
        $photo->has_image_id = ['$ne' => null];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot contain the MongoDB operator "$ne"');

        $photo->hasImage()->first();
    }

    public function testHasManyWithObjectIdCastForeignKey(): void
    {
        $author = User::create(['name' => 'George R. R. Martin']);
        $other  = User::create(['name' => 'John Doe']);

        $author->posts()->create(['title' => 'A Game of Thrones']);
        $author->posts()->create(['title' => 'A Clash of Kings']);
        $other->posts()->create(['title' => 'Nothing']);

        // The foreign key is stored as a native ObjectId and exposed as a string
        $document = DB::connection('mongodb')->getCollection('posts')->findOne(['title' => 'A Game of Thrones']);
        $this->assertInstanceOf(ObjectId::class, $document['author_id']);
        $this->assertSame($author->id, (string) $document['author_id']);
        $this->assertSame($author->id, Post::firstWhere('title', 'A Game of Thrones')->author_id);

        // Lazy loading
        $this->assertCount(2, $author->posts);
        $this->assertSame(2, $author->posts()->count());
        $this->assertCount(1, $other->posts);

        // Eager loading
        $users = User::with('posts')->orderBy('name')->get();
        $this->assertCount(2, $users[0]->posts);
        $this->assertCount(1, $users[1]->posts);

        // Relation existence and aggregate
        $this->assertSame([$author->id], User::has('posts', '>', 1)->pluck('id')->all());
        $this->assertSame(2, User::withCount('posts')->find($author->id)->posts_count);

        // Inverse relation
        $post = Post::firstWhere('title', 'A Clash of Kings');
        $this->assertSame($author->id, $post->author->id);
        $this->assertSame($author->id, Post::with('author')->find($post->id)->author->id);

        // Direct query by string
        $this->assertCount(2, Post::where('author_id', $author->id)->get());
        $this->assertCount(3, Post::whereIn('author_id', [$author->id, $other->id])->get());
    }

    public function testMorphManyWithObjectIdCastForeignKey(): void
    {
        $author = User::create(['name' => 'John Doe']);
        $post   = Post::create(['title' => 'A Game of Thrones']);
        $other  = Post::create(['title' => 'A Clash of Kings']);

        $comment = $post->comments()->create(['body' => 'Great!', 'author_id' => $author->id]);
        $post->comments()->create(['body' => 'Awesome!', 'author_id' => $author->id]);
        $other->comments()->create(['body' => 'Meh.', 'author_id' => $author->id]);

        // The polymorphic foreign key is stored as a native ObjectId and exposed as a string
        $document = DB::connection('mongodb')->getCollection('comments')->findOne(['body' => 'Great!']);
        $this->assertInstanceOf(ObjectId::class, $document['commentable_id']);
        $this->assertSame($post->id, (string) $document['commentable_id']);
        $this->assertSame(Post::class, $document['commentable_type']);
        $this->assertSame($post->id, $comment->commentable_id);

        // Lazy loading
        $this->assertCount(2, $post->comments);
        $this->assertSame(2, $post->comments()->count());
        $this->assertCount(1, $other->comments);

        // Eager loading
        $posts = Post::with('comments')->orderBy('title')->get();
        $this->assertCount(1, $posts[0]->comments);
        $this->assertCount(2, $posts[1]->comments);

        // Relation existence
        $this->assertSame([$post->id], Post::whereHas('comments', fn ($query) => $query->where('body', 'Great!'))->pluck('id')->all());

        // Inverse relation
        $comment = Comment::firstWhere('body', 'Meh.');
        $this->assertInstanceOf(Post::class, $comment->commentable);
        $this->assertSame($other->id, $comment->commentable->id);

        $comments = Comment::with('commentable', 'author')->get();
        $this->assertCount(3, $comments);
        foreach ($comments as $comment) {
            $this->assertInstanceOf(Post::class, $comment->getRelation('commentable'));
            $this->assertSame($comment->commentable_id, $comment->commentable->id);
            $this->assertSame($author->id, $comment->author->id);
        }

        // Comments authored by the user, through a hasMany relation on the cast foreign key
        $this->assertCount(3, $author->comments);
        $this->assertCount(3, User::with('comments')->find($author->id)->comments);
    }

    public function testMorphToWithTrashed(): void
    {
        $soft = Soft::create(['name' => 'Young Gerald']);

        $photo = Photo::create(['url' => 'https://graph.facebook.com/young.gerald/picture']);
        $photo->hasImage()->associate($soft);
        $photo->hasImageWithTrashed()->associate($soft);
        $photo->save();

        $soft->delete();

        $photo = Photo::first();
        $this->assertEquals($soft->id, $photo->has_image_id);
        $this->assertEquals($soft->id, $photo->has_image_with_trashed_id);

        // Lazy loading
        $this->assertNull($photo->hasImage);
        $this->assertInstanceOf(Soft::class, $photo->hasImageWithTrashed);
        $this->assertTrue($photo->hasImageWithTrashed->trashed());

        // Eager loading
        $photo = Photo::with('hasImage', 'hasImageWithTrashed')->first();
        $this->assertNull($photo->getRelation('hasImage'));
        $this->assertInstanceOf(Soft::class, $photo->getRelation('hasImageWithTrashed'));
        $this->assertEquals($soft->id, $photo->hasImageWithTrashed->id);
    }

    public function testMorphToConstrainAndMorphWith(): void
    {
        $john = User::create(['name' => 'John Doe']);
        $john->books()->create(['title' => 'Human Action']);
        $jane = User::create(['name' => 'Jane Doe']);

        Photo::create(['url' => 'john.jpg'])->hasImage()->associate($john)->save();
        Photo::create(['url' => 'jane.jpg'])->hasImage()->associate($jane)->save();

        $photos = Photo::with([
            'hasImage' => fn (MorphTo $relation) => $relation->constrain([
                User::class => fn ($query) => $query->where('name', 'John Doe'),
            ]),
        ])->get();

        $this->assertEquals($john->id, $photos->firstWhere('url', 'john.jpg')->hasImage->id);
        $this->assertNull($photos->firstWhere('url', 'jane.jpg')->getRelation('hasImage'));

        $photos = Photo::with([
            'hasImage' => fn (MorphTo $relation) => $relation->morphWith([
                User::class => ['books'],
            ]),
        ])->get();

        $john = $photos->firstWhere('url', 'john.jpg')->hasImage;
        $this->assertTrue($john->relationLoaded('books'));
        $this->assertEquals('Human Action', $john->books->first()->title);
    }

    public function testMorphToMany(): void
    {
        $user = User::query()->create(['name' => 'Young Gerald']);
        $client = Client::query()->create(['name' => 'Hans Thomas']);

        $label  = Label::query()->create(['name' => 'Had the world in my palms, I gave it to you']);

        $user->labels()->attach($label);
        $client->labels()->attach($label);

        $this->assertEquals(1, $user->labels->count());
        $this->assertContains($label->id, $user->labels->pluck('id'));

        $this->assertEquals(1, $client->labels->count());
        $this->assertContains($label->id, $user->labels->pluck('id'));
    }

    /**
     * The pivot stores the model's morph class, which is not the class name when
     * a morph map or a getMorphClass() override is used. The existence queries
     * must filter the pivot on that same value.
     *
     * @param class-string<User>          $userClass
     * @param array<string, class-string> $morphMap
     */
    #[DataProvider('provideMorphToManyMorphClass')]
    public function testMorphToManyExistsQueriesUseTheStoredMorphClass(string $userClass, array $morphMap): void
    {
        Relation::morphMap($morphMap, false);
        $userClass::truncate();

        $labelled = $userClass::create(['name' => 'Labelled']);
        $userClass::create(['name' => 'Unlabelled']);
        $label = Label::create(['name' => 'deny']);

        $labelled->labels()->attach($label);

        $relation = $labelled->labels();
        $pivot = $this->getConnection('mongodb')
            ->getCollection('labels')
            ->findOne(['_id' => new ObjectId($label->id)]);
        $this->assertSame($labelled->getMorphClass(), $pivot[$relation->getTable()][0][$relation->getMorphType()]);

        // The negative form must exclude it. When the morph class does not match
        // the stored one, the exclusion list is empty and every model is returned.
        $this->assertSame(['Unlabelled'], $userClass::doesntHave('labels')->pluck('name')->all());
        $this->assertSame(['Unlabelled'], $userClass::whereDoesntHave('labels', static fn ($query) => $query->where('name', 'deny'))->pluck('name')->all());

        // The positive form must select the labelled model only.
        $this->assertSame(['Labelled'], $userClass::has('labels')->pluck('name')->all());
        $this->assertSame(['Labelled'], $userClass::whereHas('labels', static fn ($query) => $query->where('name', 'deny'))->pluck('name')->all());
    }

    /** @return array<string, array{class-string<User>, array<string, class-string>}> */
    public static function provideMorphToManyMorphClass(): array
    {
        return [
            'morph map alias' => [User::class, ['user' => User::class]],
            'getMorphClass() override' => [CustomMorphClassUser::class, []],
            'no alias' => [User::class, []],
        ];
    }

    public function testMorphToManyAttachEloquentCollection(): void
    {
        $client = Client::query()->create(['name' => 'Young Gerald']);

        $label1  = Label::query()->create(['name' => "Make no mistake, it's the life that I was chosen for"]);
        $label2  = Label::query()->create(['name' => 'All I prayed for was an open door']);

        $client->labels()->attach(new Collection([$label1, $label2]));

        $this->assertEquals(2, $client->labels->count());
        $this->assertContains($label1->id, $client->labels->pluck('id'));
        $this->assertContains($label2->id, $client->labels->pluck('id'));
    }

    public function testMorphToManyAttachMultipleIds(): void
    {
        $client = Client::query()->create(['name' => 'Young Gerald']);

        $label1  = Label::query()->create(['name' => 'stayed solid i never fled']);
        $label2  = Label::query()->create(['name' => "I've got a lane and I'm in gear"]);

        $client->labels()->attach([$label1->id, $label2->id]);

        $this->assertEquals(2, $client->labels->count());
        $this->assertContains($label1->id, $client->labels->pluck('id'));
        $this->assertContains($label2->id, $client->labels->pluck('id'));
    }

    public function testMorphToManyDetachAllClearsBothSides(): void
    {
        $client = Client::create(['name' => 'Client']);
        $user = User::create(['name' => 'User']);
        $first = Label::create(['name' => 'First label']);
        $second = Label::create(['name' => 'Second label']);
        $client->labels()->attach([$first->id, $second->id]);
        $user->labels()->attach($first);

        $detached = $client->labels()->detach();

        self::assertCount(0, $client->refresh()->labels()->get());
        self::assertCount(0, $first->refresh()->clients()->get());
        self::assertCount(0, $second->refresh()->clients()->get());
        self::assertCount(1, $first->users()->get());
        self::assertSame(2, $detached);
    }

    public function testMorphToManyDetaching(): void
    {
        $client = Client::query()->create(['name' => 'Marshall Mathers']);

        $label1  = Label::query()->create(['name' => "I'll never love again"]);
        $label2  = Label::query()->create(['name' => 'The way I loved you']);

        $client->labels()->attach([$label1->id, $label2->id]);

        $this->assertEquals(2, $client->labels->count());

        $client->labels()->detach($label1);
        $check = $client->withoutRelations();

        $this->assertEquals(1, $check->labels->count());
        $this->assertContains($label2->id, $client->labels->pluck('id'));
    }

    public function testMorphToManyDetachingMultipleIds(): void
    {
        $client = Client::query()->create(['name' => 'Young Gerald']);

        $label1  = Label::query()->create(['name' => "I make what I wanna make, but I won't make everyone happy"]);
        $label2  = Label::query()->create(['name' => "My skin's thick, but I'm not bulletproof"]);
        $label3  = Label::query()->create(['name' => 'All I can be is myself, go, and tell the truth']);

        $client->labels()->attach([$label1->id, $label2->id, $label3->id]);

        $this->assertEquals(3, $client->labels->count());

        $client->labels()->detach([$label1->id, $label2->id]);
        $client->refresh();

        $this->assertEquals(1, $client->labels->count());
        $this->assertContains($label3->id, $client->labels->pluck('id'));
    }

    public function testMorphToManySyncing(): void
    {
        $user = User::query()->create(['name' => 'Young Gerald']);
        $client = Client::query()->create(['name' => 'Hans Thomas']);

        $label  = Label::query()->create(['name' => "Lesson learned, we weren't the perfect match"]);
        $label2  = Label::query()->create(['name' => 'Future ref, not keeping personal and work attached']);

        $user->labels()->sync($label);
        $client->labels()->sync($label);
        $client->labels()->sync($label2, false);

        $this->assertEquals(1, $user->labels->count());
        $this->assertContains($label->id, $user->labels->pluck('id'));
        $this->assertNotContains($label2->id, $user->labels->pluck('id'));

        $this->assertEquals(2, $client->labels->count());
        $this->assertContains($label->id, $client->labels->pluck('id'));
        $this->assertContains($label2->id, $client->labels->pluck('id'));
    }

    public function testMorphToManySyncingEloquentCollection(): void
    {
        $client = Client::query()->create(['name' => 'Young Gerald']);

        $label  = Label::query()->create(['name' => 'Why the ones who love me most, the people I push away?']);
        $label2  = Label::query()->create(['name' => 'Look in a mirror, this is you']);

        $client->labels()->sync(new Collection([$label, $label2]));

        $this->assertEquals(2, $client->labels->count());
        $this->assertContains($label->id, $client->labels->pluck('id'));
        $this->assertContains($label2->id, $client->labels->pluck('id'));
    }

    public function testMorphToManySyncingMultipleIds(): void
    {
        $client = Client::query()->create(['name' => 'Young Gerald']);

        $label  = Label::query()->create(['name' => 'They all talk about karma, how it slowly comes']);
        $label2  = Label::query()->create(['name' => "But life is short, enjoy it while you're young"]);

        $client->labels()->sync([$label->id, $label2->id]);

        $this->assertEquals(2, $client->labels->count());
        $this->assertContains($label->id, $client->labels->pluck('id'));
        $this->assertContains($label2->id, $client->labels->pluck('id'));
    }

    public function testMorphToManySyncingWithCustomKeys(): void
    {
        $client = Client::query()->create(['cclient_id' => (string) (new ObjectId()), 'name' => 'Young Gerald']);

        $label  = Label::query()->create(['clabel_id' => (string) (new ObjectId()), 'name' => "Why do people do things that be bad for 'em?"]);
        $label2  = Label::query()->create(['clabel_id' => (string) (new ObjectId()), 'name' => "Say we done with these things, then we ask for 'em"]);

        $client->labelsWithCustomKeys()->sync([$label->clabel_id, $label2->clabel_id]);

        $this->assertEquals(2, $client->labelsWithCustomKeys->count());
        $this->assertContains($label->id, $client->labelsWithCustomKeys->pluck('id'));
        $this->assertContains($label2->id, $client->labelsWithCustomKeys->pluck('id'));

        $client->labelsWithCustomKeys()->sync($label);
        $client->load('labelsWithCustomKeys');

        $this->assertEquals(1, $client->labelsWithCustomKeys->count());
        $this->assertContains($label->id, $client->labelsWithCustomKeys->pluck('id'));
        $this->assertNotContains($label2->id, $client->labelsWithCustomKeys->pluck('id'));
    }

    public function testMorphToManyRejectsOperatorForeignKey(): void
    {
        $client = Client::create(['cclient_id' => (string) (new ObjectId())]);

        // An operator document planted into the embedded pivot-ids field must not
        // resolve into an arbitrary document.
        $client->clabel_ids = ['$ne' => null];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot contain the MongoDB operator "$ne"');

        $client->labelsWithCustomKeys()->get();
    }

    public function testMorphToManyLoadAndRefreshing(): void
    {
        $user = User::query()->create(['name' => 'The Pretty Reckless']);

        $client = Client::query()->create(['name' => 'Young Gerald']);

        $label  = Label::query()->create(['name' => 'The greatest gift is knowledge itself']);
        $label2  = Label::query()->create(['name' => "I made it here all by my lonely, no askin' for help"]);

        $client->labels()->sync([$label->id, $label2->id]);
        $client->users()->sync($user);

        $this->assertEquals(2, $client->labels->count());

        $client->load('labels');

        $this->assertEquals(2, $client->labels->count());

        $client->refresh();

        $this->assertEquals(2, $client->labels->count());

        $check = Client::query()->find($client->id);

        $this->assertEquals(2, $check->labels->count());

        $check = Client::query()->with('labels')->find($client->id);

        $this->assertEquals(2, $check->labels->count());
    }

    public function testMorphToManyHasQuery(): void
    {
        $client = Client::query()->create(['name' => 'Ashley']);
        $client2 = Client::query()->create(['name' => 'Halsey']);
        $client3 = Client::query()->create(['name' => 'John Doe 2']);

        $label  = Label::query()->create(['name' => "I've been digging myself down deeper"]);
        $label2  = Label::query()->create(['name' => "I won't stop 'til I get where you are"]);

        $client->labels()->sync([$label->id, $label2->id]);
        $client2->labels()->sync($label);

        $this->assertEquals(2, $client->labels->count());
        $this->assertEquals(1, $client2->labels->count());

        $check = Client::query()->has('labels')->get();
        $this->assertCount(2, $check);

        $check = Client::query()->has('labels', '>', 1)->get();
        $this->assertCount(1, $check);
        $this->assertContains($client->id, $check->pluck('id'));

        $check = Client::query()->has('labels', '<', 2)->get();
        $this->assertCount(2, $check);
        $this->assertContains($client2->id, $check->pluck('id'));
        $this->assertContains($client3->id, $check->pluck('id'));
    }

    public function testMorphedByMany(): void
    {
        $user = User::query()->create(['name' => 'Young Gerald']);
        $client = Client::query()->create(['name' => 'Hans Thomas']);
        $extra = Client::query()->create(['name' => 'John Doe']);

        $label  = Label::query()->create(['name' => 'Never finished, tryna search for more']);

        $label->users()->attach($user);
        $label->clients()->attach($client);

        $this->assertEquals(1, $label->users->count());
        $this->assertContains($user->id, $label->users->pluck('id'));

        $this->assertEquals(1, $label->clients->count());
        $this->assertContains($client->id, $label->clients->pluck('id'));
    }

    public function testMorphedByManyAttachEloquentCollection(): void
    {
        $client1 = Client::query()->create(['name' => 'Young Gerald']);
        $client2 = Client::query()->create(['name' => 'Hans Thomas']);
        $extra = Client::query()->create(['name' => 'John Doe']);

        $label  = Label::query()->create(['name' => 'They want me to architect Rome, in a day']);

        $label->clients()->attach(new Collection([$client1, $client2]));

        $this->assertEquals(2, $label->clients->count());
        $this->assertContains($client1->id, $label->clients->pluck('id'));
        $this->assertContains($client2->id, $label->clients->pluck('id'));

        $client1->refresh();
        $this->assertEquals(1, $client1->labels->count());
    }

    public function testMorphedByManyAttachMultipleIds(): void
    {
        $client1 = Client::query()->create(['name' => 'Austin Richard Post']);
        $client2 = Client::query()->create(['name' => 'Hans Thomas']);
        $extra = Client::query()->create(['name' => 'John Doe']);

        $label  = Label::query()->create(['name' => 'Always in the game and never played by the rules']);

        $label->clients()->attach([$client1->id, $client2->id]);

        $this->assertEquals(2, $label->clients->count());
        $this->assertContains($client1->id, $label->clients->pluck('id'));
        $this->assertContains($client2->id, $label->clients->pluck('id'));

        $client1->refresh();
        $this->assertEquals(1, $client1->labels->count());
    }

    public function testMorphedByManyDetachAllPreservesOtherMorphTypes(): void
    {
        $label = Label::create(['name' => 'Shared label']);
        $client = Client::create(['name' => 'Client']);
        $user = User::create(['name' => 'User']);
        $client->labels()->attach($label);
        $user->labels()->attach($label);

        $detached = $label->refresh()->clients()->detach();

        self::assertCount(0, $label->refresh()->clients()->get());
        self::assertCount(0, $client->refresh()->labels()->get());
        self::assertCount(1, $label->users()->get());
        self::assertCount(1, $user->refresh()->labels()->get());
        self::assertSame(1, $detached);
    }

    public function testMorphedByManyDetaching(): void
    {
        $client1 = Client::query()->create(['name' => 'Austin Richard Post']);
        $client2 = Client::query()->create(['name' => 'Hans Thomas']);
        $extra = Client::query()->create(['name' => 'John Doe']);

        $label  = Label::query()->create(['name' => 'Seasons change and our love went cold']);

        $label->clients()->attach([$client1->id, $client2->id]);

        $this->assertEquals(2, $label->clients->count());

        $label->clients()->detach($client1->id);
        $check = $label->withoutRelations();

        $this->assertEquals(1, $check->clients->count());
        $this->assertContains($client2->id, $check->clients->pluck('id'));
    }

    public function testMorphedByManyDetachingMultipleIds(): void
    {
        $client1 = Client::query()->create(['name' => 'Austin Richard Post']);
        $client2 = Client::query()->create(['name' => 'Hans Thomas']);
        $client3 = Client::query()->create(['name' => 'John Doe']);

        $label  = Label::query()->create(['name' => "Run away, but we're running in circles"]);

        $label->clients()->attach([$client1->id, $client2->id, $client3->id]);

        $this->assertEquals(3, $label->clients->count());

        $label->clients()->detach([$client1->id, $client2->id]);
        $label->load('clients');

        $this->assertEquals(1, $label->clients->count());
        $this->assertContains($client3->id, $label->clients->pluck('id'));
    }

    public function testMorphedByManySyncing(): void
    {
        $client1 = Client::query()->create(['name' => 'Austin Richard Post']);
        $client2 = Client::query()->create(['name' => 'Hans Thomas']);
        $client3 = Client::query()->create(['name' => 'John Doe']);

        $label  = Label::query()->create(['name' => "Was scared of losin' somethin' that we never found"]);

        $label->clients()->sync($client1);
        $label->clients()->sync($client2, false);
        $label->clients()->sync($client3, false);

        $this->assertEquals(3, $label->clients->count());
        $this->assertContains($client1->id, $label->clients->pluck('id'));
        $this->assertContains($client2->id, $label->clients->pluck('id'));
        $this->assertContains($client3->id, $label->clients->pluck('id'));
    }

    public function testMorphedByManySyncingEloquentCollection(): void
    {
        $client1 = Client::query()->create(['name' => 'Austin Richard Post']);
        $client2 = Client::query()->create(['name' => 'Hans Thomas']);
        $extra = Client::query()->create(['name' => 'John Doe']);

        $label  = Label::query()->create(['name' => "I'm goin' hard 'til I'm gone. Can you feel it?"]);

        $label->clients()->sync(new Collection([$client1, $client2]));

        $this->assertEquals(2, $label->clients->count());
        $this->assertContains($client1->id, $label->clients->pluck('id'));
        $this->assertContains($client2->id, $label->clients->pluck('id'));

        $this->assertNotContains($extra->id, $label->clients->pluck('id'));
    }

    public function testMorphedByManySyncingMultipleIds(): void
    {
        $client1 = Client::query()->create(['name' => 'Dorothy']);
        $client2 = Client::query()->create(['name' => 'Hans Thomas']);
        $extra = Client::query()->create(['name' => 'John Doe']);

        $label  = Label::query()->create(['name' => "Love ain't patient, it's not kind. true love waits to rob you blind"]);

        $label->clients()->sync([$client1->id, $client2->id]);

        $this->assertEquals(2, $label->clients->count());
        $this->assertContains($client1->id, $label->clients->pluck('id'));
        $this->assertContains($client2->id, $label->clients->pluck('id'));

        $this->assertNotContains($extra->id, $label->clients->pluck('id'));
    }

    public function testMorphedByManySyncingWithCustomKeys(): void
    {
        $client1 = Client::query()->create(['cclient_id' => (string) (new ObjectId()), 'name' => 'Young Gerald']);
        $client2 = Client::query()->create(['cclient_id' => (string) (new ObjectId()), 'name' => 'Hans Thomas']);
        $client3 = Client::query()->create(['cclient_id' => (string) (new ObjectId()), 'name' => 'John Doe']);

        $label  = Label::query()->create(['clabel_id' => (string) (new ObjectId()), 'name' => "I'm in my own lane, so what do I have to hurry for?"]);

        $label->clientsWithCustomKeys()->sync([$client1->cclient_id, $client2->cclient_id]);

        $this->assertEquals(2, $label->clientsWithCustomKeys->count());
        $this->assertContains($client1->id, $label->clientsWithCustomKeys->pluck('id'));
        $this->assertContains($client2->id, $label->clientsWithCustomKeys->pluck('id'));

        $this->assertNotContains($client3->id, $label->clientsWithCustomKeys->pluck('id'));

        $label->clientsWithCustomKeys()->sync($client3);
        $label->load('clientsWithCustomKeys');

        $this->assertEquals(1, $label->clientsWithCustomKeys->count());
        $this->assertNotContains($client1->id, $label->clientsWithCustomKeys->pluck('id'));
        $this->assertNotContains($client2->id, $label->clientsWithCustomKeys->pluck('id'));

        $this->assertContains($client3->id, $label->clientsWithCustomKeys->pluck('id'));
    }

    public function testMorphedByManyLoadAndRefreshing(): void
    {
        $user = User::query()->create(['name' => 'Abel Tesfaye']);

        $client1 = Client::query()->create(['name' => 'Young Gerald']);
        $client2 = Client::query()->create(['name' => 'Hans Thomas']);
        $client3 = Client::query()->create(['name' => 'John Doe']);

        $label  = Label::query()->create(['name' => "but don't think I don't think about you just cause I ain't spoken about you"]);

        $label->clients()->sync(new Collection([$client1, $client2, $client3]));
        $label->users()->sync($user);

        $this->assertEquals(3, $label->clients->count());

        $label->load('clients');

        $this->assertEquals(3, $label->clients->count());

        $label->refresh();

        $this->assertEquals(3, $label->clients->count());

        $check = Label::query()->find($label->id);

        $this->assertEquals(3, $check->clients->count());

        $check = Label::query()->with('clients')->find($label->id);

        $this->assertEquals(3, $check->clients->count());
    }

    public function testMorphedByManyHasQuery(): void
    {
        $user = User::query()->create(['name' => 'Austin Richard Post']);

        $client1 = Client::query()->create(['name' => 'Young Gerald']);
        $client2 = Client::query()->create(['name' => 'John Doe']);

        $label  = Label::query()->create(['name' => "My star's back shining bright, I just polished it"]);
        $label2  = Label::query()->create(['name' => "Somethin' in my spirit woke back up like I just sat up"]);
        $label3  = Label::query()->create(['name' => 'How can I beam when you blocking my light?']);

        $label->clients()->sync(new Collection([$client1, $client2]));
        $label2->clients()->sync($client1);
        $label3->users()->sync($user);

        $this->assertEquals(2, $label->clients->count());

        $check = Label::query()->has('clients')->get();
        $this->assertCount(2, $check);
        $this->assertContains($label->id, $check->pluck('id'));
        $this->assertContains($label2->id, $check->pluck('id'));

        $check = Label::query()->has('users')->get();
        $this->assertCount(1, $check);
        $this->assertContains($label3->id, $check->pluck('id'));

        $check = Label::query()->has('clients', '>', 1)->get();
        $this->assertCount(1, $check);
        $this->assertContains($label->id, $check->pluck('id'));
    }

    public function testMorphedByManyWithExplicitRelationName(): void
    {
        $label = Label::query()->create(['name' => 'test label']);
        $relation = $label->clientsWithCustomRelationName();
        $this->assertSame('customRelationName', $relation->getRelationName());
    }

    public function testHasManyHas(): void
    {
        $author1 = User::create(['name' => 'George R. R. Martin']);
        $author1->books()->create(['title' => 'A Game of Thrones', 'rating' => 5]);
        $author1->books()->create(['title' => 'A Clash of Kings', 'rating' => 5]);
        $author2 = User::create(['name' => 'John Doe']);
        $author2->books()->create(['title' => 'My book', 'rating' => 2]);
        User::create(['name' => 'Anonymous author']);
        Book::create(['title' => 'Anonymous book', 'rating' => 1]);

        $authors = User::has('books')->get();
        $this->assertCount(2, $authors);
        $this->assertEquals('George R. R. Martin', $authors[0]->name);
        $this->assertEquals('John Doe', $authors[1]->name);

        $authors = User::has('books', '>', 1)->get();
        $this->assertCount(1, $authors);

        $authors = User::has('books', '<', 5)->get();
        $this->assertCount(3, $authors);

        $authors = User::has('books', '>=', 2)->get();
        $this->assertCount(1, $authors);

        $authors = User::has('books', '<=', 1)->get();
        $this->assertCount(2, $authors);

        $authors = User::has('books', '=', 2)->get();
        $this->assertCount(1, $authors);

        $authors = User::has('books', '!=', 2)->get();
        $this->assertCount(2, $authors);

        $authors = User::has('books', '=', 0)->get();
        $this->assertCount(1, $authors);

        $authors = User::has('books', '!=', 0)->get();
        $this->assertCount(2, $authors);

        $authors = User::whereHas('books', function ($query) {
            $query->where('rating', 5);
        })->get();
        $this->assertCount(1, $authors);

        $authors = User::whereHas('books', function ($query) {
            $query->where('rating', '<', 5);
        })->get();
        $this->assertCount(1, $authors);
    }

    public function testHasOneHas(): void
    {
        $user1 = User::create(['name' => 'John Doe']);
        $user1->role()->create(['title' => 'admin']);
        $user2 = User::create(['name' => 'Jane Doe']);
        $user2->role()->create(['title' => 'reseller']);
        User::create(['name' => 'Mark Moe']);
        Role::create(['title' => 'Customer']);

        $users = User::has('role')->get();

        $this->assertCount(2, $users);
        $this->assertEquals('John Doe', $users[0]->name);
        $this->assertEquals('Jane Doe', $users[1]->name);

        $users = User::has('role', '=', 0)->get();
        $this->assertCount(1, $users);

        $users = User::has('role', '!=', 0)->get();
        $this->assertCount(2, $users);
    }

    public function testNestedKeys(): void
    {
        $client = Client::create([
            'data' => [
                'client_id' => 35298,
                'name' => 'John Doe',
            ],
        ]);

        $client->addresses()->create([
            'data' => [
                'address_id' => 1432,
                'city' => 'Paris',
            ],
        ]);

        $client = Client::where('data.client_id', 35298)->first();
        $this->assertEquals(1, $client->addresses->count());

        $address = $client->addresses->first();
        $this->assertEquals('Paris', $address->data['city']);

        $client = Client::with('addresses')->first();
        $this->assertEquals('Paris', $client->addresses->first()->data['city']);
    }

    public function testDoubleSaveOneToMany(): void
    {
        $author = User::create(['name' => 'George R. R. Martin']);
        $book   = Book::create(['title' => 'A Game of Thrones']);

        $author->books()->save($book);
        $author->books()->save($book);
        $author->save();
        $this->assertEquals(1, $author->books()->count());
        $this->assertEquals($author->id, $book->author_id);

        $author = User::where('name', 'George R. R. Martin')->first();
        $book   = Book::where('title', 'A Game of Thrones')->first();
        $this->assertEquals(1, $author->books()->count());
        $this->assertEquals($author->id, $book->author_id);

        $author->books()->save($book);
        $author->books()->save($book);
        $author->save();
        $this->assertEquals(1, $author->books()->count());
        $this->assertEquals($author->id, $book->author_id);
    }

    public function testDoubleSaveManyToMany(): void
    {
        $user   = User::create(['name' => 'John Doe']);
        $client = Client::create(['name' => 'Admins']);

        $user->clients()->save($client);
        $user->clients()->save($client);
        $user->save();

        $this->assertEquals(1, $user->clients()->count());
        $this->assertEquals([$user->id], $client->user_ids);
        $this->assertEquals([$client->id], $user->client_ids);

        $user   = User::where('name', 'John Doe')->first();
        $client = Client::where('name', 'Admins')->first();
        $this->assertEquals(1, $user->clients()->count());
        $this->assertEquals([$user->id], $client->user_ids);
        $this->assertEquals([$client->id], $user->client_ids);

        $user->clients()->save($client);
        $user->clients()->save($client);
        $user->save();
        $this->assertEquals(1, $user->clients()->count());
        $this->assertEquals([$user->id], $client->user_ids);
        $this->assertEquals([$client->id], $user->client_ids);
    }

    public function testWhereBelongsTo()
    {
        $user = User::create(['name' => 'John Doe']);
        Item::create(['user_id' => $user->id]);
        Item::create(['user_id' => $user->id]);
        Item::create(['user_id' => $user->id]);
        Item::create(['user_id' => null]);

        $items = Item::whereBelongsTo($user)->get();

        $this->assertCount(3, $items);
    }

    public function testBelongsToManyNewUnattachedQuery(): void
    {
        $user = User::create(['name' => 'John Doe']);
        $user->clients()->create(['name' => 'Pork Pies Ltd.']);
        Client::create(['name' => 'Buffet Bar Inc.']);

        $unattached = $user->refresh()->clients()->newUnattachedQuery();

        $this->assertSame(['Buffet Bar Inc.'], $unattached->pluck('name')->all());
    }

    public function testBelongsToManyNewUnattachedQueryWithoutConstraints(): void
    {
        $user = User::create(['name' => 'John Doe']);
        $user->clients()->create(['name' => 'Pork Pies Ltd.']);
        $unattached = Client::create(['name' => 'Buffet Bar Inc.']);

        $relation = Relation::noConstraints(fn () => $user->refresh()->clients());

        $this->assertSame([$unattached->name], $relation->newUnattachedQuery()->pluck('name')->all());
    }

    public function testBelongsToManyNewUnattachedQueryWithoutConstraintsRejectsOperatorParentKey(): void
    {
        $client = Client::create(['cclient_id' => (string) (new ObjectId()), 'years' => '5']);
        $client->cclient_id = ['$ne' => null];

        $relation = Relation::noConstraints(fn () => $client->skillsWithCustomKeys());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot contain the MongoDB operator "$ne"');

        $relation->newUnattachedQuery();
    }

    public function testBelongsToManyNewUnattachedQueryLeavesRelationUnchanged(): void
    {
        $user = User::create(['name' => 'John Doe']);
        $user->clients()->create(['name' => 'Pork Pies Ltd.']);
        Client::create(['name' => 'Buffet Bar Inc.']);

        $relation = $user->refresh()->clients();
        $relation->newUnattachedQuery()->get();

        $this->assertSame(['Pork Pies Ltd.'], $relation->pluck('name')->all());
    }

    public function testBelongsToManyNewUnattachedQueryWithUnsavedParent(): void
    {
        Client::create(['name' => 'Pork Pies Ltd.']);

        $user = new User(['name' => 'John Doe']);

        $names = $user->clients()->newUnattachedQuery()->pluck('name')->all();

        $this->assertSame(['Pork Pies Ltd.'], $names);
    }

    public function testBelongsToManyNewUnattachedQueryWithoutConstraintsWithUnsavedParent(): void
    {
        Client::create(['name' => 'Pork Pies Ltd.']);

        $user = new User(['name' => 'John Doe']);
        $relation = Relation::noConstraints(fn () => $user->clients());

        $names = $relation->newUnattachedQuery()->pluck('name')->all();

        $this->assertSame(['Pork Pies Ltd.'], $names);
    }

    public function testBelongsToManyNewUnattachedQueryWithoutConstraintsPreservesForeignKeyFilter(): void
    {
        $current = Client::create(['cclient_id' => (string) (new ObjectId()), 'years' => '5']);
        $other = Client::create(['cclient_id' => (string) (new ObjectId()), 'years' => '5']);

        $otherSkill = Skill::create(['cskill_id' => (string) (new ObjectId()), 'name' => 'PHP']);
        $attachedSkill = Skill::create(['cskill_id' => (string) (new ObjectId()), 'name' => 'Laravel']);
        Skill::create(['cskill_id' => (string) (new ObjectId()), 'name' => 'MongoDB']);

        $other->skillsWithCustomKeys()->attach($otherSkill);
        $current->skillsWithCustomKeys()->attach($attachedSkill);

        $relation = Relation::noConstraints(
            fn () => $current->skillsWithCustomKeys()->where('cclient_ids', '=', $other->cclient_id),
        );

        $names = $relation->newUnattachedQuery()->pluck('name')->all();

        $this->assertSame([$otherSkill->name], $names);
    }

    public function testBelongsToManyNewUnattachedQueryStaysModifiable(): void
    {
        $user = User::create(['name' => 'John Doe']);
        $user->clients()->create(['name' => 'Pork Pies Ltd.']);
        Client::create(['name' => 'Buffet Bar Inc.']);
        Client::create(['name' => 'Buffet Bar Inc. (closed)']);

        $names = $user->refresh()->clients()->newUnattachedQuery()
            ->where('name', 'Buffet Bar Inc.')
            ->pluck('name')
            ->all();

        $this->assertSame(['Buffet Bar Inc.'], $names);
    }

    public function testBelongsToManyNewUnattachedQueryWithNothingAttached(): void
    {
        $user = User::create(['name' => 'John Doe']);
        Client::create(['name' => 'Pork Pies Ltd.']);
        Client::create(['name' => 'Buffet Bar Inc.']);

        $names = $user->clients()->newUnattachedQuery()->pluck('name')->all();

        $this->assertEqualsCanonicalizing(['Pork Pies Ltd.', 'Buffet Bar Inc.'], $names);
    }

    public function testBelongsToManyNewUnattachedQueryWithEverythingAttached(): void
    {
        $user = User::create(['name' => 'John Doe']);
        $user->clients()->create(['name' => 'Pork Pies Ltd.']);
        $user->clients()->create(['name' => 'Buffet Bar Inc.']);

        $names = $user->refresh()->clients()->newUnattachedQuery()->pluck('name')->all();

        $this->assertSame([], $names);
    }

    public function testBelongsToManyNewUnattachedQueryWithCustomKeys(): void
    {
        $client     = Client::create(['cclient_id' => (string) (new ObjectId()), 'years' => '5']);
        $attached   = Skill::create(['cskill_id' => (string) (new ObjectId()), 'name' => 'PHP']);
        $unattached = Skill::create(['cskill_id' => (string) (new ObjectId()), 'name' => 'Laravel']);

        $client->skillsWithCustomKeys()->attach($attached);

        $keys = $client->refresh()->skillsWithCustomKeys()->newUnattachedQuery()->pluck('cskill_id')->all();

        $this->assertSame([$unattached->cskill_id], $keys);
    }

    public function testBelongsToManyNewUnattachedQueryKeepsRelationConstraints(): void
    {
        $user = User::create(['name' => 'John Doe']);
        $user->clients()->create(['name' => 'Pork Pies Ltd.']);
        $unattached = Client::create(['name' => 'Buffet Bar Inc.']);
        Client::create(['name' => 'Buffet Bar Inc. (closed)']);

        $names = $user->refresh()->clients()
            ->where('name', '!=', 'Buffet Bar Inc. (closed)')
            ->newUnattachedQuery()
            ->pluck('name')
            ->all();

        $this->assertSame([$unattached->name], $names);
    }

    public function testBelongsToManyNewUnattachedQueryKeepsGlobalScopes(): void
    {
        $user = User::create(['name' => 'John Doe']);

        $attached = Scoped::create(['name' => 'Attached favourite', 'favorite' => true]);
        Scoped::create(['name' => 'Not favourite', 'favorite' => false]);
        $unattached = Scoped::create(['name' => 'Unattached favourite', 'favorite' => true]);

        $relation = $user->refresh()->belongsToMany(Scoped::class);
        $relation->attach($attached);

        $names = $relation->newUnattachedQuery()->pluck('name')->all();

        $this->assertSame([$unattached->name], $names);
    }

    public function testBelongsToManyNewUnattachedQueryWithPartialParent(): void
    {
        $user = User::create(['name' => 'John Doe']);
        $user->clients()->create(['name' => 'Pork Pies Ltd.']);
        $unattached = Client::create(['name' => 'Buffet Bar Inc.']);

        $partial = User::select(['_id', 'name'])->find($user->id);

        $names = $partial->clients()->newUnattachedQuery()->pluck('name')->all();

        $this->assertSame([$unattached->name], $names);
    }

    public function testBelongsToManyNewUnattachedQueryWithRelationNamedLikePivotKey(): void
    {
        $user = User::create(['name' => 'John Doe']);
        $attached = Group::create(['name' => 'Admins']);
        $unattached = Group::create(['name' => 'Editors']);

        $user->groups()->attach($attached);

        $names = $user->groups()->newUnattachedQuery()->pluck('name')->all();

        $this->assertSame([$unattached->name], $names);
    }
}
