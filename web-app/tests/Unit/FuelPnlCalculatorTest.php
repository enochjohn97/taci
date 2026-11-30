<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\FuelAnalyticsService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the Fuel Capacity Profit & Loss engine.
 *
 * Every monetary and volumetric expectation is an exact decimal string:
 * a single float would change the result and fail these assertions.
 */
final class FuelPnlCalculatorTest extends TestCase
{
    private FuelAnalyticsService $service;

    protected function setUp(): void
    {
        // calculateFuelPnl() never touches the entity manager; it is only needed
        // by the dashboard aggregate helpers on the same service.
        $this->service = new FuelAnalyticsService($this->createMock(EntityManagerInterface::class));
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    /** @param array<string, string> $overrides */
    private function resale(array $overrides = []): array
    {
        return array_merge([
            'model' => 'resale',
            'capacity' => '100,000 L',
            'volumeMode' => 'turnover',
            'turnoverPct' => '100',
            'purchasePrice' => '600',
            'sellingPrice' => '720',
            'shrinkagePct' => '1',
            'haulagePerLitre' => '5',
            'variableOpexPerLitre' => '2',
            'fixedDailyOpex' => '20000',
            'fixedMonthlyOpex' => '300000',
            'operatingDaysPerWeek' => '7',
            'monthMode' => 'weeks',
        ], $overrides);
    }

    /** @param array<string, string> $overrides */
    private function fleet(array $overrides = []): array
    {
        return array_merge([
            'model' => 'fleet',
            'capacity' => '20000',
            'purchasePrice' => '900',
            'usageUnit' => 'hour',
            'burnRate' => '12.5',
            'hoursPerDay' => '10',
            'activeUnits' => '3',
            'topUpSurchargePct' => '2',
            'maintenancePerDay' => '15000',
            'revenueUnit' => 'hour',
            'revenueRate' => '9000',
            'tripsPerDay' => '1',
            'fixedDailyOpex' => '5000',
            'fixedMonthlyOpex' => '100000',
            'operatingDaysPerWeek' => '7',
            'monthMode' => 'weeks',
        ], $overrides);
    }

    /** @param array<string, string> $input */
    private function calculate(array $input): array
    {
        $result = $this->service->calculateFuelPnl($input);

        if ($result['ok'] !== true) {
            self::fail('Expected a successful calculation, got: ' . implode(' | ', $result['errors'] ?? ['(no errors reported)']));
        }
        $this->assertArrayHasKey('data', $result);

        return $result['data'];
    }

    // -----------------------------------------------------------------
    // Resale model — single day
    // -----------------------------------------------------------------

    public function testResaleDayUsesExactDecimalArithmetic(): void
    {
        $data = $this->calculate($this->resale())['day'];

        self::assertSame('72000000.00', $data['revenue']);
        // 100,000 L sold with 1% shrinkage requires 101,010.101010... L purchased.
        self::assertSame('60606060.61', $data['fuelCost']);
        self::assertSame('606060.61', $data['shrinkageCost']);
        self::assertSame('500000.00', $data['haulage']);
        self::assertSame('200000.00', $data['variableOpex']);
        self::assertSame('30000.00', $data['fixedCost']);
        self::assertSame('61942121.21', $data['totalCost']);
        self::assertSame('10057878.79', $data['netProfit']);
        self::assertSame('13.97', $data['marginPct']);
        self::assertSame('100000.000', $data['volume']);
        self::assertSame('profit', $data['status']);
    }

    public function testResaleCapacityTurnoverDays(): void
    {
        $data = $this->calculate($this->resale(['capacity' => '50,000', 'volumeMode' => 'volume', 'dailySoldVolume' => '12,500 L']));

        self::assertSame('12500.000', $data['day']['volume']);
        self::assertSame('4.00', $data['meta']['capacityTurnoverDays']);
    }

    // -----------------------------------------------------------------
    // Rollups — week / month basis
    // -----------------------------------------------------------------

    public function testWeekAndMonthRollupsUseSevenDaysAnd43333Weeks(): void
    {
        $data = $this->calculate($this->resale());

        self::assertSame('30.00', $data['meta']['monthDays']);
        self::assertSame('700000.000', $data['week']['volume']);
        self::assertSame('504000000.00', $data['week']['revenue']);
        self::assertSame('433594848.48', $data['week']['totalCost']);
        self::assertSame('70405151.52', $data['week']['netProfit']);
        self::assertSame('3000000.000', $data['month']['volume']);
        self::assertSame('2160000000.00', $data['month']['revenue']);
        self::assertSame('1858263636.36', $data['month']['totalCost']);
        self::assertSame('301736363.64', $data['month']['netProfit']);
        self::assertSame('13.97', $data['month']['marginPct']);
    }

    public function testFiveOperatingDaysPerWeekUses21MonthDaysInWeekMode(): void
    {
        $data = $this->calculate($this->resale(['operatingDaysPerWeek' => '5']));

        self::assertSame('21.00', $data['meta']['monthDays']);
        self::assertSame('1512000000.00', $data['month']['revenue']);
        self::assertSame('360000000.00', $data['week']['revenue']);
    }

    public function testCalendarMonthScalesByExactCalendarDays(): void
    {
        $data = $this->calculate($this->resale([
            'capacity' => '50,000',
            'volumeMode' => 'volume',
            'dailySoldVolume' => '12,500 L',
            'purchasePrice' => '600.50',
            'sellingPrice' => '700.00',
            'shrinkagePct' => '0.5',
            'haulagePerLitre' => '0',
            'variableOpexPerLitre' => '0',
            'fixedDailyOpex' => '0',
            'fixedMonthlyOpex' => '0',
            'operatingDaysPerWeek' => '5',
            'monthMode' => 'calendar',
            'calendarDays' => '31',
        ]));

        // 31 calendar days at 5 operating days per week => 22.14 => 22 operating days.
        self::assertSame('22.00', $data['meta']['monthDays']);
        self::assertSame('8750000.00', $data['day']['revenue']);
        self::assertSame('7543969.85', $data['day']['fuelCost']);
        self::assertSame('37719.85', $data['day']['shrinkageCost']);
        self::assertSame('7581689.70', $data['day']['totalCost']);
        self::assertSame('1168310.30', $data['day']['netProfit']);
        self::assertSame('13.35', $data['day']['marginPct']);
        self::assertSame('192500000.00', $data['month']['revenue']);
        self::assertSame('275000.000', $data['month']['volume']);
        // 12,500 / 0.995 = 12,562.814070 L exactly at the engine's 10^-6 scale,
        // so the 22-day rollup is 25,702,826.6378... and rounds up to .64.
        self::assertSame('25702826.64', $data['month']['netProfit']);
        self::assertSame('5841551.51', $data['week']['netProfit']);
    }

    public function testCalendarMonthFallsBackToCurrentMonthWhenDaysOutOfRange(): void
    {
        $data = $this->calculate($this->resale(['monthMode' => 'calendar', 'calendarDays' => '5']));

        self::assertSame((new \DateTimeImmutable('now'))->format('t') . '.00', $data['meta']['monthDays']);
    }

    public function testMonthlyFixedOpexIsSpreadOverOperatingDays(): void
    {
        $weekly = $this->calculate($this->resale(['fixedDailyOpex' => '0']));
        self::assertSame('10000.00', $weekly['day']['fixedCost']);
        self::assertSame('300000.00', $weekly['month']['fixedCost']);

        $calendar = $this->calculate($this->resale([
            'fixedDailyOpex' => '0',
            'fixedMonthlyOpex' => '3100',
            'monthMode' => 'calendar',
            'calendarDays' => '31',
        ]));
        self::assertSame('31.00', $calendar['meta']['monthDays']);
        self::assertSame('100.00', $calendar['day']['fixedCost']);
        self::assertSame('3100.00', $calendar['month']['fixedCost']);
    }

    // -----------------------------------------------------------------
    // Shrinkage
    // -----------------------------------------------------------------

    public function testShrinkageIncreasesPurchasedLitresAndAllowance(): void
    {
        $data = $this->calculate($this->resale([
            'capacity' => '1000',
            'shrinkagePct' => '10',
            'haulagePerLitre' => '0',
            'variableOpexPerLitre' => '0',
            'fixedDailyOpex' => '0',
            'fixedMonthlyOpex' => '0',
        ]));

        // Sold 1,000 L at 10% shrinkage => 1,111.111111 L purchased.
        self::assertSame('666666.67', $data['day']['fuelCost']);
        self::assertSame('66666.67', $data['day']['shrinkageCost']);
        self::assertSame('1000.000', $data['day']['volume']);
    }

    public function testZeroShrinkageHasNoAllowance(): void
    {
        $data = $this->calculate($this->resale([
            'capacity' => '1000',
            'shrinkagePct' => '0',
            'haulagePerLitre' => '0',
            'variableOpexPerLitre' => '0',
            'fixedDailyOpex' => '0',
            'fixedMonthlyOpex' => '0',
        ]));

        self::assertSame('600000.00', $data['day']['fuelCost']);
        self::assertSame('0.00', $data['day']['shrinkageCost']);
    }

    // -----------------------------------------------------------------
    // Break-even
    // -----------------------------------------------------------------

    public function testBreakEvenVolumeAndRevenue(): void
    {
        $data = $this->calculate($this->resale([
            'shrinkagePct' => '0',
            'haulagePerLitre' => '0',
            'variableOpexPerLitre' => '0',
            'fixedDailyOpex' => '50000',
            'fixedMonthlyOpex' => '0',
        ]));

        self::assertSame('120.00', $data['meta']['unitContribution']);
        self::assertSame('416.667', $data['meta']['breakEvenVolume']);
        self::assertSame('300000.00', $data['meta']['breakEvenRevenue']);
        self::assertTrue($data['meta']['breakEvenReachable']);
        self::assertSame('0.00', $data['meta']['lossPerLitre']);
    }

    public function testBreakEvenIsUnreachableWhenContributionIsNegative(): void
    {
        $data = $this->calculate($this->resale([
            'sellingPrice' => '550',
            'shrinkagePct' => '0',
            'haulagePerLitre' => '0',
            'variableOpexPerLitre' => '0',
            'fixedDailyOpex' => '0',
            'fixedMonthlyOpex' => '0',
        ]));

        self::assertNull($data['meta']['breakEvenVolume']);
        self::assertNull($data['meta']['breakEvenRevenue']);
        self::assertFalse($data['meta']['breakEvenReachable']);
        self::assertSame('-50.00', $data['meta']['unitContribution']);
        self::assertSame('50.00', $data['meta']['lossPerLitre']);
        self::assertSame('loss', $data['day']['status']);
        self::assertSame('-9.09', $data['day']['marginPct']);
        self::assertSame('-5000000.00', $data['day']['netProfit']);
    }

    public function testResaleLossStatusIsReportedOnEveryPeriod(): void
    {
        $data = $this->calculate($this->resale([
            'capacity' => '1000',
            'purchasePrice' => '700',
            'sellingPrice' => '600',
            'shrinkagePct' => '0',
            'haulagePerLitre' => '0',
            'variableOpexPerLitre' => '0',
            'fixedDailyOpex' => '0',
            'fixedMonthlyOpex' => '0',
        ]));

        self::assertSame('loss', $data['day']['status']);
        self::assertSame('loss', $data['week']['status']);
        self::assertSame('loss', $data['month']['status']);
    }

    // -----------------------------------------------------------------
    // Fleet / generator model
    // -----------------------------------------------------------------

    public function testFleetHourlyModelSplitsFuelCostAndSurcharge(): void
    {
        $data = $this->calculate($this->fleet());

        // 12.5 L/h * 10 h * 3 units = 375 L burned per day.
        self::assertSame('375.000', $data['day']['volume']);
        // Fuel and the 2% top-up surcharge are counted once each.
        self::assertSame('337500.00', $data['day']['fuelCost']);
        self::assertSame('6750.00', $data['day']['haulage']);
        self::assertSame('15000.00', $data['day']['maintenance']);
        self::assertSame('8333.33', $data['day']['fixedCost']);
        self::assertSame('367583.33', $data['day']['totalCost']);
        self::assertSame('270000.00', $data['day']['revenue']);
        self::assertSame('-97583.33', $data['day']['netProfit']);
        self::assertSame('-36.14', $data['day']['marginPct']);
        self::assertSame('loss', $data['day']['status']);
        self::assertSame('1890000.00', $data['week']['revenue']);
        self::assertSame('-683083.33', $data['week']['netProfit']);
        self::assertSame('-2927500.00', $data['month']['netProfit']);
        self::assertNull($data['meta']['breakEvenUnits']);
        self::assertSame('-39750.00', $data['meta']['unitContribution']);
    }

    public function testFleetKmModelIsProfitableAndBreakEvenPerUnit(): void
    {
        $data = $this->calculate($this->fleet([
            'usageUnit' => 'km',
            'burnRate' => '0.35',
            'kmPerDay' => '250',
            'activeUnits' => '4',
            'revenueUnit' => 'km',
            'revenueRate' => '1500',
            'maintenancePerDay' => '8000',
            'operatingDaysPerWeek' => '6',
            'monthMode' => 'calendar',
            'calendarDays' => '30',
        ]));

        self::assertSame('350.000', $data['day']['volume']);
        self::assertSame('315000.00', $data['day']['fuelCost']);
        self::assertSame('6300.00', $data['day']['haulage']);
        self::assertSame('8000.00', $data['day']['maintenance']);
        self::assertSame('8846.15', $data['day']['fixedCost']);
        self::assertSame('338146.15', $data['day']['totalCost']);
        self::assertSame('1500000.00', $data['day']['revenue']);
        self::assertSame('1161853.85', $data['day']['netProfit']);
        self::assertSame('77.46', $data['day']['marginPct']);
        self::assertSame('profit', $data['day']['status']);
        self::assertSame('26.00', $data['meta']['monthDays']);
        self::assertSame('57.14', $data['meta']['capacityTurnoverDays']);
        self::assertSame('286675.00', $data['meta']['unitContribution']);
        self::assertSame('0.03', $data['meta']['breakEvenUnits']);
        self::assertTrue($data['meta']['breakEvenReachable']);
    }

    /**
     * @dataProvider fleetRevenueUnitProvider
     */
    public function testFleetRevenueIsBilledPerChosenUnit(string $unit, string $trips, string $expectedRevenue): void
    {
        $data = $this->calculate($this->fleet(['revenueUnit' => $unit, 'tripsPerDay' => $trips]));

        self::assertSame($expectedRevenue, $data['day']['revenue']);
    }

    /** @return iterable<string, array{string, string, string}> */
    public function fleetRevenueUnitProvider(): iterable
    {
        // 9,000 NGN per unit, 10 h/day, 3 units.
        yield 'per hour' => ['hour', '1', '270000.00'];
        yield 'per day' => ['day', '1', '27000.00'];
        yield 'per km (10 km/day each)' => ['km', '1', '270000.00'];
        yield 'per trip (3 trips)' => ['trip', '3', '81000.00'];
    }

    public function testUnknownModelFallsBackToResale(): void
    {
        $data = $this->calculate($this->resale(['model' => 'something-else']));

        self::assertSame('resale', $data['model']);
    }

    // -----------------------------------------------------------------
    // Decimal hygiene
    // -----------------------------------------------------------------

    public function testAllPeriodValuesAreDecimalStringsNeverFloats(): void
    {
        foreach ([$this->resale(), $this->fleet()] as $input) {
            $data = $this->calculate($input);

            foreach (['day', 'week', 'month'] as $period) {
                foreach ($data[$period] as $key => $value) {
                    if (in_array($key, ['label', 'status'], true) || $value === null) {
                        continue;
                    }
                    self::assertIsString($value, sprintf('%s.%s must be a decimal string', $period, $key));
                    $pattern = $key === 'volume' ? '/^-?\d+\.\d{3}$/' : '/^-?\d+\.\d{2}$/';
                    self::assertMatchesRegularExpression($pattern, $value, sprintf('%s.%s = %s', $period, $key, $value));
                }
            }
        }
    }

    public function testSmallValuesKeepExactPrecision(): void
    {
        $data = $this->calculate($this->resale([
            'capacity' => '0.300',
            'volumeMode' => 'volume',
            'dailySoldVolume' => '0.100',
            'purchasePrice' => '0.700',
            'sellingPrice' => '1.100',
            'shrinkagePct' => '0',
            'haulagePerLitre' => '0',
            'variableOpexPerLitre' => '0',
            'fixedDailyOpex' => '0',
            'fixedMonthlyOpex' => '0',
        ]));

        // 0.1 * 1.1 must be exactly 0.11, not 0.11000000000000001.
        self::assertSame('0.11', $data['day']['revenue']);
        self::assertSame('0.07', $data['day']['fuelCost']);
        self::assertSame('0.04', $data['day']['netProfit']);
        self::assertSame('0.77', $data['week']['revenue']);
        self::assertSame('3.30', $data['month']['revenue']);
        self::assertSame('1.20', $data['month']['netProfit']);
    }

    // -----------------------------------------------------------------
    // Input normalisation
    // -----------------------------------------------------------------

    /**
     * @dataProvider capacityInputProvider
     */
    public function testCapacityInputNormalisation(string $raw, ?string $expected): void
    {
        $result = $this->service->normaliseCapacityInput($raw);

        if ($expected === null) {
            self::assertFalse($result['ok'], sprintf('"%s" should be rejected', $raw));
            self::assertNotNull($result['error']);

            return;
        }

        self::assertTrue($result['ok'], sprintf('"%s" was rejected: %s', $raw, (string) $result['error']));
        self::assertSame($expected, $result['value']);
    }

    /** @return iterable<string, array{string, ?string}> */
    public function capacityInputProvider(): iterable
    {
        yield 'thousands comma and unit' => ['100,000 L', '100000.000'];
        yield 'two decimals and unit' => ['100.00 L', '100.000'];
        yield 'european separators' => ['1.234,56 L', '1234.560'];
        yield 'naira prefix' => ['₦1,000.50 L', '1000.500'];
        yield 'comma as decimal' => ['100,00 L', '100.000'];
        yield 'spaces inside number' => [' 99 999 L ', '99999.000'];
        yield 'no unit' => ['250', '250.000'];
        yield 'text' => ['abc', null];
        yield 'scientific notation' => ['1e6', null];
        yield 'zero' => ['0 L', null];
        yield 'negative' => ['-25', null];
        yield 'too small' => ['0.0001', null];
        yield 'empty' => ['', null];
    }

    // -----------------------------------------------------------------
    // Invalid input / validation
    // -----------------------------------------------------------------

    /**
     * @dataProvider invalidInputProvider
     *
     * @param array<string, string> $overrides
     */
    public function testInvalidInputIsRejected(array $overrides, string $expectedFragment): void
    {
        $result = $this->service->calculateFuelPnl($this->resale($overrides));

        self::assertFalse($result['ok'], 'Input should have been rejected: ' . json_encode($overrides));
        self::assertNotEmpty($result['errors']);
        self::assertStringContainsString($expectedFragment, implode(' | ', $result['errors']));
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public function invalidInputProvider(): iterable
    {
        yield 'empty capacity' => [['capacity' => ''], 'Fuel capacity must be a number'];
        yield 'text capacity' => [['capacity' => 'abc'], 'Fuel capacity must be a number'];
        yield 'zero capacity' => [['capacity' => '0'], 'must be greater than zero'];
        yield 'negative capacity' => [['capacity' => '-5'], 'must be greater than zero'];
        yield 'capacity out of supported range' => [['capacity' => '999999999999999999999'], 'exceeds the supported range'];
        yield 'missing purchase price' => [['purchasePrice' => ''], 'Purchase price per litre is required'];
        yield 'negative purchase price' => [['purchasePrice' => '-1'], 'cannot be negative'];
        yield 'zero selling price' => [['sellingPrice' => '0'], 'Selling price per litre must be greater than zero'];
        yield 'negative selling price' => [['sellingPrice' => '-720'], 'cannot be negative'];
        yield 'negative fixed opex' => [['fixedDailyOpex' => '-5'], 'cannot be negative'];
        yield 'negative monthly opex' => [['fixedMonthlyOpex' => '-5000'], 'cannot be negative'];
        yield 'turnover above 100%' => [['turnoverPct' => '150'], 'between 0% and 100%'];
        yield 'zero turnover' => [['turnoverPct' => '0'], 'resolves to zero'];
        yield 'shrinkage above 100%' => [['shrinkagePct' => '120'], 'between 0% and 100%'];
        yield 'negative shrinkage' => [['shrinkagePct' => '-1'], 'between 0% and 100%'];
        yield 'zero operating days' => [['operatingDaysPerWeek' => '0'], 'between 1 and 7'];
        yield 'eight operating days' => [['operatingDaysPerWeek' => '8'], 'between 1 and 7'];
        yield 'fractional operating days' => [['operatingDaysPerWeek' => '3.5'], 'must be a whole number'];
        yield 'explicit volume missing' => [['volumeMode' => 'volume', 'dailySoldVolume' => ''], 'Daily sold volume must be a number'];
        yield 'explicit volume zero' => [['volumeMode' => 'volume', 'dailySoldVolume' => '0'], 'must be greater than zero'];
    }

    /**
     * @dataProvider invalidFleetInputProvider
     *
     * @param array<string, string> $overrides
     */
    public function testInvalidFleetInputIsRejected(array $overrides, string $expectedFragment): void
    {
        $result = $this->service->calculateFuelPnl($this->fleet($overrides));

        self::assertFalse($result['ok'], 'Fleet input should have been rejected: ' . json_encode($overrides));
        self::assertStringContainsString($expectedFragment, implode(' | ', $result['errors']));
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public function invalidFleetInputProvider(): iterable
    {
        yield 'zero burn rate' => [['burnRate' => '0'], 'Burn rate must be greater than zero'];
        yield 'text burn rate' => [['burnRate' => 'lots'], 'Burn rate must be a number greater than zero'];
        yield 'zero active units' => [['activeUnits' => '0'], 'Active units must be between 1 and 100000'];
        yield 'zero hours' => [['hoursPerDay' => '0'], 'Active hours per day must be greater than zero'];
        yield 'zero km' => [['usageUnit' => 'km', 'kmPerDay' => '0'], 'Kilometres per day must be greater than zero'];
        yield 'surcharge above 100%' => [['topUpSurchargePct' => '101'], 'between 0% and 100%'];
        yield 'missing revenue rate' => [['revenueRate' => ''], 'Revenue value per hour is required'];
    }

    public function testMultipleProblemsAreReportedTogether(): void
    {
        $result = $this->service->calculateFuelPnl($this->resale([
            'capacity' => 'abc',
            'purchasePrice' => '-1',
            'sellingPrice' => '',
            'operatingDaysPerWeek' => '9',
            'turnoverPct' => '150',
        ]));

        self::assertFalse($result['ok']);
        self::assertGreaterThanOrEqual(5, count($result['errors']));
    }

    public function testSnapshotEchoesNormalisedInputs(): void
    {
        $result = $this->service->calculateFuelPnl($this->resale([
            'capacity' => '100,000 L',
            'purchasePrice' => '₦600.00',
            'operatingDaysPerWeek' => '6',
        ]));

        self::assertTrue($result['ok']);
        self::assertSame('resale', $result['snapshot']['model']);
        self::assertSame('100000.000', $result['snapshot']['capacity']);
        self::assertSame('600.00', $result['snapshot']['purchasePrice']);
        self::assertSame('6', $result['snapshot']['operatingDaysPerWeek']);
        self::assertArrayHasKey('generatedAt', $result['data']);
        self::assertSame('₦', $result['data']['currency']);
        self::assertSame(['Day', 'Week', 'Month'], $result['data']['chart']['labels']);
        self::assertCount(5, $result['data']['breakdown']);
    }
}
