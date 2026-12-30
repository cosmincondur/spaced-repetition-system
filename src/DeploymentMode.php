<?php

declare(strict_types=1);

namespace App;

enum DeploymentMode: string
{
    case SelfHosted = 'self-hosted';
    case Hosted = 'hosted';

    public static function reviewRoute(): string
    {
        return self::Hosted === self::fromEnvironment() ? 'hosted_review' : 'review';
    }

    public static function fromEnvironment(): self
    {
        $mode = getenv('RECALL_DEPLOYMENT_MODE', true);
        if (false === $mode) {
            return self::SelfHosted;
        }

        return self::tryFrom($mode)
            ?? throw new \RuntimeException('RECALL_DEPLOYMENT_MODE must be self-hosted or hosted.');
    }
}
