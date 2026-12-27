<?php

declare(strict_types=1);

namespace App\Tests;

use App\DeploymentMode;
use App\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DeploymentModeTest extends TestCase
{
    #[DataProvider('settings')]
    public function testKernelValidatesDeploymentModeBeforeBoot(?string $setting, ?DeploymentMode $mode): void
    {
        $previous = getenv('RECALL_DEPLOYMENT_MODE', true);
        putenv(null === $setting ? 'RECALL_DEPLOYMENT_MODE' : 'RECALL_DEPLOYMENT_MODE='.$setting);

        try {
            if (null === $mode) {
                $this->expectException(\RuntimeException::class);
                $this->expectExceptionMessage('RECALL_DEPLOYMENT_MODE must be self-hosted or hosted.');
            }

            new Kernel('test', false);
            self::assertSame($mode, DeploymentMode::fromEnvironment());
        } finally {
            putenv(false === $previous ? 'RECALL_DEPLOYMENT_MODE' : 'RECALL_DEPLOYMENT_MODE='.$previous);
        }
    }

    public static function settings(): iterable
    {
        yield 'unset' => [null, DeploymentMode::SelfHosted];
        yield 'explicit self-hosted' => ['self-hosted', DeploymentMode::SelfHosted];
        yield 'hosted' => ['hosted', DeploymentMode::Hosted];
        yield 'misspelled' => ['selfhosted', null];
        yield 'empty' => ['', null];
    }
}
