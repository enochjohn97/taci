<?php
// src/Controller/DelegateController.php

namespace App\Controller;

use App\Entity\User;
use App\Entity\UserRole;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[IsGranted('ROLE_SUPER_ADMIN')]
#[Route('/admin/delegates', name: 'app_delegates_')]
class DelegateController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly MailerInterface $mailer,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        $delegates = $this->em->getRepository(User::class)->findByRole(UserRole::ROLE_SUB_ADMIN->value);

        return $this->render('admin/delegates/index.html.twig', [
            'delegates' => $delegates,
        ]);
    }

    #[IsGranted('ROLE_SUPER_ADMIN')]
    #[Route('/create', name: 'create', methods: ['GET', 'POST'])]
    public function create(Request $request): Response
    {
        if ($request->isMethod('POST')) {
            $data = $request->request->all();
            
            // Arrays can arrive in place of form strings; treat them as missing
            // so validation answers instead of a TypeError.
            $fullName = is_scalar($data['full_name'] ?? null) ? trim((string) $data['full_name']) : '';
            $email = is_scalar($data['email'] ?? null) ? trim((string) $data['email']) : '';
            $permissionLevel = $data['permission_level'] ?? 'general';
            $selectedPermissions = $data['permissions'] ?? [];

            if (empty($fullName)) {
                $this->addFlash('error', 'Full name is required.');
                return $this->redirectToRoute('app_delegates_create');
            }

            if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $this->addFlash('error', 'A valid email address is required to send credentials.');
                return $this->redirectToRoute('app_delegates_create');
            }

            // Generate unique username
            $cleanFullName = str_replace(' ', '', $fullName);
            $randomSuffix = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
            $username = strtolower($cleanFullName) . $randomSuffix;

            $existingEmail = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
            if ($existingEmail) {
                $this->addFlash('error', 'A user with this email address already exists. Please use a different email.');
                return $this->redirectToRoute('app_delegates_create');
            }

            $existingUser = $this->em->getRepository(User::class)->findOneBy(['username' => $username]);
            if ($existingUser) {
                $this->addFlash('error', 'Generated username already exists. Please try again.');
                return $this->redirectToRoute('app_delegates_create');
            }

            $tempPassword = $this->generateTemporaryPassword();

            $delegate = new User();
            $delegate->setUsername($username);
            $delegate->setEmail($email);
            $delegate->setRole(UserRole::ROLE_SUB_ADMIN);
            $delegate->setStatus('active');
            $delegate->setPassword($this->passwordHasher->hashPassword($delegate, $tempPassword));

            $this->em->persist($delegate);
            $this->em->flush();

            // Send email with credentials
            $this->sendCredentialsEmail($delegate, $tempPassword);

            $request->getSession()->set('delegate_created', [
                'username' => $username,
                'password' => $tempPassword,
                'email' => $delegate->getEmail(),
                'full_name' => $fullName,
                'permission_level' => $permissionLevel,
                'permissions' => $selectedPermissions,
            ]);

            $this->addFlash('success', 'Delegate created. Login credentials have been sent to ' . $email);
            return $this->redirectToRoute('app_delegates_index');
        }

        return $this->render('admin/delegates/create.html.twig');
    }

    #[Route('/credentials', name: 'credentials', methods: ['GET'])]
    public function showCredentials(Request $request): Response
    {
        $credentials = $request->getSession()->get('delegate_created');
        
        if (!$credentials) {
            return $this->redirectToRoute('app_delegates_index');
        }

        $request->getSession()->remove('delegate_created');

        return $this->render('admin/delegates/credentials.html.twig', [
            'credentials' => $credentials,
        ]);
    }

    #[IsGranted('ROLE_SUPER_ADMIN')]
    #[Route('/{id}/edit', name: 'edit', methods: ['GET', 'POST'])]
    public function edit(int $id, Request $request): Response
    {
        $delegate = $this->em->getRepository(User::class)->find($id);
        
        if (!$delegate || $delegate->getRole() !== UserRole::ROLE_SUB_ADMIN) {
            throw $this->createNotFoundException('Delegate not found.');
        }

        if ($request->isMethod('POST')) {
            $delegate->setEmail($request->request->get('email', $delegate->getEmail()));
            $delegate->setStatus($request->request->get('status', $delegate->getStatus()));

            $this->em->flush();

            $this->addFlash('success', 'Delegate updated successfully.');
            return $this->redirectToRoute('app_delegates_index');
        }

        return $this->render('admin/delegates/edit.html.twig', [
            'delegate' => $delegate,
        ]);
    }

    #[IsGranted('ROLE_SUPER_ADMIN')]
    #[Route('/{id}/delete', name: 'delete', methods: ['POST'])]
    public function delete(int $id): Response
    {
        $delegate = $this->em->getRepository(User::class)->find($id);
        
        if (!$delegate || $delegate->getRole() !== UserRole::ROLE_SUB_ADMIN) {
            throw $this->createNotFoundException('Delegate not found.');
        }

        $this->em->remove($delegate);
        $this->em->flush();

        $this->addFlash('success', 'Delegate deleted successfully.');
        return $this->redirectToRoute('app_delegates_index');
    }

    #[IsGranted('ROLE_SUPER_ADMIN')]
    #[Route('/{id}/reset-password', name: 'reset_password', methods: ['POST'])]
    public function resetPassword(int $id, Request $request): Response
    {
        $delegate = $this->em->getRepository(User::class)->find($id);
        
        if (!$delegate || $delegate->getRole() !== UserRole::ROLE_SUB_ADMIN) {
            throw $this->createNotFoundException('Delegate not found.');
        }

        $tempPassword = $this->generateTemporaryPassword();
        $delegate->setPassword($this->passwordHasher->hashPassword($delegate, $tempPassword));
        $this->em->flush();

        $this->sendResetPasswordEmail($delegate, $tempPassword);

        $request->getSession()->set('delegate_password_reset', [
            'username' => $delegate->getUsername(),
            'password' => $tempPassword,
        ]);

        $this->addFlash('success', 'Password reset. New credentials sent to ' . $delegate->getEmail());
        return $this->redirectToRoute('app_delegates_show_password', ['id' => $id]);
    }

    #[Route('/{id}/show-password', name: 'show_password', methods: ['GET'])]
    public function showPassword(int $id, Request $request): Response
    {
        $credentials = $request->getSession()->get('delegate_password_reset');
        
        if (!$credentials) {
            return $this->redirectToRoute('app_delegates_index');
        }

        $request->getSession()->remove('delegate_password_reset');

        return $this->render('admin/delegates/show-password.html.twig', [
            'credentials' => $credentials,
        ]);
    }

    private function sendCredentialsEmail(User $delegate, string $plainPassword): void
    {
        $loginUrl = $this->generateUrl('app_login', [], UrlGeneratorInterface::ABSOLUTE_URL);
        $htmlContent = $this->renderView('emails/delegate_credentials.html.twig', [
            'delegate' => $delegate,
            'password' => $plainPassword,
            'loginUrl' => $loginUrl,
        ]);

        $email = (new Email())
            ->from($this->getParameter('app.mailer_from') ?? 'no-reply@example.com')
            ->to($delegate->getEmail())
            ->subject($this->translator->trans('Your delegate account has been created'))
            ->html($htmlContent);

        $this->mailer->send($email);
    }

    private function sendResetPasswordEmail(User $delegate, string $newPassword): void
    {
        $loginUrl = $this->generateUrl('app_login', [], UrlGeneratorInterface::ABSOLUTE_URL);
        $htmlContent = $this->renderView('emails/delegate_password_reset.html.twig', [
            'delegate' => $delegate,
            'newPassword' => $newPassword,
            'loginUrl' => $loginUrl,
        ]);

        $email = (new Email())
            ->from($this->getParameter('app.mailer_from') ?? 'no-reply@example.com')
            ->to($delegate->getEmail())
            ->subject($this->translator->trans('Your delegate account password has been reset'))
            ->html($htmlContent);

        $this->mailer->send($email);
    }

    private function generateTemporaryPassword(): string
    {
        $bytes = random_bytes(9);
        $password = rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        $symbols = '!@#$%&*?';
        $password .= $symbols[random_int(0, strlen($symbols) - 1)];
        return $password;
    }
}