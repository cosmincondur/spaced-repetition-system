<?php

declare(strict_types=1);

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function __construct(string $environment, bool $debug)
    {
        if (DeploymentMode::Hosted === DeploymentMode::fromEnvironment()) {
            throw new \RuntimeException('Hosted mode requires account isolation and is unavailable in this release.');
        }

        parent::__construct($environment, $debug);
    }
}
