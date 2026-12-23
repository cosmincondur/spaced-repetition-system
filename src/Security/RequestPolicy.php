<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Psr\Log\LoggerInterface;
use Scheb\TwoFactorBundle\Security\Http\Authenticator\Passport\Credentials\TwoFactorCodeCredentials;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;

final class RequestPolicy
{
    public function __construct(
        private RateLimiterFactoryInterface $factorLimiter,
        private RateLimiterFactoryInterface $factorAccountLimiter,
        private LoggerInterface $logger,
        private bool $requireHttpsProxy,
    ) {
    }

    // Check the proxy before session initialization, rate limiting and authentication.
    #[AsEventListener(priority: 160)]
    public function checkProxy(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$this->requireHttpsProxy || !$event->isMainRequest() || '/health' === $request->getPathInfo()) {
            return;
        }

        $peer = $request->server->get('REMOTE_ADDR');
        if (!$request->isFromTrustedProxy() || !$request->isSecure() || $peer === $request->getClientIp()) {
            $this->logger->error('Check TRUSTED_PROXIES, X-Forwarded-Proto and X-Forwarded-For', ['peer' => $peer]);
            $event->setResponse(new Response('Service unavailable.', Response::HTTP_SERVICE_UNAVAILABLE));
        }
    }

    #[AsEventListener(priority: 12)]
    public function throttle(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if ('two_factor_check' === $request->attributes->get('_route')
            && !$this->factorLimiter->create($request->getClientIp())->consume()->isAccepted()) {
            $this->logFailure($request, 'ip_limit');
            throw new TooManyRequestsHttpException(60);
        }
    }

    // After CSRF (512), before Scheb checks recovery codes (16) and TOTP (0).
    #[AsEventListener(priority: 128)]
    public function throttleAccount(CheckPassportEvent $event): void
    {
        $passport = $event->getPassport();
        if (!$passport->hasBadge(TwoFactorCodeCredentials::class)) {
            return;
        }

        $owner = $passport->getUser();
        if (!$owner instanceof User || !$this->factorAccountLimiter->create($owner->getId())->consume()->isAccepted()) {
            throw new TooManyLoginAttemptsAuthenticationException(1);
        }
    }

    #[AsEventListener]
    public function onLoginFailure(LoginFailureEvent $event): void
    {
        $this->logFailure($event->getRequest(), $event->getException()::class);
    }

    private function logFailure(Request $request, string $reason): void
    {
        $this->logger->warning('Sign-in failed', [
            'stage' => 'two_factor_check' === $request->attributes->get('_route') ? '2fa' : 'password',
            'ip' => $request->getClientIp(),
            'reason' => $reason,
        ]);
    }

    #[AsEventListener]
    public function protect(ResponseEvent $event): void
    {
        $headers = $event->getResponse()->headers;
        $headers->set('Referrer-Policy', 'login' === $event->getRequest()->attributes->get('_route') ? 'same-origin' : 'no-referrer');
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('Cache-Control', 'private, no-store');
        $headers->set('X-Frame-Options', 'DENY');
        $nonce = $event->getRequest()->attributes->get('nonce');
        $headers->set('Content-Security-Policy', "default-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'; object-src 'none'; style-src 'self' 'nonce-{$nonce}'; script-src 'self' 'nonce-{$nonce}'");
    }

    #[AsEventListener(priority: 100)]
    public function nonce(RequestEvent $event): void
    {
        $event->getRequest()->attributes->set('nonce', base64_encode(random_bytes(18)));
    }
}
