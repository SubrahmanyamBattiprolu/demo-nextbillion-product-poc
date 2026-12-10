<?php

namespace Tests\Unit\Sync;

use App\Sync\Support\DecimalNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DecimalNumberTest extends TestCase
{
    public static function canonicalCases(): array
    {
        return [
            'int' => [5, '5'],
            'negative int' => [-42, '-42'],
            'zero' => [0, '0'],
            'float with zero fraction' => [5.0, '5'],
            'float' => [129.99, '129.99'],
            'float trailing zero lost' => [129.90, '129.9'],
            'float 0.1' => [0.1, '0.1'],
            'float sum is not rounded' => [0.1 + 0.2, '0.30000000000000004'],
            'negative zero float' => [-0.0, '0'],
            'tiny float, no exponent' => [1.0E-7, '0.0000001'],
            'huge float, no exponent' => [1.5E+25, '15000000000000000000000000'],
            'string int' => ['12', '12'],
            'string trailing zeros' => ['1.500', '1.5'],
            'string leading zeros' => ['007', '7'],
            'string negative zero' => ['-0.00', '0'],
            'string negative' => ['-3.10', '-3.1'],
            'string zero fraction' => ['10.0', '10'],
            'string beyond float precision' => ['0.12345678901234567890', '0.1234567890123456789'],
        ];
    }

    #[DataProvider('canonicalCases')]
    public function test_canonical(mixed $input, string $expected): void
    {
        $this->assertSame($expected, DecimalNumber::canonical($input));
    }

    public static function nonNumbers(): array
    {
        return [
            'exponent string' => ['1e3'], 'leading space' => [' 1'], 'trailing space' => ['1 '],
            'plus sign' => ['+1'], 'bare fraction' => ['.5'], 'bare point' => ['1.'],
            'comma decimal' => ['1,5'], 'text' => ['abc'], 'empty' => [''], 'hex' => ['0x1A'],
            'true' => [true], 'false' => [false], 'null' => [null], 'array' => [[1]],
            'NAN' => [NAN], 'INF' => [INF], '-INF' => [-INF],
        ];
    }

    #[DataProvider('nonNumbers')]
    public function test_non_numbers_are_rejected(mixed $input): void
    {
        $this->assertNull(DecimalNumber::canonical($input));
    }

    public static function comparisons(): array
    {
        return [
            ['1', '2', -1], ['2', '1', 1], ['1', '1', 0],
            ['10', '9', 1], ['9.99', '10', -1], ['1.5', '1.25', 1], ['1.25', '1.5', -1],
            ['-1', '1', -1], ['1', '-1', 1], ['-2', '-1', -1], ['-1.5', '-1.25', -1],
            ['0', '-0.0001', 1], ['0.1', '0.10', 0],
            ['100000000000000000001', '100000000000000000000', 1],
        ];
    }

    #[DataProvider('comparisons')]
    public function test_compare(string $a, string $b, int $expected): void
    {
        $this->assertSame($expected, DecimalNumber::compare(DecimalNumber::canonical($a), DecimalNumber::canonical($b)));
    }
}
