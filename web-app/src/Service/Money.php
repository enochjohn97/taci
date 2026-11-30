<?php

declare(strict_types=1);

namespace App\Service;

use Brick\Math\BigDecimal;

/**
 * Exact decimal helpers for POS money and fuel volumes.
 *
 * Money columns are NUMERIC(19,4); every calculation goes through BigDecimal so
 * no float ever enters a stored amount. Floats are accepted only at the edges
 * (legacy float entities such as Product::$unitPrice) and are converted through
 * a fixed-point string first.
 *
 * The decimal mechanics are shared with the P&L engine via {@see Decimal}; this
 * class fixes them to the 4-dp storage scale and renders strings for entities.
 */
final class Money
{
    /** Scale used by the monetary database columns. */
    public const SCALE = 4;

    /** Scale used by fuel volume columns. */
    public const VOLUME_SCALE = 4;

    public const DISPLAY_DP = 2;

    public static function of(mixed $value): BigDecimal
    {
        return Decimal::of($value);
    }

    /** Normalise any accepted input to the storage scale (half-up). */
    public static function normalise(mixed $value, int $scale = self::SCALE): string
    {
        return (string) Decimal::round($value, $scale);
    }

    public static function add(mixed ...$values): string
    {
        return (string) Decimal::add(self::SCALE, ...$values);
    }

    public static function sub(mixed $a, mixed $b): string
    {
        return (string) Decimal::sub(self::SCALE, $a, $b);
    }

    public static function mul(mixed $a, mixed $b): string
    {
        return (string) Decimal::mul(self::SCALE, $a, $b);
    }

    /** @param iterable<mixed> $values */
    public static function sum(iterable $values): string
    {
        return (string) Decimal::addAll(self::SCALE, $values);
    }

    /** Exact division (e.g. averages) at the storage scale. */
    public static function divide(mixed $value, int|string $divisor): string
    {
        return (string) Decimal::div(self::SCALE, $value, $divisor);
    }

    public static function compare(mixed $a, mixed $b): int
    {
        return Decimal::compare($a, $b);
    }

    public static function isZero(mixed $value): bool
    {
        return self::of($value)->isZero();
    }

    public static function isNegative(mixed $value): bool
    {
        return self::of($value)->isNegative();
    }

    /** Round for display only. */
    public static function format(mixed $value, int $dp = self::DISPLAY_DP): string
    {
        return Decimal::format($value, $dp);
    }

    /** Cast for legacy float consumers (charts, number_format). Never persist this. */
    public static function toFloat(mixed $value): float
    {
        return (float) self::normalise($value, self::SCALE);
    }
}
