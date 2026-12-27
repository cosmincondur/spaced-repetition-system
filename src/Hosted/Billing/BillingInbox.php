<?php

declare(strict_types=1);

namespace App\Hosted\Billing;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

final readonly class BillingInbox
{
    private const MAX_ATTEMPTS = 10;

    public function __construct(private Connection $db, private BillingService $billing, private LoggerInterface $logger)
    {
    }

    public function accept(array $event): void
    {
        $object = $event['data']['object'] ?? [];
        $subscription = match ($event['type'] ?? '') {
            'checkout.session.completed', 'checkout.session.async_payment_succeeded' => $object['subscription'] ?? null,
            'customer.subscription.created', 'customer.subscription.updated', 'customer.subscription.deleted' => $object['id'] ?? null,
            'invoice.paid', 'invoice.payment_failed' => $object['parent']['subscription_details']['subscription'] ?? $object['subscription'] ?? null,
            default => null,
        };
        $id = $event['id'] ?? null;
        $customer = $object['customer'] ?? null;
        if (!$this->hasPrefix($id, 'evt_') || !$this->hasPrefix($customer, 'cus_') || !$this->hasPrefix($subscription, 'sub_')) {
            return;
        }
        $this->db->executeStatement(
            'INSERT INTO billing_event (id, customer_id, subscription_id) VALUES (?, ?, ?) ON CONFLICT (id) DO NOTHING',
            [$id, $customer, $subscription],
        );
    }

    private function hasPrefix(mixed $value, string $prefix): bool
    {
        return is_string($value) && strlen($value) <= 255 && preg_match('/^'.$prefix.'[a-zA-Z0-9_]+$/D', $value);
    }

    public function processOne(): bool
    {
        return $this->db->transactional(function (): bool {
            $event = $this->db->fetchAssociative(<<<'SQL'
                SELECT id, customer_id, subscription_id, attempts
                FROM billing_event
                WHERE processed_at IS NULL AND next_attempt_at <= now() AND attempts < ?
                ORDER BY next_attempt_at, id
                LIMIT 1 FOR UPDATE SKIP LOCKED
                SQL, [self::MAX_ATTEMPTS]);
            if (!$event) {
                return false;
            }
            try {
                $this->billing->synchronize($event['customer_id'], $event['subscription_id']);
                $this->db->update('billing_event', ['processed_at' => 'now', 'last_error' => null], ['id' => $event['id']]);
            } catch (\Throwable $error) {
                $attempts = $event['attempts'] + 1;
                $category = $error instanceof \DomainException ? 'operator_review' : 'retryable_failure';
                $this->db->executeStatement(<<<'SQL'
                    UPDATE billing_event SET attempts=?, next_attempt_at=now() + (? * interval '1 second'), last_error=?
                    WHERE id=?
                    SQL, [$attempts, min(3600, 30 * (2 ** $attempts)), $category, $event['id']]);
                ($attempts >= self::MAX_ATTEMPTS || 'operator_review' === $category)
                    ? $this->logger->error('Stripe event requires attention.', ['event' => $event['id'], 'category' => $category])
                    : $this->logger->warning('Stripe event scheduled for retry.', ['event' => $event['id']]);
            }

            return true;
        });
    }

    public function reconcile(): int
    {
        $lastAccount = '00000000-0000-0000-0000-000000000000';
        $failures = 0;
        do {
            $rows = $this->db->fetchAllAssociative(<<<'SQL'
                SELECT account_id, customer_id FROM billing_account
                WHERE customer_id IS NOT NULL AND account_id>?
                ORDER BY account_id LIMIT 100
                SQL, [$lastAccount]);
            foreach ($rows as $row) {
                try {
                    $this->billing->synchronize($row['customer_id']);
                } catch (\Throwable) {
                    ++$failures;
                    $this->logger->error('Stripe reconciliation requires attention.', ['account_id' => $row['account_id']]);
                }
                $lastAccount = $row['account_id'];
            }
        } while (count($rows) === 100);

        return $failures;
    }

    public function replay(string $eventId): bool
    {
        return 1 === $this->db->executeStatement(
            'UPDATE billing_event SET attempts=0, next_attempt_at=now(), last_error=NULL WHERE processed_at IS NULL AND id=?',
            [$eventId],
        );
    }

    public function purgeProcessed(): int
    {
        return $this->db->executeStatement("DELETE FROM billing_event WHERE processed_at < now() - interval '30 days'");
    }
}
