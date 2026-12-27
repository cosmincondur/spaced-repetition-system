<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final readonly class CollectionRequestScope
{
    public function __construct(private CollectionScope $scope, private Security $security)
    {
    }

    #[AsEventListener(priority: -10001)]
    public function scopeController(ControllerArgumentsEvent $event): void
    {
        if (!$event->getRequest()->attributes->getBoolean('_recall_collection')) {
            return;
        }
        $user = $this->security->getUser();
        if (!$user instanceof User || !$this->security->isGranted('IS_AUTHENTICATED_FULLY')) {
            throw new AccessDeniedHttpException();
        }
        $controller = $event->getController();
        $event->setController(
            fn (...$arguments) => $this->scope->run($user->getId(), fn () => $controller(...$arguments)),
            $event->getAttributes('*'),
        );
    }
}
