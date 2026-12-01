<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Sale;
use App\Entity\User;
use App\Repository\PosShiftRepository;
use App\Service\Money;
use App\Service\PosShiftService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Station-wide review of closed till sessions: every cashier, not just the
 * signed-in one, with each session's cash variance and the tank dips taken
 * while it was open.
 *
 * Kept outside /reports because that path is limited to sub-admins and above in
 * security.yaml, and a manager has to be able to run this review.
 */
#[Route('/till-sessions')]
#[IsGranted('ROLE_MANAGER')]
class TillSessionReportController extends AbstractController
{
    public function __construct(
        private EntityManagerInterface $em,
        private PosShiftService $posShiftService,
        private PosShiftRepository $shifts,
    ) {
    }

    #[Route('', name: 'app_till_sessions_report', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $from = self::dayBoundary($request->query->get('from'), false) ?? new \DateTime('-30 days 00:00:00');
        $to = self::dayBoundary($request->query->get('to'), true) ?? new \DateTime('today 23:59:59');

        if ($from > $to) {
            [$from, $to] = [$to, $from];
            $from->setTime(0, 0, 0);
            $to->setTime(23, 59, 59);
        }

        // all() rather than get(): a crafted cashier[]=… must be ignored, not 400.
        $cashierParam = $request->query->all()['cashier'] ?? null;
        $cashierId = is_scalar($cashierParam) && ctype_digit((string) $cashierParam) ? (int) $cashierParam : null;
        $cashier = $cashierId !== null ? $this->em->getRepository(User::class)->find($cashierId) : null;

        $sessions = [];
        $totals = [
            'sessions' => 0,
            'variance' => '0.0000',
            'short' => 0,
            'over' => 0,
            'balanced' => 0,
            'readings' => 0,
            'pending' => 0,
        ];

        foreach ($this->shifts->findClosed($from, $to, $cashier) as $shift) {
            $session = $this->posShiftService->toArray($shift, false);
            $variance = $session['variance'] ?? null;

            $state = 'balanced';
            if ($variance !== null && Money::isNegative($variance)) {
                $state = 'short';
            } elseif ($variance !== null && !Money::isZero($variance)) {
                $state = 'over';
            }

            $totals['sessions']++;
            $totals[$state]++;
            $totals['variance'] = Money::add($totals['variance'], $variance ?? '0');
            $totals['readings'] += count($session['tankReadings']);

            foreach ($session['tankReadings'] as $reading) {
                if ($reading['pending']) {
                    $totals['pending']++;
                }
            }

            $session['varianceState'] = $state;
            $sessions[] = $session;
        }

        // Sales taken outside any till session never reach a drawer count; they
        // are listed here so their cash can still be accounted for.
        $unassignedRows = [];
        $unassignedTotals = ['cash' => '0.0000', 'cashless' => '0.0000', 'total' => '0.0000'];

        foreach ($this->em->getRepository(Sale::class)->findUnassignedCompleted($from, $to, $cashier) as $sale) {
            $amount = $sale->getTotalAmount();
            $isCash = $sale->getPaymentMethod() === 'cash';

            $unassignedTotals['total'] = Money::add($unassignedTotals['total'], $amount);
            $bucket = $isCash ? 'cash' : 'cashless';
            $unassignedTotals[$bucket] = Money::add($unassignedTotals[$bucket], $amount);

            $unassignedRows[] = [
                'id' => $sale->getId(),
                'cashier' => $sale->getCashier()->getUsername(),
                'createdAt' => $sale->getCreatedAt()->format(\DateTimeInterface::ATOM),
                'paymentMethod' => $sale->getPaymentMethod(),
                'total' => $amount,
                'cash' => $isCash,
            ];
        }

        return $this->render('reports/till_sessions.html.twig', [
            'sessions' => $sessions,
            'totals' => $totals,
            'unassigned_sales' => $unassignedRows,
            'unassigned_totals' => $unassignedTotals,
            'cashiers' => $this->shifts->findCashiersWithClosedShifts(),
            'cashier_id' => $cashierId,
            'from' => $from,
            'to' => $to,
        ]);
    }

    /**
     * Query date to a day boundary; a non-string or unparseable value falls back
     * to the caller's default.
     */
    private static function dayBoundary(mixed $value, bool $endOfDay): ?\DateTime
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            $date = new \DateTime(trim($value));
        } catch (\Exception) {
            return null;
        }

        $endOfDay ? $date->setTime(23, 59, 59) : $date->setTime(0, 0, 0);

        return $date;
    }
}
