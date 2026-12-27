<?php

declare(strict_types=1);

namespace App\Controller;

use App\Hosted\Accounts\AccountSettings;
use App\Hosted\Accounts\HostedAccounts;
use App\Hosted\Retention\RetentionSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

final class HostedAccountsController extends AbstractController
{
    public function __construct(
        private readonly AccountSettings $settings,
        private readonly HostedAccounts $accounts,
        #[Autowire(service: 'limiter.hosted_account_ip')] private readonly RateLimiterFactoryInterface $ipLimiter,
        #[Autowire(service: 'limiter.hosted_account_email')] private readonly RateLimiterFactoryInterface $emailLimiter,
    ) {
    }

    #[Route('/register', name: 'hosted_register', methods: ['GET', 'POST'])]
    #[IsCsrfTokenValid('hosted-register', methods: ['POST'])]
    public function register(Request $request, RetentionSettings $retention): Response
    {
        $mode = $this->settings->registration();
        if ('closed' === $mode) {
            throw $this->createNotFoundException();
        }
        if ($request->isMethod('POST')) {
            $this->withEmail($request, fn (string $email) => $this->accounts->requestRegistration($email, $request->request->getString('invite')));

            return $this->render('hosted/accounts/email_sent.html.twig');
        }

        return $this->render('hosted/accounts/email_form.html.twig', [
            'registration' => true,
            'invitationRequired' => 'invite' === $mode,
            'invitation' => $request->query->getString('invite'),
            'retentionEnabled' => $retention->enabled(),
        ]);
    }

    #[Route('/forgot-password', name: 'hosted_forgot_password', methods: ['GET', 'POST'])]
    #[IsCsrfTokenValid('hosted-forgot-password', methods: ['POST'])]
    public function forgotPassword(Request $request): Response
    {
        if (!$this->settings->recovery()) {
            throw $this->createNotFoundException();
        }
        if ($request->isMethod('POST')) {
            $this->withEmail($request, $this->accounts->requestReset(...));

            return $this->render('hosted/accounts/email_sent.html.twig');
        }

        return $this->render('hosted/accounts/email_form.html.twig', [
            'registration' => false,
            'invitationRequired' => false,
            'invitation' => '',
            'retentionEnabled' => false,
        ]);
    }

    #[Route('/verify-email/{token}', name: 'hosted_verify_email', requirements: ['token' => '[a-f0-9]{64}'], methods: ['GET', 'POST'])]
    #[IsCsrfTokenValid('hosted-verify-email', methods: ['POST'])]
    public function verify(Request $request, #[\SensitiveParameter] string $token): Response
    {
        if ('closed' === $this->settings->registration()) {
            throw $this->createNotFoundException();
        }

        return $this->passwordForm($request, true, fn (string $password): bool => $this->accounts->verify($token, $password));
    }

    #[Route('/reset-password/{token}', name: 'hosted_reset_password', requirements: ['token' => '[a-f0-9]{64}'], methods: ['GET', 'POST'])]
    #[IsCsrfTokenValid('hosted-reset-password', methods: ['POST'])]
    public function reset(Request $request, #[\SensitiveParameter] string $token): Response
    {
        if (!$this->settings->recovery()) {
            throw $this->createNotFoundException();
        }

        return $this->passwordForm($request, false, fn (string $password): bool => $this->accounts->reset($token, $password));
    }

    private function withEmail(Request $request, callable $send): void
    {
        $this->limitAddress($request);
        $email = HostedAccounts::email($request->request->getString('email'));
        if (null !== $email && $this->emailLimiter->create(hash('sha256', $email))->consume()->isAccepted()) {
            $send($email);
        }
    }

    private function limitAddress(Request $request): void
    {
        if (!$this->ipLimiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted()) {
            throw new TooManyRequestsHttpException(900);
        }
    }

    private function passwordForm(Request $request, bool $registration, callable $submit): Response
    {
        $error = null;
        if ($request->isMethod('POST')) {
            $this->limitAddress($request);
            $password = $request->request->getString('password');
            try {
                if ($password !== $request->request->getString('confirm_password')) {
                    throw new \DomainException('The passwords must match.');
                }
                if (!$submit($password)) {
                    throw new \DomainException('This link is invalid or has expired.');
                }

                return $this->redirectToRoute('login', status: 303);
            } catch (\DomainException $exception) {
                $error = $exception->getMessage();
            }
        }

        return $this->render('hosted/accounts/password_form.html.twig', [
            'registration' => $registration, 'error' => $error,
        ], new Response(status: $error ? 422 : 200));
    }
}
