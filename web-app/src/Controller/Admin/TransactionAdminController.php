<?php
// src/Controller/Admin/TransactionAdminController.php

namespace App\Controller\Admin;

use App\Entity\Payment;
use App\Entity\Sale;
use App\Entity\TransferLog;
use App\Service\Money;
use App\Service\NotificationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/transactions')]
#[IsGranted('ROLE_SUB_ADMIN')]
class TransactionAdminController extends AbstractController
{
    public function __construct(
        private EntityManagerInterface $em,
        private NotificationService $notificationService,
    ) {}

    #[Route('', name: 'admin_transactions')]
    public function index(Request $request): Response
    {
        $qb = $this->em->getRepository(Sale::class)->createQueryBuilder('s')
            ->orderBy('s.createdAt','DESC');
        $sales = $qb->getQuery()->getResult();
        return $this->render('admin/transactions/index.html.twig', ['sales'=>$sales]);
    }

    #[Route('/{id}/approve', name: 'admin_transaction_approve', methods: ['POST'])]
    public function approve(Sale $sale, Request $request): Response
    {
        $token = $request->request->get('_token');
        if (!$this->isCsrfTokenValid('approve' . $sale->getId(), $token)) {
            $this->addFlash('error', 'Invalid CSRF token');
            return $this->redirectToRoute('admin_transactions');
        }

        $previous = json_encode(['status'=>$sale->getStatus(),'total'=>$sale->getTotalAmount()]);
        $sale->setStatus('approved');
        $this->em->persist($sale);

        $log = new TransferLog();
        $log->setSale($sale);
        $log->setAction('approve');
        $log->setPerformedBy($this->getUser());
        $log->setPreviousValues($previous);
        $log->setNewValues(json_encode(['status'=>'approved']));
        $this->em->persist($log);

        $this->em->flush();

        // notify cashier via NotificationService
        if ($sale->getCashier()) {
            $this->notificationService->sendNotification(
                $sale->getCashier(),
                'transaction_approved',
                'Your transaction #' . $sale->getId() . ' was approved',
                '/pos/receipt/' . $sale->getId()
            );
        }

        return $this->redirectToRoute('admin_transactions');
    }

    #[Route('/{id}/decline', name: 'admin_transaction_decline', methods: ['POST'])]
    public function decline(Sale $sale, Request $request): Response
    {
        $token = $request->request->get('_token');
        if (!$this->isCsrfTokenValid('decline' . $sale->getId(), $token)) {
            $this->addFlash('error', 'Invalid CSRF token');
            return $this->redirectToRoute('admin_transactions');
        }

        $reason = $request->request->get('reason');
        $previous = json_encode(['status'=>$sale->getStatus(),'total'=>$sale->getTotalAmount()]);
        $sale->setStatus('declined');
        $this->em->persist($sale);

        $log = new TransferLog();
        $log->setSale($sale);
        $log->setAction('decline');
        $log->setPerformedBy($this->getUser());
        $log->setPreviousValues($previous);
        $log->setNewValues(json_encode(['status'=>'declined','reason'=>$reason]));
        $this->em->persist($log);

        $this->em->flush();

        if ($sale->getCashier()) {
            $this->notificationService->sendNotification(
                $sale->getCashier(),
                'transaction_declined',
                'Your transaction #' . $sale->getId() . ' was declined',
                '/pos/receipt/' . $sale->getId()
            );
        }

        return $this->redirectToRoute('admin_transactions');
    }

    #[Route('/{id}/edit', name: 'admin_transaction_edit', methods: ['GET','POST'])]
    #[IsGranted('ROLE_SUPER_ADMIN')]
    public function edit(Sale $sale, Request $request): Response
    {
        if ($request->isMethod('POST')) {
            $token = $request->request->get('_token');
            if (!$this->isCsrfTokenValid('edit_transaction' . $sale->getId(), $token)) {
                $this->addFlash('error', 'Invalid CSRF token');
                return $this->redirectToRoute('admin_transactions');
            }

            $newAmount = $request->request->get('amount');
            try {
                if (!is_scalar($newAmount) || trim((string) $newAmount) === '') {
                    throw new \InvalidArgumentException('Amount is required.');
                }
                $amount = Money::normalise($newAmount);
            } catch (\InvalidArgumentException) {
                $this->addFlash('error', 'Enter a valid transaction amount.');
                return $this->render('admin/transactions/edit.html.twig', ['sale' => $sale]);
            }

            if (Money::isNegative($amount)) {
                $this->addFlash('error', 'Transaction amount cannot be negative.');
                return $this->render('admin/transactions/edit.html.twig', ['sale' => $sale]);
            }

            $previousTotal = $sale->getTotalAmount();
            $payments = $this->em->getRepository(Payment::class)->findBy(['sale' => $sale], ['id' => 'ASC']);
            $paymentsBefore = $this->paymentSnapshot($payments);

            $sale->setTotalAmount($amount);
            $this->em->persist($sale);

            // The money side has to follow the corrected total, otherwise the sale
            // no longer reconciles with what was actually paid.
            $this->realignPayments($payments, $amount, $previousTotal);

            $log = new TransferLog();
            $log->setSale($sale);
            $log->setAction('correction');
            $log->setPerformedBy($this->getUser());
            $log->setPreviousValues(json_encode([
                'status' => $sale->getStatus(),
                'total' => $previousTotal,
                'payments' => $paymentsBefore,
            ]));
            $log->setNewValues(json_encode([
                'status' => $sale->getStatus(),
                'total' => $sale->getTotalAmount(),
                'payments' => $this->paymentSnapshot($payments),
            ]));
            $this->em->persist($log);

            $this->em->flush();

            if ($sale->getCashier()) {
                $this->notificationService->sendNotification(
                    $sale->getCashier(),
                    'transaction_corrected',
                    'Your transaction #' . $sale->getId() . ' was updated by admin',
                    '/pos/receipt/' . $sale->getId()
                );
            }

            return $this->redirectToRoute('admin_transactions');
        }

        return $this->render('admin/transactions/edit.html.twig', ['sale'=>$sale]);
    }

    /** @param Payment[] $payments */
    private function realignPayments(array $payments, string $newTotal, string $previousTotal): void
    {
        // Refunded or cancelled rows record money that was given back, so their
        // amount stays historical; every live row takes its share of the new total.
        $live = array_values(array_filter(
            $payments,
            static fn (Payment $payment): bool => !in_array($payment->getStatus(), ['refunded', 'cancelled'], true),
        ));

        if ($live === []) {
            return;
        }

        if (count($live) === 1) {
            $live[0]->setAmount(Money::toFloat($newTotal));

            return;
        }

        // Split sale: keep each payment's proportion of the old total and give the
        // rounding remainder to the last row, so the amounts add up exactly.
        $scale = Money::isZero($previousTotal) ? null : Money::divide($newTotal, $previousTotal);
        $allocated = '0.0000';
        $last = count($live) - 1;

        foreach ($live as $index => $payment) {
            $share = $index === $last
                ? Money::sub($newTotal, $allocated)
                : ($scale === null ? '0.0000' : Money::mul((string) $payment->getAmount(), $scale));

            if (Money::isNegative($share)) {
                $share = '0.0000';
            }

            $payment->setAmount(Money::toFloat($share));

            if ($index !== $last) {
                $allocated = Money::add($allocated, $share);
            }
        }
    }

    /**
     * @param Payment[] $payments
     * @return array<int, array{id: ?int, status: string, amount: float}>
     */
    private function paymentSnapshot(array $payments): array
    {
        return array_map(static fn (Payment $payment): array => [
            'id' => $payment->getId(),
            'status' => $payment->getStatus(),
            'amount' => $payment->getAmount(),
        ], $payments);
    }
}
