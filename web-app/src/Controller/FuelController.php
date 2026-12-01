<?php
// src/Controller/FuelController.php

namespace App\Controller;

use App\Entity\AuditLog;
use App\Entity\FuelEntry;
use App\Entity\FuelQuotaReport;
use App\Service\FuelAnalyticsService;
use App\Service\FuelQuotaService;
use App\Service\FuelStockService;
use Doctrine\ORM\EntityManagerInterface;
use Dompdf\Dompdf;
use Dompdf\Options as DompdfOptions;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/** Fuel ops: Super Admin full access; Sub Admin operational access (see sidebar). Delegates use ROLE_MANAGER and cannot access. */
#[Route('/fuel')]
#[IsGranted('ROLE_SUB_ADMIN')]
class FuelController extends AbstractController
{
    public function __construct(
        private EntityManagerInterface $em,
        private FuelQuotaService $fuelQuotaService,
        private FuelAnalyticsService $fuelAnalyticsService,
        private FuelStockService $fuelStockService,
        private CsrfTokenManagerInterface $csrfTokenManager,
        private LoggerInterface $logger,
    ) {}

    #[Route('', name: 'app_fuel_dashboard')]
    public function dashboard(): Response
    {
        $entries = $this->em->getRepository(FuelEntry::class)
            ->findBy([], ['createdAt' => 'DESC'], 15);

        $reports = $this->em->getRepository(FuelQuotaReport::class)
            ->findBy([], ['createdAt' => 'DESC'], 5);

        $summary = $this->fuelAnalyticsService->getSummary();

        return $this->render('dashboard/index.html.twig', [
            'view_mode' => 'fuel_dashboard',
            'entries' => $entries,
            'reports' => $reports,
            'total_fuel_received' => $summary['total_liters'],
            'total_entries_count' => $summary['total_entries'],
            'avg_unit_price' => $summary['avg_unit_price'],
            'fuel_chart_data' => $this->fuelAnalyticsService->getChartSeriesJson(),
        ]);
    }

    #[Route('/entry/new', name: 'app_fuel_entry_new', methods: ['GET', 'POST'])]
    public function newEntry(Request $request): Response
    {
        if ($request->isMethod('POST')) {
            $data = json_decode($request->getContent(), true);
            
            if (!$data || !isset($data['liters']) || !isset($data['unitPrice']) || !isset($data['pumpNumber']) || !isset($data['fuelType']) || !isset($data['paymentMethod']) || !isset($data['attendant'])) {
                return $this->json(['error' => 'Invalid data: liters, unitPrice, pumpNumber, fuelType, paymentMethod, and attendant are required'], 400);
            }
            
            $entry = new FuelEntry();
            $entry->setLiterQuantity((float) $data['liters']);
            $entry->setUnitPrice((float) $data['unitPrice']);
            $entry->setPumpNumber((int) $data['pumpNumber']);
            $entry->setFuelType((string) $data['fuelType']);
            $entry->setPaymentMethod((string) $data['paymentMethod']);
            $entry->setVehiclePlate(isset($data['vehiclePlate']) && !empty($data['vehiclePlate']) ? (string) $data['vehiclePlate'] : null);
            $entry->setAttendant((string) $data['attendant']);
            $entry->setEnteredBy($this->getUser());

            $user = $this->getUser();
            if (!$user instanceof \App\Entity\User) {
                return $this->json(['error' => 'Authentication required.'], 401);
            }

            // Entry + fuel ledger movement commit together (the ledger read locks the row).
            $this->em->wrapInTransaction(function () use ($entry, $user): void {
                $this->em->persist($entry);
                $this->em->flush();

                $this->fuelStockService->recordReceipt(
                    $entry->getFuelType(),
                    $entry->getLiterQuantity(),
                    $user,
                    'ENTRY#' . $entry->getId(),
                );
            });

            return $this->json(['success' => true, 'entryId' => $entry->getId()]);
        }

        return $this->render('dashboard/index.html.twig', [
            'view_mode' => 'fuel_entry',
        ]);
    }

    #[Route('/quota/compute', name: 'app_fuel_quota_compute', methods: ['POST'])]
    public function computeQuota(Request $request): Response
    {
        $data = json_decode($request->getContent(), true);
        if (!$data || !isset($data['entryId'])) {
            return $this->json(['error' => 'Invalid data: entryId is required'], 400);
        }
        $entryId = is_numeric($data['entryId']) ? (int) $data['entryId'] : 0;
        if ($entryId <= 0) {
            return $this->json(['error' => 'Invalid data: entryId is required'], 400);
        }

        $daysInPeriod = (int) ($data['daysInPeriod'] ?? 30);
        $goodDayMultiplier = (float) ($data['goodDayMultiplier'] ?? 1.2);
        $badDayMultiplier = (float) ($data['badDayMultiplier'] ?? 0.8);
        $costPerLiter = (float) ($data['costPerLiter'] ?? 500);
        $sellingPrice = (float) ($data['sellingPrice'] ?? 650);

        $fuelEntry = $this->em->getRepository(FuelEntry::class)->find($entryId);
        if (!$fuelEntry) {
            return $this->json(['error' => 'Entry not found'], 404);
        }

        $report = $this->fuelQuotaService->generateQuotaReport(
            $fuelEntry,
            $daysInPeriod,
            $goodDayMultiplier,
            $badDayMultiplier,
            $costPerLiter,
            $sellingPrice
        );

        return $this->json([
            'success' => true,
            'reportId' => $report->getId(),
            'pdfPath' => $report->getPdfPath(),
            'excelPath' => $report->getExcelPath(),
            'metrics' => [
                'totalLiters' => $fuelEntry->getLiterQuantity(),
                'dailyQuota' => $report->getDailyQuota(),
                'daysInPeriod' => $report->getDaysInPeriod(),
                'projectedRevenue' => $report->getProjectedRevenue(),
                'projectedCogs' => $report->getProjectedCogs(),
                'projectedProfit' => $report->getProjectedProfit(),
                'profitMargin' => $report->getProfitMarginPercentage(),
                'unitPrice' => $fuelEntry->getUnitPrice(),
            ],
            'urls' => [
                'view' => $this->generateUrl('app_fuel_quota_view', ['id' => $report->getId()]),
                'pdf' => $this->generateUrl('app_fuel_quota_download_pdf', ['id' => $report->getId()]),
                'excel' => $report->getExcelPath()
                    ? $this->generateUrl('app_fuel_quota_download_excel', ['id' => $report->getId()])
                    : null,
            ],
        ]);
    }

    #[Route('/quota/{id}', name: 'app_fuel_quota_view')]
    public function viewQuota(FuelQuotaReport $report): Response
    {
        return $this->render('dashboard/index.html.twig', [
            'view_mode' => 'fuel_quota_view',
            'report' => $report,
        ]);
    }

    #[Route('/quota/{id}/download-pdf', name: 'app_fuel_quota_download_pdf')]
    public function downloadQuotaPdf(FuelQuotaReport $report): Response
    {
        $filePath = $this->getParameter('kernel.project_dir') . '/public' . $report->getPdfPath();
        
        if (!file_exists($filePath)) {
            throw $this->createNotFoundException('PDF not found');
        }

        return $this->file($filePath, 'quota-' . $report->getId() . '.pdf');
    }

    #[Route('/quota/{id}/download-excel', name: 'app_fuel_quota_download_excel')]
    public function downloadQuotaExcel(FuelQuotaReport $report): Response
    {
        if (!$report->getExcelPath()) {
            throw $this->createNotFoundException('Excel file not found');
        }

        $filePath = $this->getParameter('kernel.project_dir') . '/public' . $report->getExcelPath();
        
        if (!file_exists($filePath)) {
            throw $this->createNotFoundException('Excel file not found');
        }

        return $this->file($filePath, 'quota-' . $report->getId() . '.xlsx');
    }

    #[Route('/price-history', name: 'app_fuel_price_history')]
    public function priceHistory(): Response
    {
        $entries = $this->em->getRepository(FuelEntry::class)
            ->findBy([], ['createdAt' => 'DESC']);

        return $this->render('dashboard/index.html.twig', [
            'view_mode' => 'fuel_price_history',
            'entries' => $entries,
        ]);
    }

    #[Route('/api/current-price', name: 'app_fuel_current_price', methods: ['GET'])]
    public function getCurrentPrice(): Response
    {
        $latestEntry = $this->em->getRepository(FuelEntry::class)
            ->findOneBy([], ['createdAt' => 'DESC']);

        if (!$latestEntry) {
            return $this->json(['error' => 'No price set'], 404);
        }

        return $this->json([
            'unitPrice' => $latestEntry->getUnitPrice(),
            'lastUpdated' => $latestEntry->getCreatedAt(),
            'updatedBy' => $latestEntry->getEnteredBy()?->getUsername(),
        ]);
    }

    // =====================================================================
    // Fuel Capacity Profit & Loss (Super Admin + Sub Admin only)
    // =====================================================================

    /**
     * Compute the P&L used by the modal. Accepts JSON or form-encoded input.
     */
    #[Route('/pnl/compute', name: 'app_fuel_pnl_compute', methods: ['POST'])]
    #[IsGranted('ROLE_SUB_ADMIN')]
    public function computePnl(Request $request): JsonResponse
    {
        if (!$this->isPnlRequestAuthorised($request)) {
            return $this->json(['ok' => false, 'errors' => ['Your session token expired. Reload the page and try again.']], Response::HTTP_FORBIDDEN);
        }

        try {
            $result = $this->fuelAnalyticsService->calculateFuelPnl($this->pnlInput($request));
        } catch (\Throwable $e) {
            return $this->json(['ok' => false, 'errors' => [$e->getMessage()]], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json($result, $result['ok'] ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * Download PDF: streams a generated PDF straight to the device.
     */
    #[Route('/pnl/pdf/download', name: 'app_fuel_pnl_download_pdf', methods: ['POST'])]
    #[IsGranted('ROLE_SUB_ADMIN')]
    public function downloadPnlPdf(Request $request): Response
    {
        if (!$this->isPnlRequestAuthorised($request)) {
            throw $this->createAccessDeniedException('Invalid session token.');
        }

        try {
            $result = $this->fuelAnalyticsService->calculateFuelPnl($this->pnlInput($request));
        } catch (\Throwable $e) {
            return new Response($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY, ['Content-Type' => 'text/plain']);
        }

        if (!$result['ok']) {
            return new Response(implode("\n", $result['errors']), Response::HTTP_UNPROCESSABLE_ENTITY, ['Content-Type' => 'text/plain']);
        }

        $pdf = $this->renderPnlPdf($result['data']);
        $filename = $this->pnlFilename($result['data'], 'pdf');

        return new Response($pdf, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Save PDF: stores the report privately and records an audit entry with
     * the input snapshot, rollups, file size and SHA-256 checksum.
     */
    #[Route('/pnl/report', name: 'app_fuel_pnl_save', methods: ['POST'])]
    #[IsGranted('ROLE_SUB_ADMIN')]
    public function savePnlReport(Request $request): JsonResponse
    {
        if (!$this->isPnlRequestAuthorised($request)) {
            return $this->json(['ok' => false, 'errors' => ['Your session token expired. Reload the page and try again.']], Response::HTTP_FORBIDDEN);
        }

        /** @var \App\Entity\User $user */
        $user = $this->getUser();

        try {
            $result = $this->fuelAnalyticsService->calculateFuelPnl($this->pnlInput($request));
            if (!$result['ok']) {
                return $this->json(['ok' => false, 'errors' => $result['errors']], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $data = $result['data'];
            $pdf = $this->renderPnlPdf($data);
            $checksum = hash('sha256', $pdf);
            $filename = $this->pnlFilename($data, 'pdf');
            $relativePath = sprintf('pnl-reports/%s/%s', (new \DateTimeImmutable())->format('Y/m'), $filename);
            $absolutePath = $this->getParameter('kernel.project_dir') . '/var/' . $relativePath;

            (new Filesystem())->dumpFile($absolutePath, $pdf);

            $audit = new AuditLog();
            $audit->setUser($user);
            $audit->setAction('pnl_report_saved');
            $audit->setModule('fuel_pnl');
            $audit->setDescription(sprintf('Fuel P&L report saved (%s model)', $data['model']));
            $audit->setNewValues(json_encode([
                'snapshot' => $result['snapshot'],
                'totals' => [
                    'day' => $data['day'],
                    'week' => $data['week'],
                    'month' => $data['month'],
                ],
                'meta' => $data['meta'],
                'file' => [
                    'path' => $relativePath,
                    'filename' => $filename,
                    'size' => (int) filesize($absolutePath),
                    'sha256' => $checksum,
                ],
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            $audit->setIpAddress($request->getClientIp());
            $audit->setUserAgent(substr((string) $request->headers->get('User-Agent'), 0, 490));

            $this->em->persist($audit);
            $this->em->flush();

            return $this->json([
                'ok' => true,
                'id' => $audit->getId(),
                'filename' => $filename,
                'size' => (int) filesize($absolutePath),
                'sha256' => $checksum,
                'downloadUrl' => $this->generateUrl('app_fuel_pnl_saved_pdf', ['id' => $audit->getId()]),
            ], Response::HTTP_CREATED);
        } catch (\Throwable $e) {
            $this->loggerError($e);

            return $this->json(['ok' => false, 'errors' => ['The report could not be saved. Please try again.']], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Reopen a saved report (checksum verified before streaming).
     */
    #[Route('/pnl/report/{id}/pdf', name: 'app_fuel_pnl_saved_pdf', methods: ['GET'], requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_SUB_ADMIN')]
    public function downloadSavedPnlReport(int $id): Response
    {
        $audit = $this->em->getRepository(AuditLog::class)->find($id);
        if (!$audit || $audit->getModule() !== 'fuel_pnl' || $audit->getAction() !== 'pnl_report_saved') {
            throw $this->createNotFoundException('Report not found.');
        }

        $payload = json_decode((string) $audit->getNewValues(), true);
        $file = $payload['file'] ?? null;
        if (!is_array($file) || !isset($file['path'], $file['filename'], $file['sha256'])) {
            throw $this->createNotFoundException('Report metadata is incomplete.');
        }

        $absolutePath = $this->getParameter('kernel.project_dir') . '/var/' . ltrim((string) $file['path'], '/');
        if (!is_file($absolutePath)) {
            throw $this->createNotFoundException('The stored report file is no longer available.');
        }

        $checksum = hash_file('sha256', $absolutePath);
        if (!hash_equals((string) $file['sha256'], (string) $checksum)) {
            throw new \RuntimeException('Stored report failed its integrity check (SHA-256 mismatch).');
        }

        return $this->file($absolutePath, (string) $file['filename'], 'inline');
    }

    private function pnlInput(Request $request): array
    {
        $payload = $request->request->all();

        if ($payload === []) {
            $decoded = json_decode((string) $request->getContent(), true);
            if (is_array($decoded)) {
                $payload = $decoded;
            }
        }

        unset($payload['_token']);

        return $payload;
    }

    private function isPnlRequestAuthorised(Request $request): bool
    {
        $token = (string) ($request->headers->get('X-CSRF-Token') ?? $request->request->get('_token', ''));

        return $token !== '' && $this->csrfTokenManager->isTokenValid(new CsrfToken('fuel_pnl', $token));
    }

    private function renderPnlPdf(array $data): string
    {
        $html = $this->renderView('fuel/quota-report-pdf.html.twig', [
            'pnl' => $data,
            'snapshot' => $data['snapshot'] ?? [],
            'enteredBy' => $this->getUser()?->getUserIdentifier(),
        ]);

        $options = new DompdfOptions();
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('chroot', $this->getParameter('kernel.project_dir'));

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    private function pnlFilename(array $data, string $extension): string
    {
        return sprintf(
            'taci-fuel-pnl-%s-%s-%s.%s',
            $data['model'],
            preg_replace('/[^0-9]/', '', (string) ($data['generatedAt'] ?? '')) ?: date('YmdHis'),
            bin2hex(random_bytes(3)),
            $extension,
        );
    }

    private function loggerError(\Throwable $e): void
    {
        $this->logger->error('Fuel P&L failure: ' . $e->getMessage(), ['exception' => $e]);
    }
}
