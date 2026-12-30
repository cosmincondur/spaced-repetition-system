<?php

declare(strict_types=1);

namespace App\Hosted\Billing;

use App\Entity\User;
use App\Hosted\Accounts\AccountSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

final class UpgradeRequestController extends AbstractController
{
    public function __construct(
        #[AutowireServiceClosure('app.upgrade_mailer')] private readonly \Closure $mailer,
        #[Autowire(service: 'limiter.upgrade_request')] private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    #[IsCsrfTokenValid('upgrade-request')]
    public function __invoke(Request $request, BillingConfig $billing, AccountSettings $settings, CardQuota $quota): RedirectResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$user->canUseHostedAccount()) {
            throw $this->createAccessDeniedException();
        }
        $recipient = $billing->upgradeRecipient();
        $plan = Plan::tryFrom($request->request->getString('plan'));
        $current = $quota->planFor($user->getId());
        if (null === $recipient || null === $plan || $plan->limit() <= $current->limit()) {
            throw $this->createNotFoundException();
        }

        if (!$this->limiter->create($user->getId())->consume()->isAccepted()) {
            $this->addFlash('upgrade', 'limited');
        } else {
            $address = $user->getUserIdentifier();
            $message = (new Email())->from($settings->sender())->to($recipient)->replyTo($address)
                ->subject('Recall upgrade request: '.$plan->name)
                ->text("Account: $address\nCurrent plan: $current->name\nRequested plan: $plan->name ({$plan->monthlyUsd()} USD/month)\nNo payment or plan change was made.");
            try {
                ($this->mailer)()->send($message);
                $this->addFlash('upgrade', 'sent');
            } catch (TransportExceptionInterface|\RuntimeException) {
                $this->addFlash('upgrade', 'failed');
            }
        }

        return $this->redirectToRoute('hosted_pricing', ['_locale' => $request->getLocale()], 303);
    }
}
