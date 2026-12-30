<?php

declare(strict_types=1);

namespace App\Hosted\Accounts;

use App\DeploymentMode;
use App\Entity\User;
use App\Hosted\Billing\Plan;
use Doctrine\DBAL\Connection;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\DisabledException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Event\CheckRefreshedUserEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

final readonly class AccountAuthentication implements UserCheckerInterface
{
    public function __construct(private Connection $db, private TokenStorageInterface $tokens, private UrlGeneratorInterface $urls)
    {
    }

    public function checkPreAuth(UserInterface $user): void
    {
        // Check account state after password verification so failures share the same login response.
    }

    public function checkPostAuth(UserInterface $user, ?TokenInterface $token = null): void
    {
        $allowed = $user instanceof User && match (DeploymentMode::fromEnvironment()) {
            DeploymentMode::SelfHosted => $user->isOwner(),
            DeploymentMode::Hosted => $user->canUseHostedAccount(),
        };
        if (!$allowed) {
            throw new DisabledException('This account is unavailable.');
        }
    }

    #[AsEventListener(dispatcher: 'security.event_dispatcher.main')]
    public function onRefresh(CheckRefreshedUserEvent $event): void
    {
        if (DeploymentMode::Hosted !== DeploymentMode::fromEnvironment()) {
            return;
        }
        $previous = $event->getOriginalUser();
        $current = $event->getRefreshedUser();
        if (!$previous instanceof User || !$current instanceof User || !$current->canUseHostedAccount()
            || $previous->getSessionVersion() !== $current->getSessionVersion()) {
            $event->setUserChanged(true);
        }
    }

    #[AsEventListener(dispatcher: 'security.event_dispatcher.main')]
    public function afterLogin(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if (DeploymentMode::Hosted !== DeploymentMode::fromEnvironment() || !$user instanceof User
            || $event->getAuthenticatedToken() instanceof TwoFactorTokenInterface) {
            return;
        }
        $recorded = $this->db->executeStatement(<<<'SQL'
            UPDATE app_user SET last_login_at=CURRENT_TIMESTAMP
            WHERE id=? AND NOT is_owner AND email_verified_at IS NOT NULL AND disabled_at IS NULL AND session_version=?
            SQL, [$user->getId(), $user->getSessionVersion()]);
        if (!$recorded) {
            $this->tokens->setToken(null);
            $event->getRequest()->getSession()->invalidate();
            $event->setResponse(new RedirectResponse('/login', 303));

            return;
        }
        $request = $event->getRequest();
        $target = Plan::tryFrom($request->request->getString('upgrade'));
        if (null !== $target && Plan::Free !== $target) {
            $event->setResponse(new RedirectResponse($this->urls->generate('hosted_pricing', [
                '_locale' => $request->getLocale(),
                '_fragment' => $target->value,
            ]), 303));

            return;
        }
        $event->setResponse(new RedirectResponse($this->urls->generate(DeploymentMode::reviewRoute()), 303));
    }
}
