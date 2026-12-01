<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\FuelStock;
use App\Entity\FuelStockMovement;
use App\Entity\Product;
use App\Entity\PosShift;
use App\Entity\Sale;
use App\Entity\SaleItem;
use App\Service\FuelStockService;
use App\Service\Money;
use App\Service\PosShiftService;
use PHPUnit\Framework\TestCase;

final class PosMoneyTest extends TestCase
{
    private function item(float $price, int $quantity): SaleItem
    {
        $product = new Product();
        $product->setName('Test');
        $product->setCategory('Lubricants');
        $product->setBarcode('T' . uniqid());
        $product->setUnitPrice($price);
        $product->setStockQuantity(100);
        $product->setReorderLevel(1);

        $item = new SaleItem();
        $item->setProduct($product);
        $item->setQuantity($quantity);
        $item->setUnitPrice($price);

        return $item->calculateSubtotal();
    }

    public function testSaleItemSubtotalIsExact(): void
    {
        self::assertSame('59.9700', $this->item(19.99, 3)->getSubtotal());
        self::assertSame('0.3000', $this->item(0.1, 3)->getSubtotal());
        self::assertSame('650.0000', $this->item(650.0, 1)->getSubtotal());
    }

    public function testSaleTotalsAreExactStrings(): void
    {
        $sale = new Sale();
        $sale->setTotalAmount('100.0050');
        $sale->setDiscountAmount('0.0050');

        self::assertSame('100.0050', $sale->getTotalAmount());
        self::assertSame('0.0050', $sale->getDiscountAmount());
        self::assertSame('100.0000', $sale->getNetAmount());
    }

    public function testFuelLinesAreDetectedAndMeasuredInLitres(): void
    {
        $fuel = new Product();
        $fuel->setName('PMS');
        $fuel->setCategory('Fuel');
        $fuel->setBarcode('PMS-L');
        $fuel->setUnitPrice(650);
        $fuel->setStockQuantity(0);
        $fuel->setReorderLevel(0);
        $fuel->setFuelType('pms');

        $item = new SaleItem();
        $item->setProduct($fuel);
        $item->setQuantity(40);

        self::assertTrue($item->isFuel());
        self::assertSame('40.0000', $item->getFuelLitres());
        // Fuel types are normalised to upper case.
        self::assertSame('PMS', $fuel->getFuelType());

        $sale = new Sale();
        $sale->addItem($item);
        self::assertTrue($sale->hasFuelItems());
    }

    public function testShiftReconciliationBalanced(): void
    {
        $result = PosShiftService::reconcile('100.00', '250.50', '350.50');

        self::assertSame('350.5000', $result['expected']);
        self::assertSame('0.0000', $result['variance']);
    }

    public function testShiftReconciliationShortAndOver(): void
    {
        $short = PosShiftService::reconcile('100', '250', '340');
        self::assertSame('350.0000', $short['expected']);
        self::assertSame('-10.0000', $short['variance']);

        $over = PosShiftService::reconcile('0', '99.99', '100.00');
        self::assertSame('99.9900', $over['expected']);
        self::assertSame('0.0100', $over['variance']);
    }

    public function testShiftExpectedCashUsesOpeningFloatPlusCashSales(): void
    {
        $shift = new PosShift();
        $shift->setOpeningFloat('150.25');
        $shift->setCashSales('849.75');
        $shift->setVariance('-5.0000');

        self::assertSame('1000.0000', $shift->computeExpectedCash());
        self::assertTrue($shift->isShort());
    }

    public function testShiftMoneySettersNormalise(): void
    {
        $shift = new PosShift();
        $shift->setOpeningFloat(0.1);
        $shift->setOpeningFloat(Money::add($shift->getOpeningFloat(), '0.2'));

        self::assertSame('0.3000', $shift->getOpeningFloat());
        self::assertNull($shift->getCountedCash());
        self::assertFalse($shift->isShort());
    }

    public function testFuelStockDebitAndCredit(): void
    {
        $stock = new FuelStock('PMS');
        $stock->setLitersOnHand('1000.0000');

        $stock->debit('250.5');
        self::assertSame('749.5000', $stock->getLitersOnHand());

        $stock->credit('250.5');
        self::assertSame('1000.0000', $stock->getLitersOnHand());
    }

    public function testFuelStockRejectsOverdraftWithoutChangingBalance(): void
    {
        $stock = new FuelStock('AGO');
        $stock->setLitersOnHand('10.0000');

        try {
            $stock->debit('10.0001');
            self::fail('Expected insufficient stock to be rejected.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('Insufficient AGO stock', $e->getMessage());
        }

        self::assertSame('10.0000', $stock->getLitersOnHand());
    }

    public function testFuelStockRejectsNonPositiveMovements(): void
    {
        $stock = new FuelStock('DPK');
        $stock->setLitersOnHand('10.0000');

        $this->expectException(\InvalidArgumentException::class);
        $stock->debit('0');
    }

    public function testFuelStockCannotBeSetNegative(): void
    {
        $stock = new FuelStock('LPG');

        $this->expectException(\DomainException::class);
        $stock->setLitersOnHand('-1');
    }

    public function testTankDipVarianceIsPhysicalStockMinusLedgerStock(): void
    {
        $dip = new FuelStockMovement();
        $dip->setType(FuelStockMovement::TYPE_DIP);
        $dip->setLiters('985.25');
        $dip->setBalanceAfter('1000');

        self::assertSame('-14.7500', $dip->getReconciliationVariance());
    }

    public function testDipReconciliationMeasuresBothDirections(): void
    {
        $short = FuelStockService::reconcileDip('1000', '985.25');
        self::assertSame('1000.0000', $short['expected']);
        self::assertSame('985.2500', $short['physical']);
        self::assertSame('-14.7500', $short['variance']);

        $gain = FuelStockService::reconcileDip('1000.0000', '1000.25');
        self::assertSame('0.2500', $gain['variance']);

        $exact = FuelStockService::reconcileDip('19480', '19480');
        self::assertSame('0.0000', $exact['variance']);
    }

    public function testDipReconciliationRejectsNegativeReadings(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        FuelStockService::reconcileDip('1000', '-1');
    }

    public function testDipToleranceUsesTheWiderOfLitresAndPercent(): void
    {
        // 0.5 % of 19,500 L is wider than 20 L, so the percentage governs.
        self::assertSame('97.5000', FuelStockService::toleranceBand('19500', '20', '0.50'));

        // A small tank is governed by its litres figure instead.
        self::assertSame('20.0000', FuelStockService::toleranceBand('800', '20', '0.50'));

        // Without any tolerance every variance needs confirming.
        self::assertSame('0.0000', FuelStockService::toleranceBand('19500', 0, 0));
    }

    public function testDipReviewFlagsAVarianceBeyondTolerance(): void
    {
        // A dropped digit: 19,500 read as 1,950 must never reach the ledger silently.
        $typo = FuelStockService::reviewDip('19500', '1950', '20', '0.50');
        self::assertSame('-17550.0000', $typo['variance']);
        self::assertSame('97.5000', $typo['allowedLiters']);
        self::assertFalse($typo['withinTolerance']);

        // Ordinary gauge drift stays inside the band.
        self::assertTrue(FuelStockService::reviewDip('19500', '19450', '20', '0.50')['withinTolerance']);

        // Gains are judged on magnitude, not sign.
        self::assertFalse(FuelStockService::reviewDip('1000', '1100', '20', '0.50')['withinTolerance']);

        self::assertTrue(FuelStockService::reviewDip('19480', '19480', 0, 0)['withinTolerance']);
    }

    public function testStoredDipVarianceWinsOverTheDerivedOne(): void
    {
        // A dip reconciled against a ledger that was already corrected would
        // derive a meaningless variance from the two readings alone.
        $dip = new FuelStockMovement();
        $dip->setType(FuelStockMovement::TYPE_DIP);
        $dip->setLiters('990');
        $dip->setBalanceAfter('990');
        $dip->setVariance('-10');

        self::assertSame('-10.0000', $dip->getVariance());
        self::assertSame('-10.0000', $dip->getReconciliationVariance());

        $other = new FuelStockMovement();
        $other->setType(FuelStockMovement::TYPE_SALE);
        $other->setVariance('-10');
        self::assertNull($other->getReconciliationVariance());
    }
}
