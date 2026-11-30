<?php

declare(strict_types=1);

namespace App\Service;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\NumberFormatException;
use Brick\Math\RoundingMode;

/**
 * Shared brick/math decimal core: input coercion, rounding and arithmetic.
 *
 * Callers pick the working scale, because the two consumers have different
 * contracts:
 *  - Money (POS) persists NUMERIC(19,4) and exposes strings at 4 dp.
 *  - FuelAnalyticsService (P&L) calculates at 6 dp so intermediate division and
 *    compounding keep guard digits, and keeps BigDecimal values in memory.
 *
 * Domain rules (magnitude guards, form validation, error collection) stay in the
 * owning service; only the decimal mechanics live here.
 */
final class Decimal
{
    /**
     * Coerce any accepted input to a BigDecimal without letting float artefacts in.
     *
     * Floats are converted through a fixed-point string first; legacy float
     * entities are the only reason float input is accepted at all.
     */
    public static function of(mixed $value): BigDecimal
    {
        if ($value instanceof BigDecimal) {
            return $value;
        }

        if ($value === null || $value === '') {
            return BigDecimal::zero();
        }

        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new \InvalidArgumentException('Amount must be a finite number.');
            }

            // Fixed-point string conversion: no binary rounding artefacts.
            $value = sprintf('%.6F', $value);
        }

        if (is_int($value)) {
            return BigDecimal::of($value);
        }

        try {
            return BigDecimal::of((string) $value);
        } catch (NumberFormatException $e) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a valid decimal amount.', (string) $value), 0, $e);
        }
    }

    /** Round half-up onto a working scale. */
    public static function round(mixed $value, int $scale): BigDecimal
    {
        return self::of($value)->toScale($scale, RoundingMode::HALF_UP);
    }

    /** Sum raw values, rounding once at the end so intermediate sums stay exact. */
    public static function add(int $scale, mixed ...$values): BigDecimal
    {
        $total = BigDecimal::zero();
        foreach ($values as $value) {
            $total = $total->plus(self::of($value));
        }

        return $total->toScale($scale, RoundingMode::HALF_UP);
    }

    /** @param iterable<mixed> $values */
    public static function addAll(int $scale, iterable $values): BigDecimal
    {
        $total = BigDecimal::zero();
        foreach ($values as $value) {
            $total = $total->plus(self::of($value));
        }

        return $total->toScale($scale, RoundingMode::HALF_UP);
    }

    public static function sub(int $scale, mixed $a, mixed $b): BigDecimal
    {
        return self::of($a)->minus(self::of($b))->toScale($scale, RoundingMode::HALF_UP);
    }

    public static function mul(int $scale, mixed $a, mixed $b): BigDecimal
    {
        return self::of($a)->multipliedBy(self::of($b))->toScale($scale, RoundingMode::HALF_UP);
    }

    /** Exact division (e.g. averages) at the given scale, half-up. */
    public static function div(int $scale, mixed $value, mixed $divisor): BigDecimal
    {
        $divisorValue = self::of($divisor);
        if ($divisorValue->isZero()) {
            throw new \DivisionByZeroError('Cannot divide by zero.');
        }

        return self::of($value)->dividedBy($divisorValue, $scale, RoundingMode::HALF_UP);
    }

    public static function compare(mixed $a, mixed $b): int
    {
        return self::of($a)->compareTo(self::of($b));
    }

    /** Round for output only. Never persist or re-enter the result of this. */
    public static function format(mixed $value, int $dp): string
    {
        return (string) self::of($value)->toScale($dp, RoundingMode::HALF_UP);
    }
}
