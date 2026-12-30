<?php

declare(strict_types=1);

use App\Controller\StudyController;
use App\DeploymentMode;
use App\Hosted\Billing\UpgradeRequestController;
use App\Hosted\Marketing\LandingController;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

return static function (RoutingConfigurator $routes): void {
    if (DeploymentMode::SelfHosted === DeploymentMode::fromEnvironment()) {
        $routes->add('review', '/')
            ->controller([StudyController::class, 'review'])
            ->defaults(['_recall_collection' => true])
            ->methods(['GET']);

        return;
    }

    $routes->add('hosted_landing', ['en' => '/', 'ro' => '/ro_RO'])
        ->controller(LandingController::class)
        ->methods(['GET']);
    $routes->add('hosted_pricing', ['en' => '/pricing', 'ro' => '/ro_RO/pricing'])
        ->controller(LandingController::class)
        ->defaults(['pricing' => true])
        ->methods(['GET']);
    $routes->add('hosted_upgrade_request', ['en' => '/pricing/request', 'ro' => '/ro_RO/pricing/request'])
        ->controller(UpgradeRequestController::class)
        ->methods(['POST']);
};
