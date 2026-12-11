<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Tests;

use Closure;
use Illuminate\Support\Facades\Validator;
use MongoDB\BSON\Regex;
use MongoDB\Laravel\Tests\Models\User;
use MongoDB\Laravel\Validation\DatabasePresenceVerifier;
use PHPUnit\Framework\Attributes\DataProvider;

use function func_num_args;

class ValidationTest extends TestCase
{
    public function tearDown(): void
    {
        User::truncate();

        parent::tearDown();
    }

    public function testUnique(): void
    {
        $validator = Validator::make(
            ['name' => 'John Doe'],
            ['name' => 'required|unique:users'],
        );
        $this->assertFalse($validator->fails());

        User::create(['name' => 'John Doe']);

        $validator = Validator::make(
            ['name' => 'John Doe'],
            ['name' => 'required|unique:users'],
        );
        $this->assertTrue($validator->fails());

        $validator = Validator::make(
            ['name' => 'John doe'],
            ['name' => 'required|unique:users'],
        );
        $this->assertTrue($validator->fails());

        $validator = Validator::make(
            ['name' => 'john doe'],
            ['name' => 'required|unique:users'],
        );
        $this->assertTrue($validator->fails());

        $validator = Validator::make(
            ['name' => 'test doe'],
            ['name' => 'required|unique:users'],
        );
        $this->assertFalse($validator->fails());

        $validator = Validator::make(
            ['name' => 'John'], // Part of an existing value
            ['name' => 'required|unique:users'],
        );
        $this->assertFalse($validator->fails());

        User::create(['name' => 'Johnny Cash', 'email' => 'johnny.cash+200@gmail.com']);

        $validator = Validator::make(
            ['email' => 'johnny.cash+200@gmail.com'],
            ['email' => 'required|unique:users'],
        );
        $this->assertTrue($validator->fails());

        $validator = Validator::make(
            ['email' => 'johnny.cash+20@gmail.com'],
            ['email' => 'required|unique:users'],
        );
        $this->assertFalse($validator->fails());

        $validator = Validator::make(
            ['email' => 'johnny.cash+1@gmail.com'],
            ['email' => 'required|unique:users'],
        );
        $this->assertFalse($validator->fails());
    }

    public function testExists(): void
    {
        $validator = Validator::make(
            ['name' => 'John Doe'],
            ['name' => 'required|exists:users'],
        );
        $this->assertTrue($validator->fails());

        User::create(['name' => 'John Doe']);
        User::create(['name' => 'Test Name']);

        $validator = Validator::make(
            ['name' => 'John Doe'],
            ['name' => 'required|exists:users'],
        );
        $this->assertFalse($validator->fails());

        $validator = Validator::make(
            ['name' => 'john Doe'],
            ['name' => 'required|exists:users'],
        );
        $this->assertFalse($validator->fails());

        $validator = Validator::make(
            ['name' => ['test name', 'john doe']],
            ['name' => 'required|exists:users'],
        );
        $this->assertFalse($validator->fails());

        $validator = Validator::make(
            ['name' => ['test name', 'john']], // Part of an existing value
            ['name' => 'required|exists:users'],
        );
        $this->assertTrue($validator->fails());

        $validator = Validator::make(
            ['name' => '(invalid regex{'],
            ['name' => 'required|exists:users'],
        );
        $this->assertTrue($validator->fails());

        $validator = Validator::make(
            ['name' => ['foo', '(invalid regex{']],
            ['name' => 'required|exists:users'],
        );
        $this->assertTrue($validator->fails());

        User::create(['name' => '']);

        $validator = Validator::make(
            ['name' => []],
            ['name' => 'exists:users'],
        );
        $this->assertFalse($validator->fails());
    }

    public function testGetCountBuildsRegexWithValidFlags(): void
    {
        $query = new class {
            public $value;
            public $orValue;

            public function useWritePdo()
            {
                return $this;
            }

            public function where($column, $operator = null, $value = null)
            {
                if ($column instanceof Closure) {
                    $column($this);

                    return $this;
                }

                if (func_num_args() === 2) {
                    $value = $operator;
                }

                $this->value = $value;

                return $this;
            }

            public function orWhere($column, $operator = null, $value = null)
            {
                if (func_num_args() === 2) {
                    $value = $operator;
                }

                $this->orValue = $value;

                return $this;
            }

            public function count()
            {
                return 0;
            }
        };

        $verifier = new class ($query) extends DatabasePresenceVerifier {
            public function __construct(private $query)
            {
            }

            protected function table($table)
            {
                return $this->query;
            }
        };

        $verifier->getCount('users', 'name', 'John Doe');

        $this->assertInstanceOf(Regex::class, $query->value);
        $this->assertSame('i', $query->value->getFlags());
        $this->assertSame('John Doe', $query->orValue);
    }

    public function testIdValueExists(): void
    {
        $user = User::create(['name' => 'John Doe', 'age' => 25]);

        // The id attribute is a hex string, cast to ObjectId by the query builder
        $validator = Validator::make(['id' => $user->id], ['id' => 'exists:users,_id']);
        $this->assertFalse($validator->fails());

        $validator = Validator::make(['id' => [$user->id]], ['id' => 'exists:users,id']);
        $this->assertFalse($validator->fails());
    }

    #[DataProvider('provideNonStringValues')]
    public function testNonStringValue(string $rule, mixed $value, bool $expectedFails): void
    {
        User::create(['name' => 'John Doe', 'age' => 25]);

        $validator = Validator::make(['age' => $value], ['age' => $rule]);

        $this->assertSame($expectedFails, $validator->fails());
    }

    public static function provideNonStringValues(): iterable
    {
        yield 'exists on a matching value' => ['exists:users', 25, false];
        yield 'exists on a missing value' => ['exists:users', 30, true];
        yield 'unique on an existing value' => ['unique:users', 25, true];
        yield 'exists on an array of values' => ['exists:users', [25], false];
    }

    public function testArrayValueIsNotReadAsAnOperatorDocument(): void
    {
        User::create(['name' => 'John Doe']);

        // A submitted array must be compared as a literal value, never read as
        // an MQL operator document, which would let a request bypass the check.
        $validator = Validator::make(['name' => ['$ne' => null]], ['name' => 'unique:users']);
        $this->assertFalse($validator->fails());
    }
}
