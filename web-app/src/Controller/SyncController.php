<?php
// src/Controller/SyncController.php

namespace App\Controller;

use App\Entity\AuditLog;
use App\Entity\User;
use App\Service\FuelStockService;
use App\Service\Money;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/sync')]
class SyncController extends AbstractController
{
    public function __construct(
        private EntityManagerInterface $em,
        private FuelStockService $fuelStockService,
        private ManagerRegistry $doctrine,
    ) {}

    #[Route('', name: 'api_sync', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function sync(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        if (!$data || !isset($data['transactions']) || !is_array($data['transactions'])) {
            return $this->json(['error' => 'Invalid payload'], 400);
        }

        $cashier = $this->getUser();
        if (!$cashier instanceof User) {
            return $this->json(['error' => 'Authentication required.'], 401);
        }

        $count = 0;
        $results = [];
        foreach ($data['transactions'] as $tx) {
            $txResult = ['offlineId' => $tx['offlineId'] ?? null, 'status' => 'logged', 'message' => null];

            // Basic dedup: if tx has offlineId, skip if already logged
            $offlineId = $tx['offlineId'] ?? null;
            $already = false;
            if ($offlineId) {
                $qb = $this->em->getRepository(AuditLog::class)->createQueryBuilder('a')
                    ->where('a.description LIKE :p')
                    ->setParameter('p', '%"offlineId":"' . addslashes($offlineId) . '"%')
                    ->setMaxResults(1);
                $already = (bool) $qb->getQuery()->getOneOrNullResult();
            }

            if ($already) {
                $txResult['status'] = 'duplicate';
                $results[] = $txResult;
                continue;
            }

            // If transaction looks like a sale, attempt to apply it server-side
            if (($tx['type'] ?? '') === 'sale' && isset($tx['items']) && is_array($tx['items'])) {
                $conn = $this->em->getConnection();
                try {
                    $conn->beginTransaction();

                    $sale = new \App\Entity\Sale();
                    $sale->setCashier($cashier);
                    // The offline sale belongs to the till session open when it is
                    // applied, so it counts in that session's cash reconciliation
                    // like a POS sale. With no session open the money is still
                    // real: the sale is kept, unattached, rather than refused.
                    $sale->setShift($this->em->getRepository(\App\Entity\PosShift::class)->findOpenForUser($cashier));
                    $sale->setPaymentMethod($tx['paymentMethod'] ?? 'cash');
                    $sale->setDiscountAmount(Money::normalise($tx['discountAmount'] ?? 0));
                    $sale->setLoyaltyPointsUsed(Money::normalise($tx['loyaltyPointsUsed'] ?? 0));

                    $subtotals = [];
                    foreach ($tx['items'] as $it) {
                        $product = $this->em->getRepository(\App\Entity\Product::class)->find($it['productId']);
                        if (!$product) throw new \Exception('Product not found: ' . ($it['productId'] ?? ''));

                        $quantity = filter_var($it['quantity'] ?? null, FILTER_VALIDATE_INT);
                        if ($quantity === false || $quantity < 1) {
                            throw new \InvalidArgumentException('Each line needs a whole-number quantity of at least 1.');
                        }

                        // Fuel is stocked in litres by the fuel ledger, not as dry
                        // units, so products.stock_quantity never limits it.
                        if (!$product->isFuel() && $product->getStockQuantity() < $quantity) {
                            throw new \RuntimeException('INSUFFICIENT_STOCK');
                        }

                        $item = new \App\Entity\SaleItem();
                        $item->setProduct($product);
                        $item->setQuantity($quantity);
                        $item->setUnitPrice($product->getUnitPrice());
                        $item->calculateSubtotal();
                        $sale->addItem($item);

                        $subtotals[] = $item->getSubtotal();

                        if ($product->isFuel()) {
                            continue; // litres move through the fuel ledger below
                        }

                        // Dry goods: decrement units and log.
                        $old = $product->getStockQuantity();
                        $product->setStockQuantity($old - $quantity);
                        $this->em->persist($product);

                        $log = new \App\Entity\InventoryLog();
                        $log->setProduct($product);
                        $log->setActionType('out');
                        $log->setQuantityChanged($quantity);
                        $log->setStockBefore($old);
                        $log->setStockAfter($product->getStockQuantity());
                        $log->setPerformedBy($cashier);
                        $log->setReference('OFFLINE#' . ($offlineId ?? ''));
                        $this->em->persist($log);
                    }

                    // Exact decimal arithmetic: no float ever reaches total_amount.
                    $sale->setTotalAmount(Money::sub(Money::sum($subtotals), $tx['discountAmount'] ?? 0));
                    $this->em->persist($sale);
                    $this->em->flush(); // sale id is needed for stock references

                    // Fuel lines debit the litre ledger exactly like the POS path;
                    // a short tank throws and rolls the whole sale back.
                    $this->fuelStockService->deductForSale($sale, $cashier);

                    // Create a Payment record if needed
                    $payment = new \App\Entity\Payment();
                    $payment->setSale($sale);
                    $payment->setMethod($tx['paymentMethod'] ?? 'cash');
                    $payment->setAmount(Money::toFloat($sale->getTotalAmount()));
                    $payment->setStatus('completed');
                    $payment->markAsCompleted();
                    $this->em->persist($payment);

                    // Audit
                    $audit = new AuditLog();
                    $audit->setUser($cashier);
                    $audit->setAction('offline_sync_sale');
                    $audit->setModule('sync');
                    $audit->setDescription(json_encode(['offlineId' => $offlineId, 'saleId' => null, 'payload' => $tx]));
                    $audit->setIpAddress($request->getClientIp() ?? '0.0.0.0');
                    $audit->setUserAgent($request->headers->get('User-Agent'));
                    $this->em->persist($audit);

                    $this->em->flush();
                    // update audit with sale id
                    $audit->setDescription(json_encode(['offlineId' => $offlineId, 'saleId' => $sale->getId(), 'payload' => $tx]));
                    $this->em->flush();

                    $conn->commit();

                    $txResult['status'] = 'applied';
                    $txResult['saleId'] = $sale->getId();
                    $results[] = $txResult;
                    $count++;
                    continue;
                } catch (\Throwable $e) {
                    if ($conn->isTransactionActive()) $conn->rollBack();

                    // The sale and its stock movements were already flushed inside
                    // the aborted transaction: drop that manager so the rollback is
                    // not undone by a later flush of the same objects.
                    $manager = $this->doctrine->resetManager();
                    if ($manager instanceof EntityManagerInterface) {
                        $this->em = $manager;
                        // The cashier came from the manager that was just dropped;
                        // audit rows must reference an entity it knows about.
                        $cashier = $this->em->find(User::class, $cashier->getId()) ?? $cashier;
                    }

                    // A tank short of litres fails the same way dry stock does.
                    $fuelShort = $e instanceof \DomainException;
                    if ($fuelShort || ($e instanceof \RuntimeException && $e->getMessage() === 'INSUFFICIENT_STOCK')) {
                        // mark as conflict
                        $txResult['status'] = 'conflict';
                        $txResult['message'] = $fuelShort ? $e->getMessage() : 'Insufficient stock for one or more items';

                        // persist a conflict audit with full payload for reconciliation
                        $audit = new AuditLog();
                        $audit->setUser($cashier);
                        $audit->setAction('offline_sync_conflict');
                        $audit->setModule('sync');
                        $audit->setDescription(json_encode(['offlineId' => $offlineId, 'reason' => 'insufficient_stock', 'payload' => $tx]));
                        $audit->setIpAddress($request->getClientIp() ?? '0.0.0.0');
                        $audit->setUserAgent($request->headers->get('User-Agent'));
                        $this->em->persist($audit);

                        $results[] = $txResult;
                        continue;
                    }

                    // otherwise log failure as audit
                    $audit = new AuditLog();
                    $audit->setUser($cashier);
                    $audit->setAction('offline_sync_failed');
                    $audit->setModule('sync');
                    $audit->setDescription(json_encode(['offlineId' => $offlineId, 'error' => $e->getMessage(), 'payload' => $tx]));
                    $audit->setIpAddress($request->getClientIp() ?? '0.0.0.0');
                    $audit->setUserAgent($request->headers->get('User-Agent'));
                    $this->em->persist($audit);

                    $txResult['status'] = 'failed';
                    $txResult['message'] = $e->getMessage();
                    $results[] = $txResult;
                    continue;
                }
            }

            // Default: just record audit log
            $audit = new AuditLog();
            $audit->setUser($cashier);
            $audit->setAction('offline_sync_tx');
            $audit->setModule('sync');
            $audit->setDescription(json_encode($tx));
            $audit->setIpAddress($request->getClientIp() ?? '0.0.0.0');
            $audit->setUserAgent($request->headers->get('User-Agent'));
            $this->em->persist($audit);
            $count++;
            $results[] = $txResult;
        }

        $this->em->flush();

        return $this->json(['accepted' => $count, 'results' => $results], 202);
    }
}
