<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\Money;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
    public function testAdditionIsExact(): void
    {
        self::assertSame('0.3000', Money::add('0.1', '0.2'));
        self::assertSame('0.3000', Money::sum(['0.1', '0.1', '0.1']));
        self::assertSame('1000000.0000', Money::add('999999.9999', '0.0001'));
    }

    public function testSubtractionIsExact(): void
    {
        self::assertSame('0.1000', Money::sub('0.3', '0.2'));
        self::assertSame('-0.0100', Money::sub('0.99', '1.00'));
    }

    public function testMultiplicationIsExact(): void
    {
        // 19.99 * 3 is 59.970000000000006 in binary floating point.
        self::assertSame('59.9700', Money::mul('19.99', 3));
        self::assertSame('0.0200', Money::mul('0.10', '0.20'));
    }

    public function testDivisionIsExactAndRoundsHalfUp(): void
    {
        self::assertSame('33.3333', Money::divide('100', 3));
        self::assertSame('0.6667', Money::divide('2', 3));
    }

    public function testDivisionByZeroIsRejected(): void
    {
        $this->expectException(\DivisionByZeroError::class);

        Money::divide('10', 0);
    }

    public function testFloatInputsAreNormalisedThroughFixedPoint(): void
    {
        self::assertSame('0.1000', Money::normalise(0.1));
        self::assertSame('19.9900', Money::normalise(19.99));
        self::assertSame('650.0000', Money::normalise('650'));
        self::assertSame('0.0000', Money::normalise(null));
    }

    public function testInvalidInputIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Money::of('not-a-number');
    }

    public function testComparisonAndSignHelpers(): void
    {
        self::assertSame(1, Money::compare('1.01', '1.00'));
        self::assertSame(-1, Money::compare('0.99', '1.00'));
        self::assertSame(0, Money::compare('1.0000', '1'));
        self::assertTrue(Money::isZero('0.0000'));
        self::assertTrue(Money::isNegative('-0.0001'));
        self::assertFalse(Money::isNegative('0.0000'));
    }

    public function testFormattingDoesNotChangeStoredPrecision(): void
    {
        self::assertSame('99.99', Money::format('99.9949'));
        self::assertSame('100.00', Money::format('99.9950'));
        // The stored value keeps four decimals.
        self::assertSame('99.9949', Money::normalise('99.9949'));
    }
}
