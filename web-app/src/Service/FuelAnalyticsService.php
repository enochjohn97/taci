<?php

namespace App\Service;

use App\Entity\FuelEntry;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Fuel analytics + Fuel Capacity Profit & Loss engine.
 *
 * All P&L arithmetic uses brick/math BigDecimal at a fixed 6-decimal working
 * scale with half-up rounding, so no float is ever involved in a monetary or
 * volumetric calculation. (The legacy dashboard aggregates in getSummary() /
 * getChartSeries() still read pre-aggregated values as floats; they never feed
 * the P&L engine.)
 */
class FuelAnalyticsService
{
    /** Internal decimal scale (6 decimal places). */
    private const SCALE = 6;

    /** Upper bound for a single value, mirroring the old integer engine's range guard. */
    private const MAX_MAGNITUDE = '2000000000000';

    private const MONEY_DP = 2;
    private const VOLUME_DP = 3;

    public function __construct(private EntityManagerInterface $em) {}

    public function getSummary(): array
    {
        $repo = $this->em->getRepository(FuelEntry::class);

        $totalLiters = (float) ($repo->createQueryBuilder('f')
            ->select('SUM(f.literQuantity)')
            ->getQuery()
            ->getSingleScalarResult() ?? 0);

        $totalEntries = (int) $repo->createQueryBuilder('f')
            ->select('COUNT(f.id)')
            ->getQuery()
            ->getSingleScalarResult();

        $avgPrice = (float) ($repo->createQueryBuilder('f')
            ->select('AVG(f.unitPrice)')
            ->getQuery()
            ->getSingleScalarResult() ?? 0);

        return [
            'total_liters' => $totalLiters,
            'total_entries' => $totalEntries,
            'avg_unit_price' => $avgPrice,
        ];
    }

    /**
     * @return array{labels: string[], liters: float[], value: float[], price: float[]}
     */
    public function getChartSeries(string $granularity = 'daily', int $limit = 30): array
    {
        $entries = $this->em->getRepository(FuelEntry::class)
            ->findBy([], ['createdAt' => 'ASC']);

        $buckets = [];

        foreach ($entries as $entry) {
            $key = match ($granularity) {
                'weekly' => $entry->getCreatedAt()->format('o-\WW'),
                'monthly' => $entry->getCreatedAt()->format('Y-m'),
                default => $entry->getCreatedAt()->format('Y-m-d'),
            };

            if (!isset($buckets[$key])) {
                $buckets[$key] = ['liters' => 0.0, 'value' => 0.0, 'price_sum' => 0.0, 'count' => 0];
            }

            $liters = $entry->getLiterQuantity();
            $price = $entry->getUnitPrice();
            $buckets[$key]['liters'] += $liters;
            $buckets[$key]['value'] += $liters * $price;
            $buckets[$key]['price_sum'] += $price;
            $buckets[$key]['count']++;
        }

        $keys = array_keys($buckets);
        if (count($keys) > $limit) {
            $keys = array_slice($keys, -$limit);
        }

        $labels = [];
        $liters = [];
        $value = [];
        $price = [];

        foreach ($keys as $key) {
            $bucket = $buckets[$key];
            $labels[] = $key;
            $liters[] = round($bucket['liters'], 2);
            $value[] = round($bucket['value'], 2);
            $price[] = round($bucket['count'] > 0 ? $bucket['price_sum'] / $bucket['count'] : 0, 2);
        }

        return compact('labels', 'liters', 'value', 'price');
    }

    public function getChartSeriesJson(): string
    {
        return json_encode([
            'daily' => $this->getChartSeries('daily'),
            'weekly' => $this->getChartSeries('weekly', 12),
            'monthly' => $this->getChartSeries('monthly', 12),
        ], JSON_THROW_ON_ERROR);
    }

    // ---------------------------------------------------------------------
    // Fuel Capacity Profit & Loss
    // ---------------------------------------------------------------------

    /**
     * Compute the Fuel Capacity P&L for the given (raw) form input.
     *
     * @return array{ok: bool, errors?: string[], data?: array<string, mixed>, snapshot?: array<string, string>}
     */
    public function calculateFuelPnl(array $raw): array
    {
        try {
            return $this->computeFuelPnl($raw);
        } catch (\RangeException $e) {
            return ['ok' => false, 'errors' => [$e->getMessage()]];
        }
    }

    /**
     * @return array{ok: bool, errors?: string[], data?: array<string, mixed>, snapshot?: array<string, string>}
     */
    private function computeFuelPnl(array $raw): array
    {
        $model = ($raw['model'] ?? 'resale') === 'fleet' ? 'fleet' : 'resale';
        $errors = [];

        // --- Shared inputs -------------------------------------------------
        $capacity = $this->parseVolume($raw['capacity'] ?? '', 'Fuel capacity', $errors);

        $purchasePrice = $this->parseMoney($raw['purchasePrice'] ?? '', 'Purchase price per litre', $errors, true);
        $sellingPrice  = $this->parseMoney($raw['sellingPrice'] ?? '', 'Selling price per litre', $errors, $model === 'resale');
        $fixedDaily    = $this->parseMoney($raw['fixedDailyOpex'] ?? '0', 'Fixed daily OPEX', $errors, false, true);
        $fixedMonthly  = $this->parseMoney($raw['fixedMonthlyOpex'] ?? '0', 'Fixed monthly OPEX', $errors, false, true);

        $opDays = $this->parseIntRange($raw['operatingDaysPerWeek'] ?? '7', 'Operating days per week', 1, 7, $errors);
        $monthMode = ($raw['monthMode'] ?? 'weeks') === 'calendar' ? 'calendar' : 'weeks';
        $calendarDays = $this->resolveCalendarDays($raw['calendarDays'] ?? '');

        // --- Model specific inputs ----------------------------------------
        if ($model === 'resale') {
            $turnoverMode = ($raw['volumeMode'] ?? 'turnover') === 'volume' ? 'volume' : 'turnover';
            $dailySold = null;
            $turnoverPct = null;

            if ($turnoverMode === 'volume') {
                $dailySold = $this->parseVolume($raw['dailySoldVolume'] ?? '', 'Daily sold volume', $errors);
            } else {
                $turnoverPct = $this->parsePercent($raw['turnoverPct'] ?? '100', 'Capacity turnover', $errors);
            }

            $shrinkagePct = $this->parsePercent($raw['shrinkagePct'] ?? '0', 'Shrinkage', $errors, true);
            $haulagePerL  = $this->parseMoney($raw['haulagePerLitre'] ?? '0', 'Haulage per litre', $errors, false, true);
            $variablePerL = $this->parseMoney($raw['variableOpexPerLitre'] ?? '0', 'Variable OPEX per litre', $errors, false, true);

            if ($errors) {
                return ['ok' => false, 'errors' => $errors];
            }

            $soldDaily = $turnoverMode === 'volume'
                ? $dailySold
                : $this->pct($capacity, $turnoverPct);

            if ($soldDaily->isZero()) {
                return ['ok' => false, 'errors' => ['Daily sold volume resolves to zero. Increase capacity or turnover percentage.']];
            }

            $data = $this->buildResalePnl(
                $capacity,
                $soldDaily,
                $purchasePrice,
                $sellingPrice,
                $shrinkagePct,
                $haulagePerL,
                $variablePerL,
                $fixedDaily,
                $fixedMonthly,
                $opDays,
                $monthMode,
                $calendarDays,
            );

            $snapshot = [
                'model' => 'resale',
                'capacity' => $this->format($capacity, self::VOLUME_DP),
                'volumeMode' => $turnoverMode,
                'dailySoldVolume' => $this->format($soldDaily, self::VOLUME_DP),
                'turnoverPct' => $this->format($turnoverPct ?? $this->pctOf($soldDaily, $capacity), 4),
                'purchasePrice' => $this->format($purchasePrice, self::MONEY_DP),
                'sellingPrice' => $this->format($sellingPrice, self::MONEY_DP),
                'shrinkagePct' => $this->format($shrinkagePct, 4),
                'haulagePerLitre' => $this->format($haulagePerL, self::MONEY_DP),
                'variableOpexPerLitre' => $this->format($variablePerL, self::MONEY_DP),
                'fixedDailyOpex' => $this->format($fixedDaily, self::MONEY_DP),
                'fixedMonthlyOpex' => $this->format($fixedMonthly, self::MONEY_DP),
                'operatingDaysPerWeek' => (string) $opDays,
                'monthMode' => $monthMode,
            ];
        } else {
            $usageUnit = ($raw['usageUnit'] ?? 'hour') === 'km' ? 'km' : 'hour';
            $burnRate  = $this->parseDecimal($raw['burnRate'] ?? '', 'Burn rate', $errors);
            $usagePerDay = $this->parseDecimal($usageUnit === 'hour' ? ($raw['hoursPerDay'] ?? '10') : ($raw['kmPerDay'] ?? '200'), $usageUnit === 'hour' ? 'Active hours per day' : 'Kilometres per day', $errors);
            $activeUnits = $this->parseIntRange($raw['activeUnits'] ?? '1', 'Active units', 1, 100000, $errors);
            $topUpPct = $this->parsePercent($raw['topUpSurchargePct'] ?? '0', 'Top-up surcharge', $errors, true);
            $maintenanceDaily = $this->parseMoney($raw['maintenancePerDay'] ?? '0', 'Maintenance rate', $errors, false, true);

            $revenueUnit = in_array(($raw['revenueUnit'] ?? 'day'), ['day', 'hour', 'km', 'trip'], true) ? $raw['revenueUnit'] : 'day';
            $revenueRate = $this->parseMoney($raw['revenueRate'] ?? '', 'Revenue value per ' . $revenueUnit, $errors, true);
            $tripsPerDay = $this->parseDecimal($raw['tripsPerDay'] ?? '1', 'Trips per day', $errors);

            if ($errors) {
                return ['ok' => false, 'errors' => $errors];
            }

            $unitUsage = $this->mul($burnRate, $usagePerDay);       // per unit per day
            $dailyBurn = $this->mul($unitUsage, $this->dec((string) $activeUnits));

            if ($dailyBurn->isZero()) {
                return ['ok' => false, 'errors' => ['Daily burn resolves to zero. Check burn rate and active usage.']];
            }

            $data = $this->buildFleetPnl(
                $capacity,
                $dailyBurn,
                $unitUsage,
                $activeUnits,
                $purchasePrice,
                $topUpPct,
                $revenueUnit,
                $revenueRate,
                $tripsPerDay,
                $usagePerDay,
                $maintenanceDaily,
                $fixedDaily,
                $fixedMonthly,
                $opDays,
                $monthMode,
                $calendarDays,
            );

            $snapshot = [
                'model' => 'fleet',
                'capacity' => $this->format($capacity, self::VOLUME_DP),
                'usageUnit' => $usageUnit,
                'burnRate' => $this->format($burnRate, 4),
                'usagePerDay' => $this->format($usagePerDay, 4),
                'activeUnits' => (string) $activeUnits,
                'purchasePrice' => $this->format($purchasePrice, self::MONEY_DP),
                'topUpSurchargePct' => $this->format($topUpPct, 4),
                'revenueUnit' => $revenueUnit,
                'revenueRate' => $this->format($revenueRate, self::MONEY_DP),
                'tripsPerDay' => $this->format($tripsPerDay, 4),
                'maintenancePerDay' => $this->format($maintenanceDaily, self::MONEY_DP),
                'fixedDailyOpex' => $this->format($fixedDaily, self::MONEY_DP),
                'fixedMonthlyOpex' => $this->format($fixedMonthly, self::MONEY_DP),
                'operatingDaysPerWeek' => (string) $opDays,
                'monthMode' => $monthMode,
            ];
        }

        $data['model'] = $model;
        $data['snapshot'] = $snapshot;
        $data['generatedAt'] = (new \DateTimeImmutable())->format('Y-m-d H:i:s');

        return ['ok' => true, 'data' => $data, 'snapshot' => $snapshot];
    }

    private function buildResalePnl(
        BigDecimal $capacity,
        BigDecimal $soldDaily,
        BigDecimal $purchasePrice,
        BigDecimal $sellingPrice,
        BigDecimal $shrinkagePct,
        BigDecimal $haulagePerL,
        BigDecimal $variablePerL,
        BigDecimal $fixedDaily,
        BigDecimal $fixedMonthly,
        int $opDays,
        string $monthMode,
        int $calendarDays,
    ): array {
        $one = $this->one();

        // Litres that must be purchased to sell $soldDaily after shrinkage.
        $shrinkDivisor = $this->sub($one, $this->pct($one, $shrinkagePct));
        if (!$shrinkDivisor->isPositive()) {
            $shrinkDivisor = $one;
        }
        $purchased = $this->div($soldDaily, $shrinkDivisor);
        $lostVolume = $this->sub($purchased, $soldDaily);

        $revenue = $this->mul($soldDaily, $sellingPrice);
        $fuelCost = $this->mul($purchased, $purchasePrice);
        $shrinkageCost = $this->mul($lostVolume, $purchasePrice);
        $haulage = $this->mul($soldDaily, $haulagePerL);
        $variable = $this->mul($soldDaily, $variablePerL);

        $day = $this->assemblePeriod(
            'Day',
            $revenue,
            $fuelCost,
            $shrinkageCost,
            $haulage,
            $variable,
            $this->zero(),
            $this->add($fixedDaily, $this->monthlyShare($fixedMonthly, $opDays, $monthMode, $calendarDays)),
            $soldDaily,
        );

        $week = $this->scalePeriod($day, $this->dec((string) $opDays), 'Week');
        $monthDays = $this->monthlyOperatingDays($opDays, $monthMode, $calendarDays);
        $month = $this->scalePeriod($day, $this->dec((string) $monthDays), 'Month');

        // Break-even: fixed cost / contribution per litre.
        $unitCost = $this->add($this->div($purchasePrice, $shrinkDivisor), $this->add($haulagePerL, $variablePerL));
        $contribution = $this->sub($sellingPrice, $unitCost);
        $breakEvenVolume = $contribution->isPositive() ? $this->div($day['scaled']['fixedCost'], $contribution) : null;
        $breakEvenRevenue = $breakEvenVolume !== null ? $this->mul($breakEvenVolume, $sellingPrice) : null;
        $runoutDays = $this->div($capacity, $soldDaily);

        $data = [
            'currency' => '₦',
            'volumeUnit' => 'L',
            'day' => $day['out'],
            'week' => $week['out'],
            'month' => $month['out'],
            'chart' => [
                'labels' => ['Day', 'Week', 'Month'],
                'revenue' => [$day['out']['revenue'], $week['out']['revenue'], $month['out']['revenue']],
                'cost' => [$day['out']['totalCost'], $week['out']['totalCost'], $month['out']['totalCost']],
                'profit' => [$day['out']['netProfit'], $week['out']['netProfit'], $month['out']['netProfit']],
            ],
            'breakdown' => [
                ['label' => 'Fuel purchase', 'value' => $day['out']['fuelCost'], 'key' => 'fuel'],
                ['label' => 'Shrinkage allowance', 'value' => $day['out']['shrinkageCost'], 'key' => 'shrinkage'],
                ['label' => 'Haulage / transport', 'value' => $day['out']['haulage'], 'key' => 'haulage'],
                ['label' => 'Variable OPEX', 'value' => $day['out']['variableOpex'], 'key' => 'variable'],
                ['label' => 'Fixed OPEX (daily share)', 'value' => $day['out']['fixedCost'], 'key' => 'fixed'],
            ],
            'meta' => [
                'capacity' => $this->format($capacity, self::VOLUME_DP),
                'dailyVolume' => $this->format($soldDaily, self::VOLUME_DP),
                'monthlyVolume' => $month['out']['volume'],
                'operatingDaysPerWeek' => (string) $opDays,
                'monthMode' => $monthMode,
                'monthDays' => $this->format($this->dec((string) $monthDays), 2),
                'capacityTurnoverDays' => $this->format($runoutDays, 2),
                'breakEvenVolume' => $breakEvenVolume !== null ? $this->format($breakEvenVolume, self::VOLUME_DP) : null,
                'breakEvenRevenue' => $breakEvenRevenue !== null ? $this->format($breakEvenRevenue, self::MONEY_DP) : null,
                'breakEvenReachable' => $breakEvenVolume !== null && $breakEvenVolume->isLessThanOrEqualTo($soldDaily),
                'unitContribution' => $this->format($contribution, self::MONEY_DP),
                'lossPerLitre' => $contribution->isNegative() ? $this->format($contribution->abs(), self::MONEY_DP) : '0.00',
                'fixedCostDay' => $day['out']['fixedCost'],
            ],
        ];

        return $data;
    }

    private function buildFleetPnl(
        BigDecimal $capacity,
        BigDecimal $dailyBurn,
        BigDecimal $unitUsage,
        int $activeUnits,
        BigDecimal $purchasePrice,
        BigDecimal $topUpPct,
        string $revenueUnit,
        BigDecimal $revenueRate,
        BigDecimal $tripsPerDay,
        BigDecimal $usagePerDay,
        BigDecimal $maintenanceDaily,
        BigDecimal $fixedDaily,
        BigDecimal $fixedMonthly,
        int $opDays,
        string $monthMode,
        int $calendarDays,
    ): array {
        $one = $this->one();
        $units = $this->dec((string) $activeUnits);

        $fuelCost = $this->mul($dailyBurn, $purchasePrice);
        $surcharge = $this->pct($fuelCost, $topUpPct);

        // Revenue depends on billed unit.
        $factor = match ($revenueUnit) {
            'hour', 'km' => $usagePerDay,
            'trip' => $tripsPerDay,
            default => $one,
        };
        $revenue = $this->mul($this->mul($revenueRate, $factor), $units);

        $day = $this->assemblePeriod(
            'Day',
            $revenue,
            $fuelCost,
            $this->zero(),
            $surcharge,
            $this->zero(),
            $maintenanceDaily,
            $this->add($fixedDaily, $this->monthlyShare($fixedMonthly, $opDays, $monthMode, $calendarDays)),
            $dailyBurn,
        );

        $monthDays = $this->monthlyOperatingDays($opDays, $monthMode, $calendarDays);
        $week = $this->scalePeriod($day, $this->dec((string) $opDays), 'Week');
        $month = $this->scalePeriod($day, $this->dec((string) $monthDays), 'Month');

        $revenuePerUnit = $this->mul($revenueRate, $factor);
        $costPerUnit = $this->add(
            $this->mul($this->mul($unitUsage, $purchasePrice), $this->add($one, $this->pct($one, $topUpPct))),
            $maintenanceDaily,
        );
        $contribution = $this->sub($revenuePerUnit, $costPerUnit);
        $breakEvenUnits = $contribution->isPositive() ? $this->div($day['scaled']['fixedCost'], $contribution) : null;
        $runoutDays = $this->div($capacity, $dailyBurn);

        return [
            'currency' => '₦',
            'volumeUnit' => 'L',
            'day' => $day['out'],
            'week' => $week['out'],
            'month' => $month['out'],
            'chart' => [
                'labels' => ['Day', 'Week', 'Month'],
                'revenue' => [$day['out']['revenue'], $week['out']['revenue'], $month['out']['revenue']],
                'cost' => [$day['out']['totalCost'], $week['out']['totalCost'], $month['out']['totalCost']],
                'profit' => [$day['out']['netProfit'], $week['out']['netProfit'], $month['out']['netProfit']],
            ],
            'breakdown' => [
                ['label' => 'Fuel cost', 'value' => $day['out']['fuelCost'], 'key' => 'fuel'],
                ['label' => 'Top-up surcharge', 'value' => $day['out']['haulage'], 'key' => 'surcharge'],
                ['label' => 'Maintenance', 'value' => $day['out']['maintenance'], 'key' => 'maintenance'],
                ['label' => 'Fixed OPEX (daily share)', 'value' => $day['out']['fixedCost'], 'key' => 'fixed'],
            ],
            'meta' => [
                'capacity' => $this->format($capacity, self::VOLUME_DP),
                'dailyVolume' => $this->format($dailyBurn, self::VOLUME_DP),
                'monthlyVolume' => $month['out']['volume'],
                'operatingDaysPerWeek' => (string) $opDays,
                'monthMode' => $monthMode,
                'monthDays' => $this->format($this->dec((string) $monthDays), 2),
                'capacityTurnoverDays' => $this->format($runoutDays, 2),
                'breakEvenUnits' => $breakEvenUnits !== null ? $this->format($breakEvenUnits, 2) : null,
                // Both sides are BigDecimal now, so a raw count can no longer
                // be compared against an unscaled value.
                'breakEvenReachable' => $breakEvenUnits !== null && $breakEvenUnits->isLessThanOrEqualTo($units),
                'unitContribution' => $this->format($contribution, self::MONEY_DP),
                'activeUnits' => (string) $activeUnits,
                'revenueUnit' => $revenueUnit,
                'fixedCostDay' => $day['out']['fixedCost'],
                'breakEvenVolume' => null,
                'breakEvenRevenue' => null,
            ],
        ];
    }

    /**
     * Build one day's period figures plus the exact values used for rollups.
     *
     * @return array{out: array<string, string|null>, scaled: array<string, BigDecimal>}
     */
    private function assemblePeriod(
        string $label,
        BigDecimal $revenue,
        BigDecimal $fuelCost,
        BigDecimal $shrinkageCost,
        BigDecimal $haulage,
        BigDecimal $variable,
        BigDecimal $maintenance,
        BigDecimal $fixedCost,
        BigDecimal $volume,
    ): array {
        $totalCost = $this->add($this->add($fuelCost, $this->add($shrinkageCost, $haulage)), $this->add($variable, $this->add($maintenance, $fixedCost)));
        $net = $this->sub($revenue, $totalCost);
        $margin = $revenue->isPositive() ? $this->mul($this->div($net, $revenue), $this->dec('100')) : null;

        $scaled = [
            'revenue' => $revenue,
            'fuelCost' => $fuelCost,
            'shrinkageCost' => $shrinkageCost,
            'haulage' => $haulage,
            'variableOpex' => $variable,
            'maintenance' => $maintenance,
            'fixedCost' => $fixedCost,
            'totalCost' => $totalCost,
            'netProfit' => $net,
            'volume' => $volume,
        ];

        $out = [
            'label' => $label,
            'revenue' => $this->format($revenue, self::MONEY_DP),
            'fuelCost' => $this->format($fuelCost, self::MONEY_DP),
            'shrinkageCost' => $this->format($shrinkageCost, self::MONEY_DP),
            'haulage' => $this->format($haulage, self::MONEY_DP),
            'variableOpex' => $this->format($variable, self::MONEY_DP),
            'maintenance' => $this->format($maintenance, self::MONEY_DP),
            'fixedCost' => $this->format($fixedCost, self::MONEY_DP),
            'totalCost' => $this->format($totalCost, self::MONEY_DP),
            'netProfit' => $this->format($net, self::MONEY_DP),
            'marginPct' => $margin !== null ? $this->format($margin, 2) : null,
            'volume' => $this->format($volume, self::VOLUME_DP),
            'status' => $net->isPositive() ? 'profit' : ($net->isNegative() ? 'loss' : 'break_even'),
        ];

        return ['out' => $out, 'scaled' => $scaled];
    }

    /**
     * Roll a day up to a longer period using full-precision decimals,
     * so intermediate precision is kept and only the display rounded.
     *
     * @return array{out: array<string, string|null>, scaled: array<string, BigDecimal>}
     */
    private function scalePeriod(array $dayPeriod, BigDecimal $factor, string $label): array
    {
        $scaled = [];
        foreach ($dayPeriod['scaled'] as $key => $value) {
            $scaled[$key] = $this->mul($value, $factor);
        }

        $out = ['label' => $label];
        foreach ($scaled as $key => $value) {
            $out[$key] = $this->format($value, $key === 'volume' ? self::VOLUME_DP : self::MONEY_DP);
        }

        $margin = $scaled['revenue']->isPositive()
            ? $this->mul($this->div($scaled['netProfit'], $scaled['revenue']), $this->dec('100'))
            : null;
        $out['marginPct'] = $margin !== null ? $this->format($margin, 2) : null;
        $out['status'] = $scaled['netProfit']->isPositive() ? 'profit' : ($scaled['netProfit']->isNegative() ? 'loss' : 'break_even');

        return ['out' => $out, 'scaled' => $scaled];
    }

    private function monthlyOperatingDays(int $opDays, string $monthMode, int $calendarDays): int
    {
        // 4.3333 weeks per month, or the exact calendar days scaled by the weekly pattern.
        if ($monthMode === 'calendar') {
            return (int) round($calendarDays * $opDays / 7, 0);
        }

        return (int) floor($opDays * 4.3333);
    }

    private function monthlyShare(BigDecimal $fixedMonthly, int $opDays, string $monthMode, int $calendarDays): BigDecimal
    {
        if ($fixedMonthly->isZero()) {
            return $this->zero();
        }

        $operatingDays = $this->monthlyOperatingDays($opDays, $monthMode, $calendarDays);

        return $this->div($fixedMonthly, $this->dec((string) max(1, $operatingDays)));
    }

    private function resolveCalendarDays(mixed $raw): int
    {
        $days = (int) ($raw ?: 0);
        if ($days >= 28 && $days <= 31) {
            return $days;
        }

        return (int) (new \DateTimeImmutable('now'))->format('t');
    }

    // ---------------------------------------------------------------------

    // Input parsing / normalisation
    // ---------------------------------------------------------------------

    /**
     * Normalise free-form fuel capacity input such as "100,000 L" or "100.00 L".
     *
     * @return array{ok: bool, value: string, error: ?string}
     */
    public function normaliseCapacityInput(mixed $raw): array
    {
        $errors = [];
        try {
            $value = $this->parseVolume($raw, 'Fuel capacity', $errors);
        } catch (\RangeException $e) {
            return ['ok' => false, 'value' => '', 'error' => $e->getMessage()];
        }

        if ($errors) {
            return ['ok' => false, 'value' => '', 'error' => $errors[0]];
        }

        return ['ok' => true, 'value' => $this->format($value, self::VOLUME_DP), 'error' => null];
    }

    private function normaliseNumericString(mixed $raw): ?string
    {
        if ($raw === null || is_array($raw) || is_object($raw)) {
            return null;
        }

        $s = trim((string) $raw);
        if ($s === '') {
            return null;
        }

        // Scientific notation is not an accepted fuel quantity format ("1e6" must not become 16).
        if (preg_match('/\d[eE][-+]?\d/', $s) === 1) {
            return null;
        }

        // Strip currency, units, spaces and thin/non-breaking separators.
        $s = preg_replace('/[^\d,.\-]/u', '', $s) ?? '';
        if ($s === '' || $s === '-') {
            return null;
        }

        $hasComma = str_contains($s, ',');
        $hasDot = str_contains($s, '.');

        if ($hasComma && $hasDot) {
            if (strrpos($s, ',') > strrpos($s, '.')) {
                // 1.234,56 -> European
                $s = str_replace('.', '', $s);
                $s = str_replace(',', '.', $s);
            } else {
                $s = str_replace(',', '', $s);
            }
        } elseif ($hasComma) {
            if (preg_match('/^\d{1,3}(,\d{3})+$/', $s) === 1) {
                $s = str_replace(',', '', $s);
            } else {
                $s = str_replace(',', '.', $s);
            }
        }

        return preg_match('/^-?\d+(\.\d+)?$/', $s) === 1 ? $s : null;
    }

    private function parseVolume(mixed $raw, string $label, array &$errors): ?BigDecimal
    {
        $normalised = $this->normaliseNumericString($raw);

        if ($normalised === null) {
            $errors[] = sprintf('%s must be a number (for example 100,000 L or 100.00 L).', $label);

            return null;
        }

        $value = $this->dec($normalised);
        if (!$value->isPositive()) {
            $errors[] = sprintf('%s must be greater than zero.', $label);

            return null;
        }
        if ($this->format($value, self::VOLUME_DP) === '0.000') {
            $errors[] = sprintf('%s is too small; use at least 0.001 L.', $label);

            return null;
        }

        return $value;
    }

    private function parseMoney(mixed $raw, string $label, array &$errors, bool $required = false, bool $allowZero = false): BigDecimal
    {
        $normalised = $this->normaliseNumericString($raw);

        if ($normalised === null) {
            if ($required) {
                $errors[] = sprintf('%s is required.', $label);
            }

            return $this->zero();
        }

        $value = $this->dec($normalised);
        if ($value->isNegative()) {
            $errors[] = sprintf('%s cannot be negative.', $label);

            return $this->zero();
        }
        if ($required && $value->isZero()) {
            $errors[] = sprintf('%s must be greater than zero.', $label);

            return $this->zero();
        }
        if (!$allowZero && $value->isZero() && $required) {
            $errors[] = sprintf('%s must be greater than zero.', $label);
        }

        return $value;
    }

    private function parsePercent(mixed $raw, string $label, array &$errors, bool $allowZero = true): BigDecimal
    {
        $normalised = $this->normaliseNumericString($raw);
        if ($normalised === null) {
            if ($raw === null || trim((string) $raw) === '') {
                return $this->zero();
            }
            $errors[] = sprintf('%s must be a percentage between 0 and 100.', $label);

            return $this->zero();
        }

        $value = $this->dec($normalised);
        if ($value->isNegative() || $value->isGreaterThan($this->dec('100'))) {
            $errors[] = sprintf('%s must be between 0%% and 100%%.', $label);

            return $this->zero();
        }
        if (!$allowZero && $value->isZero()) {
            $errors[] = sprintf('%s must be greater than zero.', $label);
        }

        return $value;
    }

    private function parseDecimal(mixed $raw, string $label, array &$errors): ?BigDecimal
    {
        $normalised = $this->normaliseNumericString($raw);
        if ($normalised === null) {
            $errors[] = sprintf('%s must be a number greater than zero.', $label);

            return null;
        }

        $value = $this->dec($normalised);
        if (!$value->isPositive()) {
            $errors[] = sprintf('%s must be greater than zero.', $label);

            return null;
        }

        return $value;
    }

    private function parseIntRange(mixed $raw, string $label, int $min, int $max, array &$errors): ?int
    {
        $normalised = $this->normaliseNumericString($raw);
        if ($normalised === null || preg_match('/^-?\d+$/', $normalised) !== 1) {
            $errors[] = sprintf('%s must be a whole number between %d and %d.', $label, $min, $max);

            return null;
        }

        $value = (int) $normalised;
        if ($value < $min || $value > $max) {
            $errors[] = sprintf('%s must be between %d and %d.', $label, $min, $max);

            return null;
        }

        return $value;
    }

    // ---------------------------------------------------------------------
    // Decimal engine (brick/math BigDecimal, 6-dp working scale, half-up)
    // ---------------------------------------------------------------------

    /**
     * Normalise any value onto the working scale, rejecting magnitudes too large to trust.
     *
     * The range guard is P&L policy; coercion and rounding come from the shared
     * {@see Decimal} core used by the POS money layer.
     */
    private function dec(string|int|float|BigDecimal $value): BigDecimal
    {
        $decimal = Decimal::of($value);

        if ($decimal->abs()->isGreaterThan(self::MAX_MAGNITUDE)) {
            throw new \RangeException('Fuel P&L value exceeds the supported range. Reduce the magnitude of your inputs.');
        }

        return Decimal::round($decimal, self::SCALE);
    }

    /** Render a value at a display precision without changing the stored value. */
    private function format(BigDecimal $value, int $dp): string
    {
        return Decimal::format($value, max(0, min(self::SCALE, $dp)));
    }

    private function one(): BigDecimal
    {
        return $this->dec('1');
    }

    private function zero(): BigDecimal
    {
        return $this->dec('0');
    }

    private function add(BigDecimal $a, BigDecimal $b): BigDecimal
    {
        return $this->dec(Decimal::add(self::SCALE, $a, $b));
    }

    private function sub(BigDecimal $a, BigDecimal $b): BigDecimal
    {
        return $this->dec(Decimal::sub(self::SCALE, $a, $b));
    }

    private function mul(BigDecimal $a, BigDecimal $b): BigDecimal
    {
        return $this->dec(Decimal::mul(self::SCALE, $a, $b));
    }

    /** Division rounded half-up to the working scale. */
    private function div(BigDecimal $a, BigDecimal $b): BigDecimal
    {
        return Decimal::div(self::SCALE, $a, $b);
    }

    /** Percentage of a value: pct(x, 12%) === x * 12 / 100. */
    private function pct(BigDecimal $value, BigDecimal $percent): BigDecimal
    {
        return $this->div($this->mul($value, $percent), $this->dec('100'));
    }

    private function pctOf(BigDecimal $part, BigDecimal $whole): BigDecimal
    {
        if ($whole->isZero()) {
            return $this->zero();
        }

        return $this->mul($this->div($part, $whole), $this->dec('100'));
    }
}
