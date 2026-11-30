<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\FuelStock;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\Persistence\ManagerRegistry;

class FuelStockRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, FuelStock::class);
    }

    /**
     * Row-lock the stock line so two concurrent sales cannot both pass the
     * balance check and drive the tank negative.
     */
    public function findForUpdate(string $fuelType): ?FuelStock
    {
        $query = $this->createQueryBuilder('f')
            ->where('f.fuelType = :type')
            ->setParameter('type', strtoupper(trim($fuelType)))
            ->getQuery();

        // SQLite (local dev) has no row-level locks, so the SELECT ... FOR UPDATE
        // hint is only applied on platforms that support it (PostgreSQL).
        if (!$this->getEntityManager()->getConnection()->getDatabasePlatform() instanceof SqlitePlatform) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }

        return $query->getOneOrNullResult();
    }

    public function findByFuelType(string $fuelType): ?FuelStock
    {
        return $this->findOneBy(['fuelType' => strtoupper(trim($fuelType))]);
    }
}
