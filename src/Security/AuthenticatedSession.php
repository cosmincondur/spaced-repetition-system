<?php

declare(strict_types=1);

namespace App\Security;

use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvent;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvents;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

final readonly class AuthenticatedSession
{
    public const LIFETIME = 30 * 86400;
    private const EXPIRES = '_recall_authenticated_until';

    public function __construct(private ClockInterface $clock)
    {
    }

    #[AsEventListener(event: TwoFactorAuthenticationEvents::COMPLETE)]
    public function onVerified(TwoFactorAuthenticationEvent $event): void
    {
        $request = $event->getRequest();
        $expires = $this->clock->now()->getTimestamp() + self::LIFETIME;
        $request->getSession()->set(self::EXPIRES, $expires);
        $request->attributes->set(self::EXPIRES, $expires);
    }

    // Symfony rotates the session ID on login and writes the cookie at priority -1000.
    #[AsEventListener(priority: -1100)]
    public function persistVerifiedCookie(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$request->attributes->has(self::EXPIRES)) {
            return;
        }

        $headers = $event->getResponse()->headers;
        foreach ($headers->getCookies() as $cookie) {
            if ($cookie->getName() === $request->getSession()->getName() && !$cookie->isCleared()) {
                $headers->setCookie($cookie->withExpires($request->attributes->getInt(self::EXPIRES)));
            }
        }
    }

    // Enforce the same fixed deadline before the firewall restores the user.
    #[AsEventListener(priority: 16)]
    public function expire(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$request->hasPreviousSession()) {
            return;
        }

        $session = $request->getSession();
        $expires = $session->get(self::EXPIRES);
        if (null !== $expires && $expires <= $this->clock->now()->getTimestamp()) {
            $session->invalidate();
        }
    }
}
