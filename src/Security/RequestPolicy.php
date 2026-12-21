<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

final class RequestPolicy
{
    public function __construct(private RateLimiterFactoryInterface $factorLimiter) {}

    #[AsEventListener(priority: 12)]
    public function throttle(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if ('two_factor_check' === $request->attributes->get('_route')
            && !$this->factorLimiter->create($request->getClientIp())->consume()->isAccepted()) {
            throw new TooManyRequestsHttpException(60);
        }
    }

    #[AsEventListener]
    public function protect(ResponseEvent $event): void
    {
        $headers = $event->getResponse()->headers;
        $headers->set('Referrer-Policy', 'no-referrer');
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('Cache-Control', 'private, no-store');
        $headers->set('X-Frame-Options', 'DENY');
        $headers->set('Content-Security-Policy', "default-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'; object-src 'none'; style-src 'self' 'nonce-".$event->getRequest()->attributes->get('nonce')."'; script-src 'self' 'nonce-".$event->getRequest()->attributes->get('nonce')."'");
    }

    #[AsEventListener(priority: 100)]
    public function nonce(RequestEvent $event): void
    {
        $event->getRequest()->attributes->set('nonce', base64_encode(random_bytes(18)));
    }
}
