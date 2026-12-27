<?php

declare(strict_types=1);

namespace App\Hosted\Billing;

use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

final readonly class BillingService
{
    private const CHECKOUT_LIFETIME = 7200;

    public function __construct(
        private Connection $db,
        private StripeGateway $stripe,
        private BillingConfig $config,
        private ClockInterface $clock,
    ) {
    }

    public function checkout(string $accountId, Plan $plan): string
    {
        $this->requireEnabled();
        $price = $this->config->price($plan);
        [$key, $reservedPrice, $expires] = $this->db->transactional(function () use ($accountId, $plan, $price): array {
            $this->lockActiveAccount($accountId);
            $this->db->executeStatement(
                'INSERT INTO billing_account (account_id) VALUES (?) ON CONFLICT (account_id) DO NOTHING',
                [$accountId],
            );
            $row = $this->account($accountId, forUpdate: true);
            if ($row['subscription_id'] && !StripeSubscription::terminal($row['subscription_status'])) {
                throw new \DomainException('Manage your existing subscription in the billing portal.');
            }
            $now = $this->clock->now()->getTimestamp();
            $ends = $row['checkout_started_at']
                ? (new \DateTimeImmutable($row['checkout_started_at']))->getTimestamp() + self::CHECKOUT_LIFETIME
                : 0;
            if ($row['checkout_key'] && $ends > $now) {
                if ($row['checkout_plan'] !== $plan->value) {
                    throw new \DomainException('Complete your open checkout or wait until it expires.');
                }

                return [$row['checkout_key'], $row['checkout_price'], $ends];
            }

            $key = Uuid::v7()->toRfc4122();
            $this->db->update('billing_account', [
                'checkout_key' => $key,
                'checkout_plan' => $plan->value,
                'checkout_price' => $price,
                'checkout_session_id' => null,
                'checkout_started_at' => gmdate(DATE_ATOM, $now),
            ], ['account_id' => $accountId]);

            return [$key, $price, $now + self::CHECKOUT_LIFETIME];
        });

        $customer = $this->customer($accountId, $key);
        $session = $this->db->transactional(function () use ($accountId, $customer, $key, $reservedPrice, $expires): CheckoutSession {
            $this->lockActiveAccount($accountId);
            $row = $this->account($accountId, forUpdate: true);
            if ($row['checkout_key'] !== $key) {
                throw new \DomainException('This checkout is closed. Check billing again shortly.');
            }
            if ($row['checkout_session_id']) {
                return $this->stripe->checkout($row['checkout_session_id']);
            }
            if ($this->stripe->activeSubscriptions($customer)) {
                throw new \DomainException('An existing subscription is waiting to synchronize. Check billing again shortly.');
            }
            $session = $this->stripe->createCheckout($customer, $reservedPrice, $key, $expires);
            $this->db->update('billing_account', ['checkout_session_id' => $session->id], [
                'account_id' => $accountId, 'checkout_key' => $key,
            ]);

            return $session;
        });
        if ('open' !== $session->status || !$session->url) {
            throw new \DomainException('This checkout is closed. Check billing again shortly.');
        }

        return $this->stripeUrl($session->url, 'checkout.stripe.com');
    }

    public function portal(string $accountId): string
    {
        $this->requireEnabled();

        return $this->db->transactional(function () use ($accountId): string {
            $this->lockActiveAccount($accountId);
            $row = $this->account($accountId);
            if (!$row || !$row['customer_id']) {
                throw new \DomainException('The billing portal is available after you start checkout.');
            }

            return $this->stripeUrl($this->stripe->portal($row['customer_id']), 'billing.stripe.com');
        });
    }

    public function setCancelAtPeriodEnd(string $accountId, bool $cancel): void
    {
        $this->db->transactional(function () use ($accountId, $cancel): void {
            $row = $this->account($accountId, forUpdate: true);
            if (!$row || !$row['customer_id']) {
                return;
            }
            $this->requireEnabled();
            $remote = $this->stripe->activeSubscriptions($row['customer_id']);
            if (count($remote) > 1) {
                throw new \DomainException('Multiple Stripe subscriptions require operator review.');
            }
            if ($remote) {
                $this->stripe->setCancelAtPeriodEnd($remote[0], $cancel);
                $this->refresh($row, $remote[0]);
            }
        });
    }

    public function hasCustomer(string $accountId): bool
    {
        return (bool) ($this->account($accountId)['customer_id'] ?? null);
    }

    public function synchronize(string $customer, ?string $subscriptionId = null): void
    {
        $this->db->transactional(function () use ($customer, $subscriptionId): void {
            $row = $this->db->fetchAssociative('SELECT * FROM billing_account WHERE customer_id=? FOR UPDATE', [$customer]);
            if (!$row) {
                return;
            }
            if (!$subscriptionId) {
                $remote = $this->stripe->activeSubscriptions($customer);
                if (count($remote) > 1) {
                    throw new \DomainException('Multiple Stripe subscriptions require operator review.');
                }
                $subscriptionId = $remote[0] ?? $row['subscription_id'];
            }
            if ($subscriptionId) {
                $this->refresh($row, $subscriptionId);
            }
        });
    }

    private function refresh(array $row, string $subscriptionId): void
    {
        $current = $this->stripe->subscription($subscriptionId);
        if ($current->customer !== $row['customer_id']) {
            throw new \DomainException('Stripe customer mismatch.');
        }
        if ($row['subscription_id'] && $row['subscription_id'] !== $current->id) {
            if (StripeSubscription::terminal($current->status)) {
                return;
            }
            $previous = $this->stripe->subscription($row['subscription_id']);
            if (!StripeSubscription::terminal($previous->status)) {
                throw new \DomainException('Multiple Stripe subscriptions require operator review.');
            }
        }
        $data = [
            'subscription_id' => $current->id,
            'subscription_status' => $current->status,
            'cancel_at_period_end' => $current->cancelAtPeriodEnd ? 'true' : 'false',
        ];
        if ($row['subscription_id'] !== $current->id) {
            $data += ['checkout_key' => null, 'checkout_plan' => null, 'checkout_price' => null,
                'checkout_session_id' => null, 'checkout_started_at' => null];
        }
        $now = $this->clock->now()->getTimestamp();
        $previousEnd = $row['access_until'] ? (new \DateTimeImmutable($row['access_until']))->getTimestamp() : 0;
        $previousPlan = $row['paid_plan'] ? Plan::from($row['paid_plan']) : Plan::Free;
        if ('active' === $current->status && $current->invoicePaid && $current->plan && $current->periodEnd > $now
            && ($previousEnd <= $now || $current->plan->limit() >= $previousPlan->limit())) {
            $data += ['paid_plan' => $current->plan->value, 'access_until' => gmdate(DATE_ATOM, $current->periodEnd)];
        }
        $this->db->update('billing_account', $data, ['account_id' => $row['account_id']]);
    }

    private function customer(string $accountId, string $attempt): string
    {
        return $this->db->transactional(function () use ($accountId, $attempt): string {
            $this->lockActiveAccount($accountId);
            $row = $this->account($accountId, forUpdate: true);
            if ($row['checkout_key'] !== $attempt) {
                throw new \DomainException('This checkout is closed. Check billing again shortly.');
            }
            if ($row['customer_id']) {
                return $row['customer_id'];
            }
            $customer = $this->stripe->createCustomer($accountId);
            $this->db->update('billing_account', ['customer_id' => $customer], ['account_id' => $accountId]);

            return $customer;
        });
    }

    private function lockActiveAccount(string $accountId): void
    {
        $this->db->fetchOne('SELECT pg_advisory_xact_lock(hashtextextended(?::uuid::text, 73510))', [$accountId]);
        if (!$this->db->fetchOne(
            'SELECT id FROM app_user WHERE id=? AND NOT is_owner AND email_verified_at IS NOT NULL AND disabled_at IS NULL FOR UPDATE',
            [$accountId],
        )) {
            throw new \DomainException('Billing requires an active verified account.');
        }
    }

    private function account(string $accountId, bool $forUpdate = false): array|false
    {
        return $this->db->fetchAssociative(
            'SELECT * FROM billing_account WHERE account_id=?'.($forUpdate ? ' FOR UPDATE' : ''),
            [$accountId],
        );
    }

    private function requireEnabled(): void
    {
        if (!$this->config->enabled()) {
            throw new \DomainException('Managed billing is closed.');
        }
    }

    private function stripeUrl(string $url, string $host): string
    {
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || parse_url($url, PHP_URL_HOST) !== $host
            || null !== parse_url($url, PHP_URL_USER) || null !== parse_url($url, PHP_URL_PORT)) {
            throw new \UnexpectedValueException('Stripe returned an unexpected redirect URL.');
        }

        return $url;
    }
}
