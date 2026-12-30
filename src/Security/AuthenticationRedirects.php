<?php

declare(strict_types=1);

namespace App\Security;

use App\DeploymentMode;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Authorization\AccessDeniedHandlerInterface;

final class AuthenticationRedirects implements AccessDeniedHandlerInterface
{
    public function __construct(
        private UrlGeneratorInterface $urls,
        private AuthorizationCheckerInterface $authorization,
    ) {
    }

    #[AsEventListener]
    public function onResponse(ResponseEvent $event): void
    {
        $response = $event->getResponse();
        if (!$response instanceof RedirectResponse || $response->getStatusCode() !== Response::HTTP_FOUND) {
            return;
        }

        // Security generates absolute URLs. Keep the browser's HTTPS origin behind a TLS proxy.
        $request = $event->getRequest();
        $origin = $request->getSchemeAndHttpHost();
        foreach (['login', 'two_factor', DeploymentMode::reviewRoute()] as $route) {
            $path = $this->urls->generate($route);
            if ($response->getTargetUrl() === $origin.$path) {
                $response->setTargetUrl($path);
                if ($request->isMethod('POST')) {
                    $response->setStatusCode(Response::HTTP_SEE_OTHER);
                }

                return;
            }
        }
    }

    public function handle(Request $request, AccessDeniedException $accessDeniedException): ?Response
    {
        // An old verification page can be submitted after this session has completed 2FA.
        if (in_array($request->attributes->get('_route'), ['two_factor', 'two_factor_check'], true)
            && $this->authorization->isGranted('IS_AUTHENTICATED_FULLY')) {
            return new RedirectResponse($this->urls->generate(DeploymentMode::reviewRoute()), Response::HTTP_SEE_OTHER);
        }

        return null;
    }
}
