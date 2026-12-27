<?php

declare(strict_types=1);

namespace App\Hosted\Billing;

interface StripeGateway
{
    public function createCustomer(string $accountId): string;

    public function createCheckout(string $customer, string $price, string $attempt, int $expiresAt): CheckoutSession;

    public function checkout(string $sessionId): CheckoutSession;

    public function portal(string $customer): string;

    public function subscription(string $subscriptionId): StripeSubscription;

    /** @return list<string> Active or potentially renewable subscriptions */
    public function activeSubscriptions(string $customer): array;

    public function setCancelAtPeriodEnd(string $subscriptionId, bool $cancel): void;
}
