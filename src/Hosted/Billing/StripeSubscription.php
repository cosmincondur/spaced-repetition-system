<?php

declare(strict_types=1);

namespace App\Hosted\Billing;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class StripeSubscription
{
    public function __construct(
        public string $id,
        public string $customer,
        public string $status,
        public ?Plan $plan,
        public ?int $periodEnd,
        public bool $invoicePaid,
        public bool $cancelAtPeriodEnd,
    ) {
    }

    public static function terminal(?string $status): bool
    {
        return in_array($status, ['canceled', 'incomplete_expired'], true);
    }
}
