<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\FuelStock;
use App\Entity\FuelStockMovement;
use App\Entity\PosShift;
use App\Entity\Sale;
use App\Entity\SaleItem;
use App\Entity\User;
use App\Repository\FuelStockRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Keeps fuel stock and sales consistent: every fuel line debits the ledger and
 * writes a movement row inside the caller's database transaction, and reversals
 * credit the same litres back.
 */
class FuelStockService
{
    public function __construct(
        private EntityManagerInterface $em,
        private FuelStockRepository $stocks,
    ) {
    }

    /**
     * Deduct every fuel line of a sale. Must be called inside the sale's
     * transaction: any DomainException rolls the sale back with it.
     *
     * @return FuelStockMovement[]
     */
    public function deductForSale(Sale $sale, User $actor): array
    {
        $movements = [];

        foreach ($sale->getItems() as $item) {
            if (!$item instanceof SaleItem || !$item->isFuel()) {
                continue;
            }

            $stock = $this->stockFor($item->getProduct()->getFuelType());
            $liters = $item->getFuelLitres();

            $stock->debit($liters);

            $movement = $this->recordMovement($stock, $sale, FuelStockMovement::TYPE_SALE, $liters, $actor);
            $this->em->persist($stock);
            $this->em->persist($movement);

            $movements[] = $movement;
        }

        return $movements;
    }

    /**
     * Credit fuel back when a sale is voided or refunded.
     *
     * @return FuelStockMovement[]
     */
    public function restoreForSale(
        Sale $sale,
        User $actor,
        string $movementType = FuelStockMovement::TYPE_VOID,
    ): array
    {
        $movements = [];

        foreach ($sale->getItems() as $item) {
            if (!$item instanceof SaleItem || !$item->isFuel()) {
                continue;
            }

            $stock = $this->stockFor($item->getProduct()->getFuelType());
            $liters = $item->getFuelLitres();

            $stock->credit($liters);

            $movement = $this->recordMovement($stock, $sale, $movementType, $liters, $actor);
            $this->em->persist($stock);
            $this->em->persist($movement);

            $movements[] = $movement;
        }

        return $movements;
    }

    /**
     * Record a physical tank dip measured against the fuel ledger and reconcile
     * the tank to that reading.
     *
     * The dip row keeps the measurement (litres read, what the ledger expected,
     * and the variance between them). The variance is then posted as its own
     * adjustment movement and the tank balance is set to the measured litres, so
     * every row's balance_after stays a true running balance and the next shift
     * starts from what is actually in the tank instead of theory.
     */
    public function recordDip(string $fuelType, mixed $liters, PosShift $shift, User $actor, bool $confirmVariance = false): FuelStockMovement
    {
        $stock = $this->stockFor($fuelType);
        $review = self::reviewDip(
            $stock->getLitersOnHand(),
            $liters,
            $stock->getDipToleranceLiters(),
            $stock->getDipTolerancePercent(),
        );

        $movement = new FuelStockMovement();
        $movement->setFuelStock($stock);
        $movement->setType(FuelStockMovement::TYPE_DIP);
        $movement->setLiters($review['physical']);
        $movement->setBalanceAfter($review['expected']);
        $movement->setVariance($review['variance']);
        $movement->setShift($shift);
        $movement->setPerformedBy($actor);
        $movement->setReference(sprintf('DIP#%s#%s', $shift->getId(), $stock->getFuelType()));
        $this->em->persist($movement);

        // A reading far outside the tank's tolerance is the classic mistyped
        // digit. Keep the measurement, but leave the ledger alone until someone
        // explicitly confirms that the tank really holds that much.
        if (!$review['withinTolerance'] && !$confirmVariance) {
            $movement->setPendingConfirmation(true);

            return $movement;
        }

        $stock->setLitersOnHand($review['physical']);
        $this->em->persist($stock);

        if (!Money::isZero($review['variance'])) {
            // Direction comes from balance_after; litres stay a positive magnitude.
            $magnitude = Money::isNegative($review['variance'])
                ? Money::sub('0', $review['variance'])
                : $review['variance'];

            $adjustment = new FuelStockMovement();
            $adjustment->setFuelStock($stock);
            $adjustment->setType(FuelStockMovement::TYPE_ADJUSTMENT);
            $adjustment->setLiters($magnitude);
            $adjustment->setBalanceAfter($review['physical']);
            $adjustment->setShift($shift);
            $adjustment->setPerformedBy($actor);
            $adjustment->setReference(sprintf('DIP#%s#%s', $shift->getId(), $stock->getFuelType()));
            $this->em->persist($adjustment);
        }

        return $movement;
    }

    /**
     * Drop dips still awaiting confirmation for a session, so a retried close
     * replaces the previous pending reading instead of stacking another one.
     */
    public function clearPendingDips(PosShift $shift): void
    {
        $pending = $this->em->getRepository(FuelStockMovement::class)->findBy([
            'shift' => $shift,
            'type' => FuelStockMovement::TYPE_DIP,
            'pendingConfirmation' => true,
        ]);

        foreach ($pending as $movement) {
            $this->em->remove($movement);
        }
    }

    /**
     * Measure a dip against the ledger and decide whether its variance sits
     * inside the tank's tolerance: the larger of the allowed litres and the
     * allowed percentage of the expected balance.
     *
     * @return array{expected: string, physical: string, variance: string, allowedLiters: string, withinTolerance: bool}
     */
    public static function reviewDip(
        mixed $ledgerLiters,
        mixed $physicalLiters,
        mixed $toleranceLiters = 0,
        mixed $tolerancePercent = 0,
    ): array {
        $reconciled = self::reconcileDip($ledgerLiters, $physicalLiters);
        $allowed = self::toleranceBand($reconciled['expected'], $toleranceLiters, $tolerancePercent);
        $magnitude = Money::isNegative($reconciled['variance'])
            ? Money::sub('0', $reconciled['variance'])
            : $reconciled['variance'];

        return $reconciled + [
            'allowedLiters' => $allowed,
            'withinTolerance' => Money::compare($magnitude, $allowed) <= 0,
        ];
    }

    /** Allowed dip variance in litres for an expected balance. */
    public static function toleranceBand(mixed $expectedLiters, mixed $toleranceLiters = 0, mixed $tolerancePercent = 0): string
    {
        $litres = Money::normalise($toleranceLiters, Money::VOLUME_SCALE);
        $percent = Money::normalise($tolerancePercent, 2);

        if (Money::isNegative($litres)) {
            $litres = '0.0000';
        }
        if (Money::isNegative($percent)) {
            $percent = '0.00';
        }

        $fromPercent = Money::mul($expectedLiters, Money::divide($percent, 100));

        return Money::compare($litres, $fromPercent) >= 0 ? $litres : $fromPercent;
    }

    /**
     * Physical reading against the ledger: variance = physical - expected.
     * Negative means the tank is short of what the books claim.
     *
     * @return array{expected: string, physical: string, variance: string}
     */
    public static function reconcileDip(mixed $ledgerLiters, mixed $physicalLiters): array
    {
        $expected = Money::normalise($ledgerLiters, Money::VOLUME_SCALE);
        $physical = Money::normalise($physicalLiters, Money::VOLUME_SCALE);

        if (Money::isNegative($expected) || Money::isNegative($physical)) {
            throw new \InvalidArgumentException('Tank dip readings cannot be negative.');
        }

        return [
            'expected' => $expected,
            'physical' => $physical,
            'variance' => Money::sub($physical, $expected),
        ];
    }

    /**
     * The dip readings taken during a till session, per tank.
     *
     * @return array<int, array{fuelType: string, expectedLiters: string, physicalLiters: string, variance: string, pending: bool, recordedAt: string, recordedBy: string}>
     */
    public function readingsForShift(PosShift $shift): array
    {
        $movements = $this->em->getRepository(FuelStockMovement::class)->findBy(
            ['shift' => $shift, 'type' => FuelStockMovement::TYPE_DIP],
            ['id' => 'ASC'],
        );

        $readings = [];
        foreach ($movements as $movement) {
            $readings[] = [
                'fuelType' => $movement->getFuelStock()->getFuelType(),
                'expectedLiters' => $movement->getBalanceAfter(),
                'physicalLiters' => $movement->getLiters(),
                'variance' => $movement->getReconciliationVariance() ?? '0.0000',
                'pending' => $movement->isPendingConfirmation(),
                'recordedAt' => $movement->getCreatedAt()->format(\DateTimeInterface::ATOM),
                'recordedBy' => $movement->getPerformedBy()->getUserIdentifier(),
            ];
        }

        return $readings;
    }

    /**
     * Credit fuel received into the station (a logged fuel entry).
     */
    public function recordReceipt(string $fuelType, mixed $liters, User $actor, string $reference): FuelStockMovement
    {
        $stock = $this->stockFor($fuelType);
        $stock->credit($liters);

        $movement = new FuelStockMovement();
        $movement->setFuelStock($stock);
        $movement->setSale(null);
        $movement->setType(FuelStockMovement::TYPE_RECEIPT);
        $movement->setLiters($liters);
        $movement->setBalanceAfter($stock->getLitersOnHand());
        $movement->setPerformedBy($actor);
        $movement->setReference($reference);

        $this->em->persist($stock);
        $this->em->persist($movement);

        return $movement;
    }

    public function stockFor(?string $fuelType): FuelStock
    {
        if ($fuelType === null || trim($fuelType) === '') {
            throw new \InvalidArgumentException('A fuel sale line must reference a fuel type.');
        }

        $stock = $this->stocks->findForUpdate($fuelType);

        if ($stock === null) {
            // First movement for this fuel type: start from zero so the debit
            // fails loudly rather than silently allowing untracked stock.
            $stock = new FuelStock($fuelType);
            $this->em->persist($stock);
        }

        return $stock;
    }

    private function recordMovement(
        FuelStock $stock,
        Sale $sale,
        string $type,
        string $liters,
        User $actor,
    ): FuelStockMovement {
        $movement = new FuelStockMovement();
        $movement->setFuelStock($stock);
        $movement->setSale($sale);
        $movement->setType($type);
        $movement->setLiters($liters);
        $movement->setBalanceAfter($stock->getLitersOnHand());
        $movement->setPerformedBy($actor);
        $movement->setReference(sprintf('%s#%s', strtoupper($type), $sale->getId() ?? 'new'));

        return $movement;
    }
}
