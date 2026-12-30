<?php

declare(strict_types=1);

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

final class Kernel extends BaseKernel
{
    use MicroKernelTrait {
        getCacheDir as private baseCacheDir;
    }

    private readonly DeploymentMode $mode;

    // The production image precompiles assets in self-hosted mode. Each mode has its own route cache.
    public function getCacheDir(): string
    {
        return $this->baseCacheDir().'-'.$this->mode->value;
    }

    protected function getContainerClass(): string
    {
        return parent::getContainerClass().$this->mode->name;
    }

    public function __construct(string $environment, bool $debug)
    {
        $this->mode = DeploymentMode::fromEnvironment();
        parent::__construct($environment, $debug);
    }
}
