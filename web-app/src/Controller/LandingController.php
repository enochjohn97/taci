<?php
// src/Controller/LandingController.php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class LandingController extends AbstractController
{
    #[Route('/landing', name: 'app_landing')]
    public function landing(): Response
    {
        return $this->render('landing/index.html.twig');
    }

    /**
     * Web App Manifest, served dynamically so the PWA is installable without
     * shipping a separate static file. Icons reuse the existing brand logo.
     */
    #[Route('/manifest.webmanifest', name: 'app_manifest', methods: ['GET'])]
    public function manifest(): JsonResponse
    {
        $icon = $this->getParameter('kernel.project_dir') . '/public/images/tacilogo.png';
        $sizes = '1027x1024';
        if (is_file($icon)) {
            $dimensions = @getimagesize($icon);
            if (is_array($dimensions)) {
                $sizes = $dimensions[0] . 'x' . $dimensions[1];
            }
        }

        return $this->json([
            'name' => 'TACI Petroleum Management System',
            'short_name' => 'TACI',
            'description' => 'Fuel station management: POS, inventory, fuel accounting, tracking and reports.',
            'id' => '/dashboard',
            'start_url' => '/dashboard',
            'scope' => '/',
            'display' => 'standalone',
            'display_override' => ['standalone', 'minimal-ui'],
            'orientation' => 'any',
            'background_color' => '#F8FAFE',
            'theme_color' => '#1f2937',
            'lang' => 'en',
            'dir' => 'ltr',
            'categories' => ['business', 'productivity', 'finance'],
            'icons' => [
                [
                    'src' => '/images/tacilogo.png',
                    'sizes' => $sizes,
                    'type' => 'image/png',
                    'purpose' => 'any',
                ],
                [
                    'src' => '/images/tacilogo.png',
                    'sizes' => $sizes,
                    'type' => 'image/png',
                    'purpose' => 'maskable',
                ],
            ],
            'shortcuts' => [
                ['name' => 'POS Register', 'url' => '/pos/register'],
                ['name' => 'Fuel Dashboard', 'url' => '/fuel'],
                ['name' => 'Tracking', 'url' => '/tracking'],
            ],
        ], Response::HTTP_OK, [
            'Content-Type' => 'application/manifest+json; charset=utf-8',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }
}
