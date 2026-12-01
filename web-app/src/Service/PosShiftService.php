<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\PosShift;
use App\Entity\Sale;
use App\Entity\User;
use App\Repository\PosShiftRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Till session lifecycle and cash reconciliation.
 */
class PosShiftService
{
    public function __construct(
        private EntityManagerInterface $em,
        private PosShiftRepository $shifts,
        private FuelStockService $fuelStock,
    ) {
    }

    public function activeFor(User $cashier): ?PosShift
    {
        return $this->shifts->findOpenForUser($cashier);
    }

    /** A sale may only be taken while the cashier has an open session. */
    public function requireOpenShift(User $cashier): PosShift
    {
        $shift = $this->activeFor($cashier);

        if (!$shift) {
            throw new \DomainException('No open till session. Open a shift before taking a sale.');
        }

        return $shift;
    }

    public function open(User $cashier, mixed $openingFloat = 0, ?string $notes = null): PosShift
    {
        if ($this->activeFor($cashier) !== null) {
            throw new \DomainException('A till session is already open for this user. Close it first.');
        }

        $float = Money::normalise($openingFloat);
        if (Money::isNegative($float)) {
            throw new \DomainException('Opening float cannot be negative.');
        }

        $shift = new PosShift();
        $shift->setOpenedBy($cashier);
        $shift->setOpeningFloat($float);
        $shift->setNotes($notes);

        $this->em->persist($shift);
        $this->em->flush();

        return $shift;
    }

    /**
     * Aggregate the open session's completed sales exactly.
     *
     * @return array{cashSales: string, cashlessSales: string, totalSales: string, transactionCount: int, byMethod: array<string, string>}
     */
    public function summary(PosShift $shift): array
    {
        /** @var Sale[] $sales */
        $sales = $this->em->getRepository(Sale::class)
            ->createQueryBuilder('s')
            ->where('s.shift = :shift')
            ->andWhere('s.status = :status')
            ->setParameter('shift', $shift)
            ->setParameter('status', 'completed')
            ->getQuery()
            ->getResult();

        $cash = '0.0000';
        $cashless = '0.0000';
        $total = '0.0000';
        $byMethod = [];

        foreach ($sales as $sale) {
            $amount = $sale->getTotalAmount();
            $method = $sale->getPaymentMethod();

            $total = Money::add($total, $amount);
            $byMethod[$method] = Money::add($byMethod[$method] ?? '0.0000', $amount);

            if ($method === 'cash') {
                $cash = Money::add($cash, $amount);
            } else {
                $cashless = Money::add($cashless, $amount);
            }
        }

        ksort($byMethod);

        return [
            'cashSales' => $cash,
            'cashlessSales' => $cashless,
            'totalSales' => $total,
            'transactionCount' => count($sales),
            'byMethod' => $byMethod,
        ];
    }

    public function close(PosShift $shift, User $closedBy, mixed $countedCash, ?string $notes = null): PosShift
    {
        if (!$shift->isOpen()) {
            throw new \DomainException('This till session is already closed.');
        }

        $summary = $this->summary($shift);
        $counted = Money::normalise($countedCash);

        if (Money::isNegative($counted)) {
            throw new \DomainException('Counted cash cannot be negative.');
        }

        $reconciled = self::reconcile($shift->getOpeningFloat(), $summary['cashSales'], $counted);

        $shift->setCashSales($summary['cashSales']);
        $shift->setCashlessSales($summary['cashlessSales']);
        $shift->setTotalSales($summary['totalSales']);
        $shift->setTransactionCount($summary['transactionCount']);
        $shift->setCountedCash($counted);
        $shift->setExpectedCash($reconciled['expected']);
        $shift->setVariance($reconciled['variance']);
        $shift->setStatus(PosShift::STATUS_CLOSED);
        $shift->setClosedAt(new \DateTime());
        $shift->setClosedBy($closedBy);

        if ($notes !== null && trim($notes) !== '') {
            $shift->setNotes(trim($notes));
        }

        $this->em->flush();

        return $shift;
    }

    /**
     * Expected drawer cash = opening float + cash sales.
     * Variance = counted - expected (negative means short).
     *
     * @return array{expected: string, variance: string}
     */
    public static function reconcile(mixed $openingFloat, mixed $cashSales, mixed $countedCash): array
    {
        $expected = Money::add($openingFloat, $cashSales);

        return [
            'expected' => $expected,
            'variance' => Money::sub($countedCash, $expected),
        ];
    }

    /** @return array<string, mixed> */
    public function toArray(PosShift $shift, bool $withSummary = true): array
    {
        $payload = [
            'id' => $shift->getId(),
            'status' => $shift->getStatus(),
            'openedAt' => $shift->getOpenedAt()->format(\DateTimeInterface::ATOM),
            'openedBy' => $shift->getOpenedBy()->getUserIdentifier(),
            'openingFloat' => $shift->getOpeningFloat(),
            'cashSales' => $shift->getCashSales(),
            'cashlessSales' => $shift->getCashlessSales(),
            'totalSales' => $shift->getTotalSales(),
            'transactionCount' => $shift->getTransactionCount(),
            'countedCash' => $shift->getCountedCash(),
            'expectedCash' => $shift->getExpectedCash(),
            'variance' => $shift->getVariance(),
            'closedAt' => $shift->getClosedAt()?->format(\DateTimeInterface::ATOM),
            'notes' => $shift->getNotes(),
        ];

        if ($withSummary && $shift->isOpen()) {
            $payload['live'] = $this->summary($shift);
        }

        // A closed session keeps its dips; an open one may already hold readings
        // that were measured outside tolerance and are waiting for confirmation.
        $payload['tankReadings'] = $this->fuelStock->readingsForShift($shift);

        return $payload;
    }
}
