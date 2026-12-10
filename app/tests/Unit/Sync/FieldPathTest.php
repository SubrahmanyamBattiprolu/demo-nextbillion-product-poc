<?php

namespace Tests\Unit\Sync;

use App\Sync\Support\FieldPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FieldPathTest extends TestCase
{
    public static function validPaths(): array
    {
        return [['price'], ['_x'], ['source_payload.weight_kg'], ['variants.0.price'], ['a.b.c.d.e.f.g.h.i.j']];
    }

    #[DataProvider('validPaths')]
    public function test_valid_paths(string $path): void
    {
        $this->assertTrue(FieldPath::isValid($path));
    }

    public static function invalidPaths(): array
    {
        return [
            'empty' => [''], 'leading dot' => ['.a'], 'trailing dot' => ['a.'], 'double dot' => ['a..b'],
            'wildcard' => ['items.*.price'], 'placeholder' => ['items.{first}'], 'space' => ['a b'],
            'dash' => ['a-b'], 'php call' => ["system('id')"], 'variable' => ['$price'],
            'arrow' => ['a->b'], 'starts with digit' => ['0.a'], 'too deep' => ['a.b.c.d.e.f.g.h.i.j.k'],
            'too long' => [str_repeat('a', 256)], 'int' => [5], 'null' => [null], 'array' => [['a']],
        ];
    }

    #[DataProvider('invalidPaths')]
    public function test_invalid_paths(mixed $path): void
    {
        $this->assertFalse(FieldPath::isValid($path));
    }

    public function test_get_distinguishes_missing_from_null(): void
    {
        $data = ['a' => null, 'b' => ['c' => 0, 'd' => null], 'list' => ['x', 'y'], 's' => 'text'];

        $this->assertSame([true, null], FieldPath::get($data, 'a'));
        $this->assertSame([true, 0], FieldPath::get($data, 'b.c'));
        $this->assertSame([true, null], FieldPath::get($data, 'b.d'));
        $this->assertSame([true, 'y'], FieldPath::get($data, 'list.1'));
        $this->assertSame([false, null], FieldPath::get($data, 'missing'));
        $this->assertSame([false, null], FieldPath::get($data, 'b.missing'));
        $this->assertSame([false, null], FieldPath::get($data, 'a.deeper'), 'through null');
        $this->assertSame([false, null], FieldPath::get($data, 's.deeper'), 'through a string');
        $this->assertSame([false, null], FieldPath::get($data, 'list.5'));
    }

    public function test_ancestor(): void
    {
        $this->assertTrue(FieldPath::isAncestorOf('a', 'a.b'));
        $this->assertTrue(FieldPath::isAncestorOf('a.b', 'a.b.c'));
        $this->assertFalse(FieldPath::isAncestorOf('a', 'a'));
        $this->assertFalse(FieldPath::isAncestorOf('a', 'ab.c'));
        $this->assertFalse(FieldPath::isAncestorOf('a.b', 'a'));
    }

    public function test_forget(): void
    {
        $data = ['a' => 1, 'b' => ['c' => 2, 'd' => 3], 'e' => 'x'];

        $this->assertSame(['a' => 1, 'b' => ['d' => 3], 'e' => 'x'], FieldPath::forget($data, ['b', 'c']));
        $this->assertSame(['a' => 1, 'e' => 'x'], FieldPath::forget($data, ['b']));
        $this->assertSame($data, FieldPath::forget($data, ['missing']));
        $this->assertSame($data, FieldPath::forget($data, ['e', 'x']), 'through a scalar');
    }
}
