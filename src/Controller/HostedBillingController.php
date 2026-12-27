<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Hosted\Billing\BillingConfig;
use App\Hosted\Billing\BillingService;
use App\Hosted\Billing\CardQuota;
use App\Hosted\Billing\Plan;
use Stripe\Exception\ApiErrorException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

final class HostedBillingController extends AbstractController
{
    public function __construct(private readonly BillingConfig $config, private readonly BillingService $billing)
    {
    }

    #[Route('/billing', name: 'billing', methods: ['GET'])]
    public function index(Request $request, CardQuota $quota): Response
    {
        $accountId = $this->accountId();

        return $this->render('hosted/billing/index.html.twig', [
            'plan' => $quota->planFor($accountId),
            'hasCustomer' => $this->billing->hasCustomer($accountId),
            'returned' => 'returned' === $request->query->get('checkout'),
            'plus' => Plan::Plus,
            'pro' => Plan::Pro,
        ]);
    }

    #[Route('/billing/checkout', name: 'billing_checkout', methods: ['POST'])]
    #[IsCsrfTokenValid('billing-checkout')]
    public function checkout(Request $request): RedirectResponse
    {
        $accountId = $this->accountId();
        $plan = Plan::tryFrom($request->request->getString('plan'));
        if (null === $plan || Plan::Free === $plan) {
            throw $this->createNotFoundException();
        }

        return $this->redirectToStripe(fn () => $this->billing->checkout($accountId, $plan));
    }

    #[Route('/billing/portal', name: 'billing_portal', methods: ['POST'])]
    #[IsCsrfTokenValid('billing-portal')]
    public function portal(): RedirectResponse
    {
        $accountId = $this->accountId();

        return $this->redirectToStripe(fn () => $this->billing->portal($accountId));
    }

    private function accountId(): string
    {
        if (!$this->config->enabled()) {
            throw $this->createNotFoundException();
        }
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user->getId();
    }

    private function redirectToStripe(callable $url): RedirectResponse
    {
        try {
            return $this->redirect($url(), Response::HTTP_SEE_OTHER);
        } catch (\DomainException $error) {
            $this->addFlash('error', $error->getMessage());
        } catch (ApiErrorException|\UnexpectedValueException) {
            $this->addFlash('error', 'Billing is temporarily unavailable. Try again shortly.');
        }

        return $this->redirectToRoute('billing', status: Response::HTTP_SEE_OTHER);
    }
}
