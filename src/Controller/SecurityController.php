<?php

declare(strict_types=1);

namespace App\Controller;

use App\DeploymentMode;
use App\Hosted\Accounts\AccountSettings;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

final class SecurityController extends AbstractController
{
    #[Route('/login', name: 'login', methods: ['GET', 'POST'])]
    public function login(AuthenticationUtils $auth, AccountSettings $accounts): Response
    {
        if ($this->isGranted('IS_AUTHENTICATED_2FA_IN_PROGRESS')) {
            return $this->redirectToRoute('two_factor');
        }
        if ($this->isGranted('IS_AUTHENTICATED_FULLY')) {
            return $this->redirectToRoute(DeploymentMode::reviewRoute());
        }

        return $this->render('security/login.html.twig', [
            'failed' => null !== $auth->getLastAuthenticationError(),
            'selfHosted' => DeploymentMode::SelfHosted === DeploymentMode::fromEnvironment(),
            'publicRegistration' => 'public' === $accounts->registration(),
            'recoveryEnabled' => $accounts->recovery(),
        ]);
    }

    #[Route('/health', name: 'health', methods: ['GET'])]
    public function health(Connection $db): Response
    {
        $db->fetchOne('SELECT 1');

        return new Response('OK');
    }
}
