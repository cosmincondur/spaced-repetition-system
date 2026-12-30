<?php

declare(strict_types=1);

namespace App\Hosted\Billing;

use App\DeploymentMode;

final class BillingConfig
{
    public function enabled(): bool
    {
        return DeploymentMode::Hosted === DeploymentMode::fromEnvironment()
            && '1' === getenv('RECALL_BILLING_ENABLED', true);
    }

    public function upgradeRecipient(): ?string
    {
        if (DeploymentMode::Hosted !== DeploymentMode::fromEnvironment() || $this->enabled()) {
            return null;
        }
        $recipient = getenv('RECALL_UPGRADE_EMAIL', true);

        return filter_var($recipient, FILTER_VALIDATE_EMAIL) ?: null;
    }

    public function live(): bool
    {
        return '1' === getenv('RECALL_BILLING_LIVE', true);
    }

    public function secretKey(): string
    {
        return $this->required('RECALL_STRIPE_SECRET_KEY', $this->live() ? '/^(sk|rk)_live_[A-Za-z0-9]+$/D' : '/^(sk|rk)_test_[A-Za-z0-9]+$/D');
    }

    public function webhookSecret(): string
    {
        return $this->required('RECALL_STRIPE_WEBHOOK_SECRET', '/^whsec_[A-Za-z0-9_]+$/D');
    }

    public function origin(): string
    {
        return $this->required('RECALL_PUBLIC_ORIGIN', '#^https://[a-zA-Z0-9.-]+(?::[0-9]+)?$#D');
    }

    public function price(Plan $plan): string
    {
        return match ($plan) {
            Plan::Plus => $this->required('RECALL_STRIPE_PRICE_PLUS', '/^price_[A-Za-z0-9]+$/D'),
            Plan::Pro => $this->required('RECALL_STRIPE_PRICE_PRO', '/^price_[A-Za-z0-9]+$/D'),
            Plan::Free => throw new \InvalidArgumentException('Free does not have a Stripe price.'),
        };
    }

    public function plan(string $price): ?Plan
    {
        return match ($price) {
            $this->price(Plan::Plus) => Plan::Plus,
            $this->price(Plan::Pro) => Plan::Pro,
            default => null,
        };
    }

    public function check(): void
    {
        if (!$this->enabled()) {
            return;
        }
        $this->origin();
        $this->secretKey();
        $this->webhookSecret();
        if ($this->price(Plan::Plus) === $this->price(Plan::Pro)) {
            throw new \RuntimeException('Managed Recall requires distinct Stripe price IDs.');
        }
    }

    private function required(string $name, string $pattern): string
    {
        $value = getenv($name, true);
        if (false === $value || !preg_match($pattern, $value)) {
            throw new \RuntimeException(sprintf('%s must be configured for managed billing.', $name));
        }

        return $value;
    }
}
