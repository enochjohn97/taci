<?php
// src/EventListener/FuelPnlAccessDeniedListener.php

namespace App\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * The Fuel P&L endpoints are called by the modal with fetch(), so a denial must
 * be an HTTP 403 JSON payload. Relying on security.access_denied_url would send
 * a 302 to /dashboard, which the client cannot tell apart from a broken request.
 *
 * Runs before the security ExceptionListener (priority 1) and stops propagation,
 * so page navigations elsewhere keep the existing redirect behaviour.
 */
#[AsEventListener(event: KernelEvents::EXCEPTION, priority: 10)]
final class FuelPnlAccessDeniedListener
{
    private const PNL_PATH_PATTERN = '#^/fuel/pnl(?:/|$)#';

    public function __invoke(ExceptionEvent $event): void
    {
        if (!$event->getThrowable() instanceof AccessDeniedException) {
            return;
        }

        if (!preg_match(self::PNL_PATH_PATTERN, $event->getRequest()->getPathInfo())) {
            return;
        }

        $event->setResponse(new JsonResponse([
            'ok' => false,
            'code' => 'forbidden',
            'errors' => ['You do not have permission to access the fuel P&L.'],
        ], JsonResponse::HTTP_FORBIDDEN));
    }
}
