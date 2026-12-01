<?php
// src/Service/LoyaltyService.php

namespace App\Service;

use App\Entity\User;
use App\Entity\LoyaltyPoints;
use App\Entity\Sale;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

class LoyaltyService
{
    private float $pointsPerNaira = 1.0; // Configurable by Super Admin

    public function __construct(private EntityManagerInterface $em) {}

    public function setPointsPerNaira(float $rate): self
    {
        $this->pointsPerNaira = $rate;
        return $this;
    }

    public function getOrCreateLoyaltyAccount(User $customer): LoyaltyPoints
    {
        $repository = $this->em->getRepository(LoyaltyPoints::class);

        $loyalty = $repository->findOneBy(['customer' => $customer]);
        if ($loyalty !== null) {
            return $loyalty;
        }

        // Two concurrent first loads must not create two accounts: the insert is
        // keyed on the unique customer_id, so the loser of the race simply does
        // nothing instead of raising a constraint violation (which would close
        // the entity manager and poison the caller's transaction).
        $now = new \DateTime();
        $this->em->getConnection()->executeStatement(
            'INSERT INTO loyalty_points (customer_id, points_balance, total_points_earned, total_points_redeemed, tier, total_spend, created_at, updated_at)
             VALUES (?, 0, 0, 0, ?, 0, ?, ?) ON CONFLICT (customer_id) DO NOTHING',
            [$customer->getId(), 'bronze', $now, $now],
            [ParameterType::INTEGER, ParameterType::STRING, Types::DATETIME_MUTABLE, Types::DATETIME_MUTABLE],
        );

        $loyalty = $repository->findOneBy(['customer' => $customer]);
        if ($loyalty === null) {
            throw new \RuntimeException(sprintf('Loyalty account for customer %d could not be created.', $customer->getId()));
        }

        return $loyalty;
    }

    public function awardPoints(User $customer, float $amount): LoyaltyPoints
    {
        $loyalty = $this->getOrCreateLoyaltyAccount($customer);
        $pointsEarned = $amount * $this->pointsPerNaira;

        $loyalty->addPoints($pointsEarned);
        $loyalty->setTotalSpend($loyalty->getTotalSpend() + $amount);
        $loyalty->updateTier();

        $this->em->persist($loyalty);
        $this->em->flush();

        return $loyalty;
    }

    public function reverseSalePoints(Sale $sale): void
    {
        $customer = $sale->getCustomer();
        if ($customer === null) {
            return;
        }

        $loyalty = $this->getOrCreateLoyaltyAccount($customer);
        $points = Money::toFloat($sale->getTotalAmount()) * $this->pointsPerNaira;

        // The customer may already have spent these points on another sale: the
        // reversal must not push the wallet below zero.
        $loyalty->setPointsBalance(max(0.0, $loyalty->getPointsBalance() - $points));
        $loyalty->setTotalPointsEarned(max(0, $loyalty->getTotalPointsEarned() - $points));
        $loyalty->setTotalSpend(max(0, $loyalty->getTotalSpend() - Money::toFloat($sale->getTotalAmount())));
        $loyalty->updateTier();
        $loyalty->setUpdatedAt(new \DateTime());
        $this->em->persist($loyalty);
    }

    public function redeemPoints(User $customer, float $points): bool
    {
        $loyalty = $this->getOrCreateLoyaltyAccount($customer);
        
        if ($loyalty->redeemPoints($points)) {
            $this->em->persist($loyalty);
            $this->em->flush();
            return true;
        }

        return false;
    }

    public function getAccountPoints(User $customer): float
    {
        $loyalty = $this->getOrCreateLoyaltyAccount($customer);
        return $loyalty->getPointsBalance();
    }

    public function getCustomerTier(User $customer): string
    {
        $loyalty = $this->getOrCreateLoyaltyAccount($customer);
        return $loyalty->getTier();
    }

    public function applyTierDiscount(User $customer, float $amount): float
    {
        $loyalty = $this->getOrCreateLoyaltyAccount($customer);
        $discount = $amount * $loyalty->getTierDiscount();
        return round($discount, 2);
    }

    public function createPromotion(
        string $name,
        float $multiplier = 2.0,
        ?\DateTime $startDate = null,
        ?\DateTime $endDate = null
    ): array {
        return [
            'name' => $name,
            'multiplier' => $multiplier,
            'startDate' => $startDate ?? new \DateTime(),
            'endDate' => $endDate,
            'active' => true,
        ];
    }

    public function applyPromotion(User $customer, string $promotionName, float $promotionMultiplier, float $amount): LoyaltyPoints
    {
        $loyalty = $this->getOrCreateLoyaltyAccount($customer);
        $basePoints = $amount * $this->pointsPerNaira;
        $bonusPoints = $basePoints * ($promotionMultiplier - 1);

        $loyalty->addPoints($bonusPoints);
        $this->em->persist($loyalty);
        $this->em->flush();

        return $loyalty;
    }

    public function getTopCustomers(int $limit = 10): array
    {
        return $this->em->getRepository(LoyaltyPoints::class)
            ->createQueryBuilder('lp')
            ->orderBy('lp.totalSpend', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function getLoyaltyStats(): array
    {
        $stats = $this->em->getRepository(LoyaltyPoints::class)
            ->createQueryBuilder('lp')
            ->select('COUNT(lp.id) as total_customers')
            ->addSelect('SUM(lp.pointsBalance) as total_points_issued')
            ->addSelect('SUM(lp.totalSpend) as total_spend')
            ->getQuery()
            ->getOneOrNullResult();

        return $stats ?? [
            'total_customers' => 0,
            'total_points_issued' => 0,
            'total_spend' => 0,
        ];
    }
}
