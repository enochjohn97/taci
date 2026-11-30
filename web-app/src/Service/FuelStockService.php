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

    public function recordDip(string $fuelType, mixed $liters, PosShift $shift, User $actor): FuelStockMovement
    {
        $measured = Money::normalise($liters, Money::VOLUME_SCALE);
        if (Money::isNegative($measured)) {
            throw new \InvalidArgumentException('A tank dip cannot be negative.');
        }

        $stock = $this->stockFor($fuelType);
        $movement = new FuelStockMovement();
        $movement->setFuelStock($stock);
        $movement->setType(FuelStockMovement::TYPE_DIP);
        $movement->setLiters($measured);
        $movement->setBalanceAfter($stock->getLitersOnHand());
        $movement->setShift($shift);
        $movement->setPerformedBy($actor);
        $movement->setReference(sprintf('DIP#%s#%s', $shift->getId(), $stock->getFuelType()));
        $this->em->persist($movement);

        return $movement;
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
