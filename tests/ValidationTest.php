<?php

declare(strict_types=1);

namespace MongoDB\Laravel\Tests;

use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;
use MongoDB\BSON\Decimal128;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\Regex;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Laravel\Tests\Models\MemberStatus;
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

    #[DataProvider('provideListsOfValues')]
    public function testExistsOnAListOfValues(string $column, array $values, bool $expectedFails): void
    {
        User::create(['name' => 'John Doe', 'tags' => ['red', 'blue', ['nested' => true]]]);
        User::create(['name' => 'John Doe', 'address' => ['city' => 'Paris']]);
        User::create(['name' => 'john doe', 'address' => ['city' => 'Paris']]);
        User::create(['name' => 'Élodie', 'member_status' => 'MEMBER']);

        $validator = Validator::make(['values' => $values], ['values' => 'exists:users,' . $column]);

        $this->assertSame($expectedFails, $validator->fails());
    }

    public static function provideListsOfValues(): iterable
    {
        yield 'missing value next to a value of several documents' => ['name', ['John Doe', 'missing'], true];
        yield 'missing value next to an embedded value of several documents' => ['address.city', ['Paris', 'missing'], true];
        yield 'existing values' => ['name', ['John Doe', 'Élodie'], false];
        yield 'values that only differ in case' => ['name', ['JOHN DOE', 'John Doe', 'éLODIE'], false];
        yield 'values of the same array field' => ['tags', ['red', 'blue'], false];
        yield 'missing value next to a value of an array field' => ['tags', ['red', 'missing'], true];
        yield 'only value is a missing array' => ['name', [['nested' => true]], true];
        yield 'only value is an array of an array field' => ['tags', [['nested' => true]], false];
        yield 'only value is an enum' => ['member_status', [MemberStatus::Member], false];
        yield 'only value is a missing enum' => ['name', [MemberStatus::Member], true];
    }

    #[DataProvider('provideStoredAndRequestedValues')]
    public function testExistsComparesTheValuesOfAList(mixed $stored, array $values, bool $expectedFails): void
    {
        DB::table('users')->insert([['value' => $stored], ['value' => 'other']]);

        // The values are only compared when the list has several of them
        $validator = Validator::make(['values' => [...$values, 'other']], ['values' => 'exists:users,value']);

        $this->assertSame($expectedFails, $validator->fails());
    }

    public static function provideStoredAndRequestedValues(): iterable
    {
        yield 'number stored as a decimal' => [new Decimal128('1.50'), [1.5], false];
        yield 'date' => [new UTCDateTime(1_700_000_000_000), [Carbon::createFromTimestamp(1_700_000_000)], false];
        yield 'large integer stored as a double' => [1.0e15, [1_000_000_000_000_000], false];
        yield 'large integer stored as a decimal' => [new Decimal128('1234567890123456'), [1_234_567_890_123_456], false];
        yield 'integer stored as a decimal with a fraction' => [new Decimal128('5.00'), [5], false];
        yield 'fraction stored as a double' => [0.1234567890123456, [0.1234567890123456], false];
        yield 'number given as a number and as a string' => [5, ['5', 5], false];
        yield 'number of an array field given as a string' => [['red', 5], ['red', '5'], true];
        yield 'number close to a number of an array field' => [['red', 0.1234567890123456], ['red', 0.12345678901235], true];
        yield 'string of an array field given as a boolean' => [['red', '1'], ['red', true], true];
        yield 'boolean' => [false, [false], false];
    }

    #[DataProvider('provideRulesOnASqlConnection')]
    public function testRuleOnASqlConnection(string|Exists|Unique $rule, mixed $value, bool $expectedFails): void
    {
        Schema::connection('sqlite')->create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->decimal('price', 8, 2);
        });
        DB::connection('sqlite')->table('products')->insert([
            ['name' => 'Book', 'price' => '1.50'],
            ['name' => 'Book', 'price' => '2.50'],
        ]);

        $validator = Validator::make(['value' => $value], ['value' => $rule]);

        $this->assertSame($expectedFails, $validator->fails());
    }

    public static function provideRulesOnASqlConnection(): iterable
    {
        $price = static fn (float $price) => static fn ($query) => $query->where('price', $price);

        yield 'exists on a list of ids' => ['exists:sqlite.products,id', ['1', '2'], false];
        yield 'exists on a list of decimals' => ['exists:sqlite.products,price', ['1.50'], false];
        yield 'exists on a list with a missing value' => ['exists:sqlite.products,name', ['Book', 'missing'], true];
        yield 'exists with a matching closure' => [Rule::exists('sqlite.products', 'name')->where($price(1.5)), 'Book', false];
        yield 'unique with another closure' => [Rule::unique('sqlite.products', 'name')->where($price(3.5)), 'Book', false];
    }

    public function testExistsOnAListOfIds(): void
    {
        $ids = [User::create(['name' => 'John Doe'])->id, User::create(['name' => 'Jane Doe'])->id];

        $validator = Validator::make(['ids' => $ids], ['ids' => 'exists:users,id']);
        $this->assertFalse($validator->fails());

        $validator = Validator::make(['ids' => [$ids[0], (string) new ObjectId()]], ['ids' => 'exists:users,id']);
        $this->assertTrue($validator->fails());
    }

    #[DataProvider('provideRulesWithConditions')]
    public function testRuleWithConditions(Exists|Unique $rule, mixed $value, bool $expectedFails): void
    {
        User::create(['name' => 'John Doe', 'age' => 25]);

        $validator = Validator::make(['name' => $value], ['name' => $rule]);

        $this->assertSame($expectedFails, $validator->fails());
    }

    public static function provideRulesWithConditions(): iterable
    {
        $age = static fn (int $age) => static fn ($query) => $query->where('age', $age);

        yield 'exists with a matching closure' => [Rule::exists('users')->where($age(25)), 'John Doe', false];
        yield 'exists with another closure' => [Rule::exists('users')->where($age(30)), 'John Doe', true];
        yield 'exists on a list with a matching closure' => [Rule::exists('users')->where($age(25)), ['John Doe'], false];
        yield 'exists on a list with another closure' => [Rule::exists('users')->where($age(30)), ['John Doe'], true];
        yield 'exists with whereIn' => [Rule::exists('users')->whereIn('age', [25, 30]), 'John Doe', false];
        yield 'exists with whereNotIn' => [Rule::exists('users')->whereNotIn('age', [25, 30]), 'John Doe', true];
        yield 'unique with a matching closure' => [Rule::unique('users')->where($age(25)), 'John Doe', true];
        yield 'unique with another closure' => [Rule::unique('users')->where($age(30)), 'John Doe', false];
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
