<?php

declare(strict_types=1);

namespace App\Hosted\Marketing;

use App\DeploymentMode;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class HostedLanguage
{
    private const COOKIE = 'recall_language';

    public function __construct(private UrlGeneratorInterface $urls)
    {
    }

    #[AsEventListener(priority: 10)]
    public function choose(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || DeploymentMode::Hosted !== DeploymentMode::fromEnvironment()) {
            return;
        }
        $request = $event->getRequest();
        $route = $request->attributes->get('_route');
        $page = in_array($route, ['hosted_landing', 'hosted_pricing'], true);
        if (!$page && !in_array($route, ['login', 'hosted_register', 'hosted_verify_email', 'hosted_forgot_password', 'hosted_reset_password'], true)) {
            return;
        }

        // Keep anonymous landing visits out of server-side session storage.
        $choice = $request->cookies->get(self::COOKIE);
        $default = 'RO' === $request->headers->get('CF-IPCountry') ? 'ro' : 'en';
        $language = in_array($choice, ['ro', 'en'], true) ? $choice : $default;
        if (!$page) {
            $request->setLocale($language);

            return;
        }
        if ('ro' === $request->getLocale()) {
            if ('ro' !== $choice) {
                $request->attributes->set('_remember_language', 'ro');
            }

            return;
        }
        $english = 'en' === $request->query->get('lang');
        if ($english) {
            $language = 'en';
            $request->attributes->set('_remember_language', 'en');
        }
        if ($english || 'ro' === $language) {
            $url = $this->urls->generate($route, ['_locale' => $language]);
            $query = $request->query->all();
            unset($query['lang']);
            $event->setResponse(new RedirectResponse($url.($query ? '?'.http_build_query($query) : '')));
        }
    }

    #[AsEventListener]
    public function remember(ResponseEvent $event): void
    {
        $language = $event->getRequest()->attributes->get('_remember_language');
        if ($event->isMainRequest() && null !== $language) {
            $event->getResponse()->headers->setCookie(Cookie::create(self::COOKIE, $language)->withSecure(true));
        }
    }
}
