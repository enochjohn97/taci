<?php
// src/Controller/Admin/TruckController.php

namespace App\Controller\Admin;

use App\Entity\Truck;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/fuel')]
#[IsGranted('ROLE_SUPER_ADMIN')]
class TruckController extends AbstractController
{
    public function __construct(private EntityManagerInterface $em) {}

    #[Route('/trucks', name: 'admin_fuel_trucks')]
    public function index(): Response
    {
        $trucks = $this->em->getRepository(Truck::class)->findAll();
        return $this->render('admin/fuel/trucks.html.twig', ['trucks' => $trucks]);
    }

    #[Route('/trucks/new', name: 'admin_fuel_truck_new', methods: ['GET','POST'])]
    public function new(Request $request): Response
    {
        if ($request->isMethod('POST')) {
            $data = $request->request->all();
            // Arrays can arrive in place of form strings; treat them as missing.
            $text = static fn (string $key): string => is_scalar($data[$key] ?? null) ? (string) $data[$key] : '';
            $int = static fn (string $key): int => is_numeric($data[$key] ?? null) ? (int) $data[$key] : 0;

            $truck = new Truck();
            $truck->setRegistrationNumber($text('registration') ?: 'UNKNOWN');
            $truck->setCapacity($int('capacity'));
            $truck->setCurrentFuel($int('currentFuel'));
            $truck->setDriverName($text('driverName') ?: null);
            $truck->setStatus($text('status') ?: 'idle');
            $this->em->persist($truck);
            $this->em->flush();
            $this->addFlash('success','Truck added');
            return $this->redirectToRoute('admin_fuel_trucks');
        }
        return $this->render('admin/fuel/truck_form.html.twig');
    }

    #[Route('/trucks/{id}/track', name: 'admin_fuel_truck_track')]
    public function track(Truck $truck): Response
    {
        return $this->render('admin/fuel/track.html.twig', ['truck' => $truck]);
    }

    // API endpoint to update truck location (for simulation)
    #[Route('/trucks/{id}/location', name: 'admin_fuel_truck_location', methods: ['GET','POST'])]
    public function location(Truck $truck, Request $request): Response
    {
        if ($request->isMethod('POST')) {
            $data = json_decode($request->getContent(), true);
            if (!is_array($data) || !$data) return new Response('Invalid', 400);
            $truck->setLastLat(is_numeric($data['lat'] ?? null) ? (float) $data['lat'] : $truck->getLastLat());
            $truck->setLastLng(is_numeric($data['lng'] ?? null) ? (float) $data['lng'] : $truck->getLastLng());
            $truck->setStatus(is_scalar($data['status'] ?? null) ? (string) $data['status'] : $truck->getStatus());
            $this->em->flush();
            return $this->json(['success'=>true]);
        }

        return $this->json([
            'lastLat' => $truck->getLastLat(),
            'lastLng' => $truck->getLastLng(),
            'status' => $truck->getStatus(),
            'driver' => $truck->getDriverName(),
        ]);
    }
}
