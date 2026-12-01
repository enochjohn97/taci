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

    /**
     * The one place closed sessions are queried. Every caller narrows this same
     * query: a close-date window, a single cashier, and/or the latest few.
     * Newest first.
     *
     * @param \DateTimeInterface|null $from   earliest close (inclusive), null for no lower bound
     * @param \DateTimeInterface|null $to     latest close (inclusive), null for no upper bound
     * @param User|null               $cashier only sessions opened by this cashier
     * @param int|null                $limit   cap on the number of rows, null for all
     *
     * @return PosShift[]
     */
    public function findClosed(
        ?\DateTimeInterface $from = null,
        ?\DateTimeInterface $to = null,
        ?User $cashier = null,
        ?int $limit = null,
    ): array {
        $qb = $this->createQueryBuilder('s')
            ->where('s.status = :closed')
            ->setParameter('closed', PosShift::STATUS_CLOSED)
            ->orderBy('s.closedAt', 'DESC');

        if ($from !== null) {
            $qb->andWhere('s.closedAt >= :from')->setParameter('from', $from);
        }

        if ($to !== null) {
            $qb->andWhere('s.closedAt <= :to')->setParameter('to', $to);
        }

        if ($cashier !== null) {
            $qb->andWhere('s.openedBy = :cashier')->setParameter('cashier', $cashier);
        }

        if ($limit !== null) {
            $qb->setMaxResults($limit);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Cashiers who have closed at least one session, for the report filter.
     *
     * @return User[]
     */
    public function findCashiersWithClosedShifts(): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('DISTINCT u')
            ->from(User::class, 'u')
            ->join(PosShift::class, 's', 'WITH', 's.openedBy = u')
            ->where('s.status = :closed')
            ->setParameter('closed', PosShift::STATUS_CLOSED)
            ->orderBy('u.username', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
