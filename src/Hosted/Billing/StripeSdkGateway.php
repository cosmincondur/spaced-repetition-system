<?php

declare(strict_types=1);

namespace App\Hosted\Billing;

use Stripe\ApiRequestor;
use Stripe\Checkout\Session;
use Stripe\HttpClient\CurlClient;
use Stripe\Invoice;
use Stripe\StripeClient;

final class StripeSdkGateway implements StripeGateway
{
    private ?StripeClient $client = null;

    public function __construct(private readonly BillingConfig $config)
    {
    }

    private function client(): StripeClient
    {
        if (null === $this->client) {
            $http = new CurlClient();
            $http->setConnectTimeout(5);
            $http->setTimeout(12);
            ApiRequestor::setHttpClient($http);
            $this->client = new StripeClient($this->config->secretKey());
        }

        return $this->client;
    }

    public function createCustomer(string $accountId): string
    {
        return $this->client()->customers->create([
            'metadata' => ['recall_account' => $accountId],
        ], ['idempotency_key' => 'recall-customer-'.$accountId])->id;
    }

    public function createCheckout(string $customer, string $price, string $attempt, int $expiresAt): CheckoutSession
    {
        $session = $this->client()->checkout->sessions->create([
            'customer' => $customer,
            'mode' => 'subscription',
            'line_items' => [['price' => $price, 'quantity' => 1]],
            'expires_at' => $expiresAt,
            'success_url' => $this->config->origin().'/billing?checkout=returned',
            'cancel_url' => $this->config->origin().'/billing',
        ], ['idempotency_key' => 'recall-checkout-'.$attempt]);

        return $this->checkoutResult($session);
    }

    public function checkout(string $sessionId): CheckoutSession
    {
        return $this->checkoutResult($this->client()->checkout->sessions->retrieve($sessionId));
    }

    private function checkoutResult(Session $session): CheckoutSession
    {
        return new CheckoutSession($session->id, $session->status ?? '', $session->url);
    }

    public function portal(string $customer): string
    {
        return $this->client()->billingPortal->sessions->create([
            'customer' => $customer,
            'return_url' => $this->config->origin().'/billing',
        ])->url;
    }

    public function subscription(string $subscriptionId): StripeSubscription
    {
        $subscription = $this->client()->subscriptions->retrieve($subscriptionId, ['expand' => ['latest_invoice']]);
        $items = $subscription->items->data;
        $item = 1 === count($items) && !$subscription->items->has_more ? $items[0] : null;
        $invoice = $subscription->latest_invoice;

        return new StripeSubscription(
            $subscription->id,
            $subscription->customer,
            $subscription->status,
            null === $item ? null : $this->config->plan($item->price->id),
            $item?->current_period_end,
            $invoice instanceof Invoice && 'paid' === $invoice->status,
            $subscription->cancel_at_period_end,
        );
    }

    public function activeSubscriptions(string $customer): array
    {
        $subscriptions = $this->client()->subscriptions->all(['customer' => $customer, 'status' => 'all', 'limit' => 100]);
        $active = [];
        foreach ($subscriptions->autoPagingIterator() as $subscription) {
            if (!StripeSubscription::terminal($subscription->status)) {
                $active[] = $subscription->id;
                if (count($active) > 1) {
                    break;
                }
            }
        }

        return $active;
    }

    public function setCancelAtPeriodEnd(string $subscriptionId, bool $cancel): void
    {
        $this->client()->subscriptions->update($subscriptionId, ['cancel_at_period_end' => $cancel]);
    }
}
