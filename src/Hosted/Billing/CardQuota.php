<?php

declare(strict_types=1);

namespace App\Hosted\Billing;

use App\DeploymentMode;
use Doctrine\DBAL\Connection;

final readonly class CardQuota
{
    public function __construct(private Connection $db)
    {
    }

    public function planFor(string $accountId, bool $lock = false): Plan
    {
        $plan = $this->db->fetchOne(
            'SELECT CASE WHEN access_until > now() THEN paid_plan END FROM billing_account WHERE account_id=?'.($lock ? ' FOR SHARE' : ''),
            [$accountId],
        );

        return $plan ? Plan::from($plan) : Plan::Free;
    }

    /** The caller must hold recall_lock_collection() within this transaction. */
    public function assertCanAdd(int $count): void
    {
        if (DeploymentMode::Hosted !== DeploymentMode::fromEnvironment() || 0 === $count) {
            return;
        }
        $accountId = $this->db->fetchOne('SELECT recall_session_account()');
        if (!$this->db->isTransactionActive() || !$accountId || $count < 0) {
            throw new \LogicException('A card quota check requires a scoped collection write.');
        }
        $limit = $this->planFor($accountId, lock: true)->limit();
        $used = (int) $this->db->fetchOne('SELECT count(*) FROM card WHERE account_id=?', [$accountId]);
        if ($count > $limit - $used) {
            throw new \DomainException(sprintf('Your plan allows %d cards, including archived cards.', $limit));
        }
    }
}
