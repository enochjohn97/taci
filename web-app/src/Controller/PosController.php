<?php
// src/Controller/PosController.php

namespace App\Controller;

use App\Entity\FuelStockMovement;
use App\Entity\InventoryLog;
use App\Entity\Notification;
use App\Entity\Payment;
use App\Entity\PosShift;
use App\Entity\Product;
use App\Entity\Sale;
use App\Entity\SaleItem;
use App\Entity\User;
use App\Service\FuelStockService;
use App\Service\LoyaltyService;
use App\Service\Money;
use App\Service\PosShiftService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/pos')]
#[IsGranted('ROLE_MANAGER')]
class PosController extends AbstractController
{
    /** Accepted POS payment methods (must match the register UI). */
    private const PAYMENT_METHODS = ['cash', 'card', 'transfer', 'pos', 'paystack'];

    private const CSRF_ID = 'pos';

    public function __construct(
        private EntityManagerInterface $em,
        private LoyaltyService $loyaltyService,
        private PosShiftService $posShiftService,
        private FuelStockService $fuelStockService,
        private LoggerInterface $logger,
    ) {
    }

    #[Route('', name: 'app_pos_dashboard')]
    public function dashboard(): Response
    {
        return $this->render('dashboard/index.html.twig', [
            'view_mode' => 'pos_dashboard',
            'products' => $this->em->getRepository(Product::class)->findAll(),
        ]);
    }

    #[Route('/register', name: 'app_pos_register')]
    public function register(): Response
    {
        return $this->render('dashboard/index.html.twig', [
            'view_mode' => 'pos_register',
            'products' => $this->em->getRepository(Product::class)->findAll(),
        ]);
    }

    #[Route('/api/product/barcode/{barcode}', name: 'app_pos_barcode', methods: ['GET'])]
    public function getProductByBarcode(string $barcode): JsonResponse
    {
        $product = $this->em->getRepository(Product::class)->findOneBy(['barcode' => $barcode]);

        if (!$product) {
            return $this->json(['error' => 'Product not found'], Response::HTTP_NOT_FOUND);
        }

        return $this->json($this->productPayload($product));
    }

    #[Route('/api/product/{id}', name: 'app_pos_product', methods: ['GET'])]
    public function getProduct(Product $product): JsonResponse
    {
        return $this->json($this->productPayload($product));
    }

    // =====================================================================
    // Till sessions (shifts)
    // =====================================================================

    #[Route('/api/shift', name: 'app_pos_shift_current', methods: ['GET'])]
    public function shiftCurrent(): JsonResponse
    {
        $cashier = $this->currentUser();
        $shift = $this->posShiftService->activeFor($cashier);
        $fuelTanks = $this->em->getRepository(\App\Entity\FuelStock::class)->findBy([], ['fuelType' => 'ASC']);

        return $this->json([
            'shift' => $shift !== null ? $this->posShiftService->toArray($shift) : null,
            'lastClosedShift' => $this->lastClosedShiftSummary($cashier),
            'fuelTanks' => array_map(static fn (\App\Entity\FuelStock $stock): array => [
                'fuelType' => $stock->getFuelType(),
                'litersOnHand' => $stock->getLitersOnHand(),
            ], $fuelTanks),
        ]);
    }

    #[Route('/api/shift/open', name: 'app_pos_shift_open', methods: ['POST'])]
    public function shiftOpen(Request $request): JsonResponse
    {
        if ($denied = $this->checkToken($request)) {
            return $denied;
        }

        $data = $this->payload($request);

        try {
            $cashier = $this->currentUser();
            $shift = $this->posShiftService->open(
                $cashier,
                $data['openingFloat'] ?? 0,
                isset($data['notes']) ? (string) $data['notes'] : null,
            );
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\Throwable $e) {
            $this->logger->error('POS shift open failed: ' . $e->getMessage(), ['exception' => $e]);

            return $this->json(['error' => 'The till session could not be opened.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $this->json([
            'success' => true,
            'shift' => $this->posShiftService->toArray($shift),
        ], Response::HTTP_CREATED);
    }

    #[Route('/api/shift/close', name: 'app_pos_shift_close', methods: ['POST'])]
    public function shiftClose(Request $request): JsonResponse
    {
        if ($denied = $this->checkToken($request)) {
            return $denied;
        }

        $data = $this->payload($request);

        $cashier = $this->currentUser();
        $shift = $this->posShiftService->activeFor($cashier);

        if ($shift === null) {
            return $this->json(['error' => 'There is no open till session to close.'], Response::HTTP_CONFLICT);
        }

        if (!array_key_exists('countedCash', $data)) {
            return $this->json(['error' => 'countedCash is required to close a session.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $dips = $data['tankDips'] ?? [];
        if (!is_array($dips)) {
            return $this->json(['error' => 'tankDips must be an array.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $stocks = $this->em->getRepository(\App\Entity\FuelStock::class)->findBy([], ['fuelType' => 'ASC']);
        $dipsByType = [];
        foreach ($dips as $dip) {
            if (!is_array($dip) || !is_string($dip['fuelType'] ?? null) || trim($dip['fuelType']) === '' || !array_key_exists('liters', $dip)) {
                return $this->json(['error' => 'Each tank dip requires fuelType and liters.'], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            if (!is_scalar($dip['liters']) || trim((string) $dip['liters']) === '') {
                return $this->json(['error' => 'Each tank dip requires a valid litre reading.'], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $fuelType = strtoupper(trim($dip['fuelType']));
            if (isset($dipsByType[$fuelType])) {
                return $this->json(['error' => sprintf('A tank dip for %s was submitted more than once.', $fuelType)], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $dipsByType[$fuelType] = $dip['liters'];
        }

        $knownFuelTypes = [];
        foreach ($stocks as $stock) {
            $knownFuelTypes[$stock->getFuelType()] = true;
            if (!array_key_exists($stock->getFuelType(), $dipsByType)) {
                return $this->json([
                    'error' => sprintf('A physical dip reading is required for %s before closing this shift.', $stock->getFuelType()),
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }
        foreach (array_keys($dipsByType) as $fuelType) {
            if (!isset($knownFuelTypes[$fuelType])) {
                return $this->json(['error' => sprintf('Unknown fuel tank: %s.', $fuelType)], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        $tankReadings = [];
        try {
            $conn = $this->em->getConnection();
            $conn->beginTransaction();
            foreach ($stocks as $stock) {
                $movement = $this->fuelStockService->recordDip(
                    $stock->getFuelType(),
                    $dipsByType[$stock->getFuelType()],
                    $shift,
                    $cashier,
                );
                $tankReadings[] = [
                    'fuelType' => $stock->getFuelType(),
                    'ledgerLiters' => $movement->getBalanceAfter(),
                    'physicalLiters' => $movement->getLiters(),
                    'variance' => $movement->getReconciliationVariance(),
                ];
            }

            $this->posShiftService->close(
                $shift,
                $cashier,
                $data['countedCash'],
                isset($data['notes']) ? (string) $data['notes'] : null,
            );
            $conn->commit();
        } catch (\DomainException $e) {
            if (isset($conn) && $conn->isTransactionActive()) {
                $conn->rollBack();
            }
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        } catch (\InvalidArgumentException $e) {
            if (isset($conn) && $conn->isTransactionActive()) {
                $conn->rollBack();
            }
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\Throwable $e) {
            if (isset($conn) && $conn->isTransactionActive()) {
                $conn->rollBack();
            }
            $this->logger->error('POS shift close failed: ' . $e->getMessage(), ['exception' => $e]);

            return $this->json(['error' => 'The till session could not be closed.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $this->json([
            'success' => true,
            'shift' => $this->posShiftService->toArray($shift, false),
            'tankReadings' => $tankReadings,
        ]);
    }

    // =====================================================================
    // Sales
    // =====================================================================

    #[Route('/api/transaction/create', name: 'app_pos_create_transaction', methods: ['POST'])]
    public function createTransaction(Request $request): JsonResponse
    {
        if ($denied = $this->checkToken($request)) {
            return $denied;
        }

        $data = $this->payload($request);
        [$items, $errors] = $this->validateItems($data['items'] ?? null);

        if ($errors) {
            return $this->json(['error' => implode(' ', $errors)], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $paymentMethod = is_string($data['paymentMethod'] ?? null) ? $data['paymentMethod'] : 'cash';
        if (!in_array($paymentMethod, self::PAYMENT_METHODS, true)) {
            return $this->json(['error' => 'Unsupported payment method.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $cashier = $this->currentUser();

        try {
            $discount = Money::normalise($data['discountAmount'] ?? 0);
            $loyaltyPointsUsed = Money::normalise($data['loyaltyPointsUsed'] ?? 0);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (Money::isNegative($discount)) {
            return $this->json(['error' => 'Discount cannot be negative.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if (Money::isNegative($loyaltyPointsUsed)) {
            return $this->json(['error' => 'Loyalty points used cannot be negative.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $shift = $this->posShiftService->requireOpenShift($cashier);
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => 'no_open_shift'], Response::HTTP_CONFLICT);
        }

        $customerId = isset($data['customerId']) && $data['customerId'] !== '' ? (int) $data['customerId'] : null;

        $conn = $this->em->getConnection();
        $itemsCreated = [];

        try {
            $conn->beginTransaction();

            $sale = new Sale();
            $sale->setCashier($cashier);
            $sale->setShift($shift);
            $sale->setPaymentMethod($paymentMethod);
            $sale->setDiscountAmount($discount);
            $sale->setLoyaltyPointsUsed($loyaltyPointsUsed);
            if ($customerId !== null) {
                $customer = $this->em->getRepository(User::class)->find($customerId);
                if (!$customer) {
                    throw new \DomainException('Customer not found.');
                }
                $sale->setCustomer($customer);
            }

            foreach ($items as $item) {
                $product = $this->em->getRepository(Product::class)->find($item['productId']);
                if (!$product) {
                    throw new \DomainException('Product not found: ' . $item['productId']);
                }

                // Fuel is stocked in litres by the fuel ledger, not as dry units.
                if (!$product->isFuel() && $product->getStockQuantity() < $item['quantity']) {
                    throw new \DomainException('Insufficient stock for ' . $product->getName());
                }

                $saleItem = new SaleItem();
                $saleItem->setProduct($product);
                $saleItem->setQuantity($item['quantity']);
                $saleItem->setUnitPrice($product->getUnitPrice());
                $saleItem->calculateSubtotal();
                $sale->addItem($saleItem);
            }

            $subtotal = Money::sum(array_map(
                static fn (SaleItem $line): string => $line->getSubtotal(),
                $sale->getItems()->toArray(),
            ));

            if (Money::compare($discount, $subtotal) > 0) {
                throw new \DomainException('Discount cannot be greater than the sale subtotal.');
            }

            $sale->setTotalAmount(Money::sub($subtotal, $discount));
            $this->em->persist($sale);
            $this->em->flush(); // sale id is needed for stock references

            // Dry goods: decrement units and log. Fuel: debit the litre ledger.
            foreach ($sale->getItems() as $saleItem) {
                if ($saleItem->isFuel()) {
                    continue;
                }

                $product = $saleItem->getProduct();
                $quantity = $saleItem->getQuantity();
                $oldStock = $product->getStockQuantity();
                $product->setStockQuantity($oldStock - $quantity);
                $this->em->persist($product);

                $log = new InventoryLog();
                $log->setProduct($product);
                $log->setActionType('out');
                $log->setQuantityChanged($quantity);
                $log->setStockBefore($oldStock);
                $log->setStockAfter($product->getStockQuantity());
                $log->setPerformedBy($cashier);
                $log->setReference('SALE#' . $sale->getId());
                $this->em->persist($log);

                if ($product->isLowStock()) {
                    $notification = new Notification();
                    $notification->setUser($cashier);
                    $notification->setType('low_stock');
                    $notification->setMessage(sprintf('Product "%s" is running low (stock: %d)', $product->getName(), $product->getStockQuantity()));
                    $notification->setLink('/inventory/products/' . $product->getId());
                    $this->em->persist($notification);
                }
            }

            // Fuel lines: throws (rolling the sale back) if the tank is short.
            $this->fuelStockService->deductForSale($sale, $cashier);

            if ($paymentMethod !== 'card') {
                $payment = new Payment();
                $payment->setSale($sale);
                $payment->setMethod($paymentMethod);
                $payment->setAmount(Money::toFloat($sale->getTotalAmount()));
                $payment->setStatus('completed');
                $payment->markAsCompleted();
                $this->em->persist($payment);
            }

            if ($sale->getCustomer() !== null) {
                $this->loyaltyService->awardPoints($sale->getCustomer(), Money::toFloat($sale->getTotalAmount()));
            }

            foreach ($sale->getItems() as $saleItem) {
                $itemsCreated[] = [
                    'productId' => $saleItem->getProduct()->getId(),
                    'name' => $saleItem->getProduct()->getName(),
                    'quantity' => $saleItem->getQuantity(),
                    'unitPrice' => Money::format($saleItem->getUnitPrice()),
                    'subtotal' => Money::format($saleItem->getSubtotal()),
                    'fuelType' => $saleItem->getProduct()->getFuelType(),
                ];
            }

            $this->em->flush();
            $conn->commit();

            return $this->json([
                'success' => true,
                'saleId' => $sale->getId(),
                'totalAmount' => Money::format($sale->getTotalAmount()),
                'subtotal' => Money::format($subtotal),
                'discount' => Money::format($discount),
                'paymentMethod' => $paymentMethod,
                'shiftId' => $shift->getId(),
                'items' => $itemsCreated,
                'timestamp' => $sale->getCreatedAt()->format('Y-m-d H:i:s'),
            ]);
        } catch (\DomainException $e) {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }

            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\Throwable $e) {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }
            $this->logger->error('POS sale failed: ' . $e->getMessage(), ['exception' => $e]);

            return $this->json(['error' => 'The sale could not be processed. Please try again or contact an administrator.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/api/transaction/initialize', name: 'app_pos_initialize_transaction', methods: ['POST'])]
    public function initializeTransaction(Request $request, \App\Service\PaymentService $paymentService): JsonResponse
    {
        if ($denied = $this->checkToken($request)) {
            return $denied;
        }

        $data = $this->payload($request);
        [$items, $errors] = $this->validateItems($data['items'] ?? null);

        if ($errors) {
            return $this->json(['error' => implode(' ', $errors)], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $cashier = $this->currentUser();

        try {
            $shift = $this->posShiftService->requireOpenShift($cashier);
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage(), 'code' => 'no_open_shift'], Response::HTTP_CONFLICT);
        }

        try {
            $discount = Money::normalise($data['discountAmount'] ?? 0);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $conn = $this->em->getConnection();

        try {
            $conn->beginTransaction();

            $sale = new Sale();
            $sale->setCashier($cashier);
            $sale->setShift($shift);
            $sale->setPaymentMethod('card');
            $sale->setDiscountAmount($discount);

            foreach ($items as $item) {
                $product = $this->em->getRepository(Product::class)->find($item['productId']);
                if (!$product) {
                    throw new \DomainException('Product not found: ' . $item['productId']);
                }
                if (!$product->isFuel() && $product->getStockQuantity() < $item['quantity']) {
                    throw new \DomainException('Insufficient stock for ' . $product->getName());
                }

                $saleItem = new SaleItem();
                $saleItem->setProduct($product);
                $saleItem->setQuantity($item['quantity']);
                $saleItem->setUnitPrice($product->getUnitPrice());
                $saleItem->calculateSubtotal();
                $sale->addItem($saleItem);
            }

            $subtotal = Money::sum(array_map(
                static fn (SaleItem $line): string => $line->getSubtotal(),
                $sale->getItems()->toArray(),
            ));

            if (Money::compare($discount, $subtotal) > 0) {
                throw new \DomainException('Discount cannot be greater than the sale subtotal.');
            }

            $sale->setTotalAmount(Money::sub($subtotal, $discount));
            $this->em->persist($sale);
            $this->em->flush();

            // Stock is only moved once the gateway confirms (as for dry goods),
            // so a cancelled card payment never consumes stock.
            $init = $paymentService->initializePaystackTransaction($sale, Money::toFloat($sale->getTotalAmount()));

            $conn->commit();

            if (!($init['success'] ?? false)) {
                return $this->json(['success' => false, 'error' => $init['error'] ?? 'Failed to initialize payment'], Response::HTTP_INTERNAL_SERVER_ERROR);
            }

            return $this->json([
                'success' => true,
                'authorizationUrl' => $init['authorizationUrl'],
                'reference' => $init['reference'],
                'saleId' => $sale->getId(),
                'shiftId' => $shift->getId(),
            ]);
        } catch (\DomainException $e) {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }

            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\Throwable $e) {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }
            $this->logger->error('POS payment initialization failed: ' . $e->getMessage(), ['exception' => $e]);

            return $this->json(['error' => 'Initialization failed.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    #[Route('/api/transaction/{id}/receipt', name: 'app_pos_receipt', methods: ['GET'])]
    public function getReceipt(Sale $sale): JsonResponse
    {
        $items = [];
        foreach ($sale->getItems() as $saleItem) {
            $items[] = [
                'name' => $saleItem->getProduct()->getName(),
                'quantity' => $saleItem->getQuantity(),
                'unitPrice' => Money::format($saleItem->getUnitPrice()),
                'subtotal' => Money::format($saleItem->getSubtotal()),
            ];
        }

        return $this->json([
            'saleId' => $sale->getId(),
            'cashier' => $sale->getCashier()->getUsername(),
            'shiftId' => $sale->getShift()?->getId(),
            'timestamp' => $sale->getCreatedAt()->format('Y-m-d H:i:s'),
            'items' => $items,
            'subtotal' => Money::format(Money::add($sale->getTotalAmount(), $sale->getDiscountAmount())),
            'discount' => Money::format($sale->getDiscountAmount()),
            'total' => Money::format($sale->getTotalAmount()),
            'paymentMethod' => $sale->getPaymentMethod(),
            'status' => $sale->getStatus(),
        ]);
    }

    #[Route('/api/transaction/{id}/void', name: 'app_pos_void', methods: ['POST'])]
    #[IsGranted('ROLE_SUPER_ADMIN')]
    public function voidTransaction(Sale $sale): JsonResponse
    {
        // Idempotent: voiding twice must never restore stock twice.
        if ($sale->getStatus() === 'voided') {
            return $this->json(['success' => true, 'message' => 'Transaction was already voided.'], Response::HTTP_OK);
        }

        $shift = $sale->getShift();
        if ($shift !== null && !$shift->isOpen()) {
            return $this->json([
                'error' => 'This sale belongs to a closed till session and can no longer be voided. Use a refund instead.',
            ], Response::HTTP_CONFLICT);
        }

        $actor = $this->currentUser();

        $conn = $this->em->getConnection();

        try {
            $conn->beginTransaction();
            $sale->setStatus('voided');

            $this->restoreDryGoodsForSale($sale, $actor, 'VOID#' . $sale->getId());

            $this->fuelStockService->restoreForSale($sale, $actor);

            $this->em->flush();
            $conn->commit();
        } catch (\Throwable $e) {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }
            $this->logger->error('POS void failed: ' . $e->getMessage(), ['exception' => $e]);

            return $this->json(['error' => 'The transaction could not be voided.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $this->json(['success' => true, 'message' => 'Transaction voided']);
    }

    #[Route('/api/transaction/{id}/refund', name: 'app_pos_refund', methods: ['POST'])]
    #[IsGranted('ROLE_SUPER_ADMIN')]
    public function refundTransaction(Sale $sale, Request $request): JsonResponse
    {
        if ($denied = $this->checkToken($request)) {
            return $denied;
        }

        if ($sale->getStatus() === 'refunded') {
            return $this->json(['success' => true, 'message' => 'Transaction was already refunded.']);
        }
        if ($sale->getStatus() !== 'completed') {
            return $this->json(['error' => 'Only completed sales can be refunded.'], Response::HTTP_CONFLICT);
        }

        $shift = $sale->getShift();
        if ($shift === null || $shift->isOpen()) {
            return $this->json(['error' => 'A sale can be refunded only after its till session is closed.'], Response::HTTP_CONFLICT);
        }

        $actor = $this->currentUser();
        $conn = $this->em->getConnection();

        try {
            $conn->beginTransaction();
            $sale->setStatus('refunded');

            $this->restoreDryGoodsForSale($sale, $actor, 'REFUND#' . $sale->getId());

            $this->fuelStockService->restoreForSale($sale, $actor, FuelStockMovement::TYPE_REFUND);
            $this->loyaltyService->reverseSalePoints($sale);

            foreach ($this->em->getRepository(Payment::class)->findBy(['sale' => $sale]) as $payment) {
                $payment->setStatus('refunded');
            }

            $this->em->flush();
            $conn->commit();
        } catch (\Throwable $e) {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }
            $this->logger->error('POS refund failed: ' . $e->getMessage(), ['exception' => $e]);

            return $this->json(['error' => 'The transaction could not be refunded.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $this->json(['success' => true, 'message' => 'Transaction refunded.']);
    }

    #[Route('/daily-summary', name: 'app_pos_daily_summary')]
    public function dailySummary(): Response
    {
        $today = new \DateTime();
        $today->setTime(0, 0);

        $sales = $this->em->getRepository(Sale::class)
            ->createQueryBuilder('s')
            ->where('s.createdAt >= :today')
            ->andWhere('s.status = :status')
            ->setParameter('today', $today)
            ->setParameter('status', 'completed')
            ->getQuery()
            ->getResult();

        $totalRevenue = Money::sum(array_map(static fn (Sale $s): string => $s->getTotalAmount(), $sales));
        $totalTransactions = count($sales);
        $averageTransaction = $totalTransactions > 0
            ? Money::divide($totalRevenue, $totalTransactions)
            : '0.0000';

        $byMethod = [];
        foreach ($sales as $sale) {
            $method = $sale->getPaymentMethod();
            $byMethod[$method] ??= ['count' => 0, 'amount' => '0.0000'];
            $byMethod[$method]['count']++;
            $byMethod[$method]['amount'] = Money::add($byMethod[$method]['amount'], $sale->getTotalAmount());
        }

        return $this->render('dashboard/index.html.twig', [
            'view_mode' => 'pos_daily_summary',
            'total_revenue' => $totalRevenue,
            'total_transactions' => $totalTransactions,
            'average_transaction' => $averageTransaction,
            'by_method' => $byMethod,
            'sales' => $sales,
        ]);
    }

    // =====================================================================
    // Helpers
    // =====================================================================

    /** @return array<string, mixed> */
    private function productPayload(Product $product): array
    {
        return [
            'id' => $product->getId(),
            'name' => $product->getName(),
            'barcode' => $product->getBarcode(),
            'unitPrice' => Money::format($product->getUnitPrice()),
            'stockQuantity' => $product->getStockQuantity(),
            'category' => $product->getCategory(),
            'fuelType' => $product->getFuelType(),
            'isFuel' => $product->isFuel(),
        ];
    }

    private function restoreDryGoodsForSale(Sale $sale, User $actor, string $reference): void
    {
        foreach ($sale->getItems() as $item) {
            if ($item->isFuel()) {
                continue;
            }

            $product = $item->getProduct();
            $stockBefore = $product->getStockQuantity();
            $product->setStockQuantity($stockBefore + $item->getQuantity());

            $log = new InventoryLog();
            $log->setProduct($product);
            $log->setActionType('in');
            $log->setQuantityChanged($item->getQuantity());
            $log->setStockBefore($stockBefore);
            $log->setStockAfter($product->getStockQuantity());
            $log->setPerformedBy($actor);
            $log->setReference($reference);
            $this->em->persist($log);
        }
    }

    /** @return array<string, mixed> */
    private function payload(Request $request): array
    {
        $decoded = json_decode((string) $request->getContent(), true);

        return is_array($decoded) ? $decoded : $request->request->all();
    }

    private function checkToken(Request $request): ?JsonResponse
    {
        $token = (string) ($request->headers->get('X-CSRF-Token') ?? $request->request->get('_token', ''));

        if ($token === '' || !$this->isCsrfTokenValid(self::CSRF_ID, $token)) {
            return $this->json(['error' => 'Your session expired. Reload the POS screen and try again.'], Response::HTTP_FORBIDDEN);
        }

        return null;
    }

    /**
     * @return array{0: array<int, array{productId: int, quantity: int}>, 1: string[]}
     */
    private function validateItems(mixed $items): array
    {
        if (!is_array($items) || $items === []) {
            return [[], ['A sale needs at least one line item.']];
        }

        if (count($items) > 100) {
            return [[], ['A sale cannot contain more than 100 line items.']];
        }

        $errors = [];
        $normalised = [];

        foreach ($items as $index => $item) {
            if (!is_array($item) || !isset($item['productId'], $item['quantity'])) {
                $errors[] = sprintf('Line %d is incomplete.', $index + 1);
                continue;
            }

            $quantity = filter_var($item['quantity'], FILTER_VALIDATE_INT);
            if ($quantity === false || $quantity < 1 || $quantity > 10000) {
                $errors[] = sprintf('Line %d quantity must be a whole number between 1 and 10000.', $index + 1);
                continue;
            }

            $normalised[] = [
                'productId' => (int) $item['productId'],
                'quantity' => $quantity,
            ];
        }

        return [$normalised, $errors];
    }

    private function currentUser(): User
    {
        $user = $this->getUser();

        if (!$user instanceof User) {
            throw $this->createAccessDeniedException('Authentication required.');
        }

        return $user;
    }

    /** @return array<string, mixed>|null */
    private function lastClosedShiftSummary(User $cashier): ?array
    {
        $shift = $this->em->getRepository(PosShift::class)->findOneBy(
            ['openedBy' => $cashier, 'status' => PosShift::STATUS_CLOSED],
            ['closedAt' => 'DESC'],
        );

        if ($shift === null) {
            return null;
        }

        return [
            'id' => $shift->getId(),
            'closedAt' => $shift->getClosedAt()?->format(\DateTimeInterface::ATOM),
            'variance' => $shift->getVariance(),
        ];
    }
}
