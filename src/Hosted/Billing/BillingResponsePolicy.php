<?php

declare(strict_types=1);

namespace App\Hosted\Billing;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

final readonly class BillingResponsePolicy
{
    public function __construct(private BillingConfig $config)
    {
    }

    #[AsEventListener(priority: -1)]
    public function allowStripeFormRedirects(ResponseEvent $event): void
    {
        if ('billing' !== $event->getRequest()->attributes->get('_route') || !$this->config->enabled()) {
            return;
        }
        $headers = $event->getResponse()->headers;
        $policy = $headers->get('Content-Security-Policy');
        if (null !== $policy) {
            $headers->set('Content-Security-Policy', str_replace(
                "form-action 'self';",
                "form-action 'self' https://checkout.stripe.com https://billing.stripe.com;",
                $policy,
            ));
        }
    }
}
