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
    public function testKernelValidatesDeploymentModeBeforeBoot(?string $setting, ?string $error): void
    {
        $previous = getenv('RECALL_DEPLOYMENT_MODE', true);
        putenv(null === $setting ? 'RECALL_DEPLOYMENT_MODE' : 'RECALL_DEPLOYMENT_MODE='.$setting);

        try {
            if (null !== $error) {
                $this->expectException(\RuntimeException::class);
                $this->expectExceptionMessage($error);
            }

            new Kernel('test', false);
            self::assertSame(DeploymentMode::SelfHosted, DeploymentMode::fromEnvironment());
        } finally {
            putenv(false === $previous ? 'RECALL_DEPLOYMENT_MODE' : 'RECALL_DEPLOYMENT_MODE='.$previous);
        }
    }

    public static function settings(): iterable
    {
        yield 'unset' => [null, null];
        yield 'explicit self-hosted' => ['self-hosted', null];
        yield 'hosted' => ['hosted', 'Hosted mode requires account isolation'];
        yield 'misspelled' => ['selfhosted', 'RECALL_DEPLOYMENT_MODE must be self-hosted or hosted.'];
        yield 'empty' => ['', 'RECALL_DEPLOYMENT_MODE must be self-hosted or hosted.'];
    }
}
