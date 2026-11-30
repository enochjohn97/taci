<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\PosShift;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class PosShiftRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PosShift::class);
    }

    public function findOpenForUser(User $user): ?PosShift
    {
        return $this->createQueryBuilder('s')
            ->where('s.openedBy = :user')
            ->andWhere('s.status = :open')
            ->setParameter('user', $user)
            ->setParameter('open', PosShift::STATUS_OPEN)
            ->orderBy('s.openedAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findLatestClosedForUser(User $user, int $limit = 5): array
    {
        return $this->createQueryBuilder('s')
            ->where('s.openedBy = :user')
            ->andWhere('s.status = :closed')
            ->setParameter('user', $user)
            ->setParameter('closed', PosShift::STATUS_CLOSED)
            ->orderBy('s.closedAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
