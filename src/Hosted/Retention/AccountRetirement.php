<?php

declare(strict_types=1);

namespace App\Hosted\Retention;

use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\ClockInterface;

final readonly class AccountRetirement
{
    public function __construct(private Connection $db, private ClockInterface $clock)
    {
    }

    public function requestClosure(string $accountId): void
    {
        $this->db->transactional(function () use ($accountId): void {
            $this->db->fetchOne('SELECT recall_lock_collection()');
            $id = $this->db->fetchOne(
                'SELECT id FROM app_user WHERE id=? AND id=recall_session_account() AND NOT is_owner AND disabled_at IS NULL FOR UPDATE',
                [$accountId],
            );
            if (!$id) {
                throw new \DomainException('The account is unavailable.');
            }
            $this->disable($id, 'closed', $this->clock->now());
        });
    }

    /** @return array{queued: int, disabled: int, awaiting_billing: int, removed: int} */
    public function sweep(bool $apply, ?string $policyStart = null): array
    {
        $result = ['queued' => 0, 'disabled' => 0, 'awaiting_billing' => 0, 'removed' => 0];
        $now = $this->clock->now();
        $anchor = RetentionSettings::ACTIVITY_ANCHOR;
        $deadline = "(($anchor AT TIME ZONE 'UTC') + interval '6 months') AT TIME ZONE 'UTC'";
        $candidates = $this->db->fetchFirstColumn(<<<SQL
            SELECT id FROM app_user u WHERE NOT is_owner AND (
                (disabled_at IS NULL AND $deadline <= CAST(:now AS timestamptz) + interval '30 days')
                OR EXISTS (SELECT FROM hosted_retirement r WHERE r.account_id=u.id)
            )
            SQL, ['now' => $now->format(DATE_ATOM), 'policy_start' => $policyStart]);
        foreach ($candidates as $accountId) {
            $this->db->transactional(function () use ($accountId, $anchor, $deadline, $policyStart, $now, $apply, &$result): void {
                $this->db->fetchOne('SELECT pg_advisory_xact_lock(hashtextextended(?::uuid::text, 73510))', [$accountId]);
                $account = $this->db->fetchAssociative(<<<SQL
                    SELECT disabled_at, $anchor AS anchor, $deadline AS expires_at
                    FROM app_user u WHERE id=:account AND NOT is_owner FOR UPDATE
                    SQL, ['account' => $accountId, 'policy_start' => $policyStart]);
                if (!$account) {
                    return;
                }
                $expires = new \DateTimeImmutable($account['expires_at']);
                if (null === $account['disabled_at'] && $expires > $now) {
                    $this->queueNotice($accountId, $account['anchor'], $expires, $now, $apply, $result);

                    return;
                }
                if (null === $account['disabled_at']) {
                    ++$result['disabled'];
                    if ($apply) {
                        $this->disable($accountId, 'inactive', $now);
                    }
                }
                if (!$this->isBillingSettled($accountId, $now)) {
                    ++$result['awaiting_billing'];

                    return;
                }
                ++$result['removed'];
                if ($apply) {
                    $this->remove($accountId, $now);
                }
            });
        }

        return $result;
    }

    /** @return list<array{account_id: string, customer_id: string}> */
    public function pendingBilling(): array
    {
        return $this->db->fetchAllAssociative(<<<'SQL'
            SELECT r.account_id, b.customer_id FROM hosted_retirement r
            JOIN billing_account b ON b.account_id=r.account_id
            WHERE b.customer_id IS NOT NULL
              AND (b.checkout_started_at IS NULL OR b.checkout_started_at <= ?::timestamptz - interval '2 hours')
              AND (r.billing_verified_at IS NULL OR (b.subscription_id IS NOT NULL
                   AND NOT COALESCE(b.subscription_status IN ('canceled', 'incomplete_expired'), false)))
            SQL, [$this->clock->now()->format(DATE_ATOM)]);
    }

    public function confirmBilling(string $accountId): void
    {
        $this->db->update('hosted_retirement', ['billing_verified_at' => $this->clock->now()->format(DATE_ATOM)], ['account_id' => $accountId]);
    }

    public function reapplyRemovals(bool $apply): int
    {
        $accounts = $this->db->fetchFirstColumn(<<<'SQL'
            SELECT u.id FROM app_user u JOIN hosted_account_removal r ON r.account_id=u.id WHERE NOT u.is_owner
            SQL);
        $count = 0;
        foreach ($accounts as $account) {
            if (!$apply) {
                ++$count;
                continue;
            }
            $count += (int) $this->db->transactional(function () use ($account): bool {
                $this->db->fetchOne('SELECT pg_advisory_xact_lock(hashtextextended(?::uuid::text, 73510))', [$account]);
                if (!$this->db->fetchOne('SELECT id FROM app_user WHERE id=? AND NOT is_owner FOR UPDATE', [$account])) {
                    return false;
                }
                $this->remove($account, $this->clock->now());

                return true;
            });
        }

        return $count;
    }

    private function queueNotice(string $id, string $anchor, \DateTimeImmutable $expires, \DateTimeImmutable $now, bool $apply, array &$result): void
    {
        $days = $expires <= $now->modify('+7 days') ? 7 : 30;
        if ($expires > $now->modify("+$days days")
            || $this->db->fetchOne('SELECT 1 FROM hosted_retention_notice WHERE account_id=? AND anchor=? AND days=?', [$id, $anchor, $days])) {
            return;
        }
        ++$result['queued'];
        if ($apply) {
            $this->db->insert('hosted_retention_notice', [
                'account_id' => $id, 'anchor' => $anchor, 'days' => $days,
                'expires_at' => $expires->format(DATE_ATOM), 'retry_at' => $now->format(DATE_ATOM),
            ]);
        }
    }

    private function disable(string $accountId, string $reason, \DateTimeImmutable $now): void
    {
        $time = $now->format(DATE_ATOM);
        $this->db->executeStatement(
            'UPDATE app_user SET disabled_at=?, session_version=session_version+1 WHERE id=? AND NOT is_owner AND disabled_at IS NULL',
            [$time, $accountId],
        );
        $this->db->insert('hosted_retirement', ['account_id' => $accountId, 'reason' => $reason, 'requested_at' => $time]);
    }

    private function isBillingSettled(string $id, \DateTimeImmutable $now): bool
    {
        $billing = $this->db->fetchAssociative(<<<'SQL'
            SELECT b.customer_id, b.subscription_id, b.subscription_status, b.checkout_started_at, r.billing_verified_at
            FROM billing_account b LEFT JOIN hosted_retirement r ON r.account_id=b.account_id
            WHERE b.account_id=? FOR UPDATE OF b
            SQL, [$id]);
        if (!$billing) {
            return true;
        }
        if ($billing['checkout_started_at']
            && new \DateTimeImmutable($billing['checkout_started_at']) > $now->modify('-2 hours')) {
            return false;
        }

        return (null === $billing['customer_id'] || null !== $billing['billing_verified_at'])
            && (null === $billing['subscription_id'] || in_array($billing['subscription_status'], ['canceled', 'incomplete_expired'], true));
    }

    private function remove(string $id, \DateTimeImmutable $now): void
    {
        $this->db->fetchOne("SELECT set_config('recall.account_id', ?::uuid::text, true)", [$id]);
        $this->db->executeStatement('DELETE FROM card WHERE account_id=?', [$id]);
        $this->db->executeStatement('DELETE FROM deck WHERE account_id=?', [$id]);
        $this->db->executeStatement('DELETE FROM tag WHERE account_id=?', [$id]);
        $this->db->executeStatement(<<<'SQL'
            DELETE FROM hosted_account_mail
            WHERE token_hash IN (SELECT t.token_hash FROM hosted_account_token t JOIN app_user u ON u.email=t.email WHERE u.id=?)
            SQL, [$id]);
        $this->db->executeStatement('DELETE FROM hosted_account_token WHERE email=(SELECT email FROM app_user WHERE id=?)', [$id]);
        $this->db->executeStatement('DELETE FROM app_user WHERE id=? AND NOT is_owner', [$id]);
        $this->db->executeStatement(
            'INSERT INTO hosted_account_removal (account_id, removed_at) VALUES (?, ?) ON CONFLICT (account_id) DO NOTHING',
            [$id, $now->format(DATE_ATOM)],
        );
    }
}
