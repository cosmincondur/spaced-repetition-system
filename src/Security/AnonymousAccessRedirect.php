<?php

declare(strict_types=1);

namespace App\Security;

use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Redirects a denied anonymous request to the login page without starting a session.
 *
 * Symfony's security exception listener saves the requested URL in the session as the
 * post-login target path before redirecting, which creates one session file per
 * unauthenticated request (kept for the 30-day session lifetime). Both authenticators
 * here use always_use_default_target_path, so that stored path is never read; skipping
 * it removes an unauthenticated disk/inode fill-up vector on var/sessions.
 *
 * Runs just before the two-factor bundle's exception listener (priority 2) and the
 * firewall's (priority 1). Requests in the two-factor flow and fully authenticated
 * requests are left to the default handling.
 */
final readonly class AnonymousAccessRedirect
{
    public function __construct(
        private UrlGeneratorInterface $urls,
        private TokenStorageInterface $tokens,
        private AuthorizationCheckerInterface $authorization,
    ) {
    }

    #[AsEventListener(priority: 3)]
    public function onKernelException(ExceptionEvent $event): void
    {
        if ($event->hasResponse()) {
            return;
        }
        $exception = $event->getThrowable();
        do {
            if ($exception instanceof AccessDeniedException) {
                $this->redirectUnlessAuthenticated($event);

                return;
            }
        } while (null !== $exception = $exception->getPrevious());
    }

    private function redirectUnlessAuthenticated(ExceptionEvent $event): void
    {
        $token = $this->tokens->getToken();
        if ($token instanceof TwoFactorTokenInterface || $this->authorization->isGranted('IS_AUTHENTICATED_FULLY')) {
            return;
        }

        // AuthenticationRedirects rewrites the entry point's POST redirects to 303 for
        // the login route; keep that behaviour here, where the URL is already relative.
        $status = $event->getRequest()->isMethod('POST') ? Response::HTTP_SEE_OTHER : Response::HTTP_FOUND;
        $event->setResponse(new RedirectResponse($this->urls->generate('login'), $status));
        $event->allowCustomResponseCode();
        $event->stopPropagation();
    }
}
