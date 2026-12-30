<?php

declare(strict_types=1);

namespace App\Hosted\Marketing;

use App\DeploymentMode;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class HostedLanguage
{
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

        $session = $request->getSession();
        if ($page && 'ro' === $request->getLocale()) {
            $session->set('recall_language', 'ro');

            return;
        }

        $english = $page && 'en' === $request->query->get('lang');
        if ($english) {
            $session->set('recall_language', 'en');
        }
        $default = 'RO' === $request->headers->get('CF-IPCountry') ? 'ro' : 'en';
        $language = $session->get('recall_language', $default);
        if (!$page) {
            $request->setLocale($language);

            return;
        }
        if ($english || 'ro' === $language) {
            $url = $this->urls->generate($route, ['_locale' => $language]);
            $query = $request->query->all();
            unset($query['lang']);
            $event->setResponse(new RedirectResponse($url.($query ? '?'.http_build_query($query) : '')));
        }
    }
}
