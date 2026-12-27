<?php

declare(strict_types=1);

namespace App\Controller;

use App\Hosted\Billing\BillingConfig;
use App\Hosted\Billing\BillingInbox;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class StripeWebhookController extends AbstractController
{
    #[Route('/billing/webhook', name: 'billing_webhook', methods: ['POST'])]
    public function receive(Request $request, BillingConfig $config, BillingInbox $inbox): Response
    {
        if (!$config->enabled()) {
            throw $this->createNotFoundException();
        }
        $body = $request->getContent();
        if ('' === $body || strlen($body) > 1024 * 1024) {
            return new Response(status: Response::HTTP_BAD_REQUEST);
        }
        try {
            $event = Webhook::constructEvent($body, $request->headers->get('Stripe-Signature', ''), $config->webhookSecret());
        } catch (SignatureVerificationException|\UnexpectedValueException) {
            return new Response(status: Response::HTTP_BAD_REQUEST);
        }
        if ($event->livemode !== $config->live()) {
            return new Response(status: Response::HTTP_BAD_REQUEST);
        }

        $inbox->accept($event->toArray());

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
