<?php

declare(strict_types=1);

namespace App\Security;

use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

final readonly class CollectionScope
{
    public function __construct(private Connection $db)
    {
    }

    public function run(string $accountId, callable $operation, bool $readOnly = false): mixed
    {
        if (!Uuid::isValid($accountId) || $this->db->isTransactionActive()) {
            throw new \LogicException('A collection scope requires an account and a new transaction.');
        }

        return $this->db->transactional(function () use ($accountId, $operation, $readOnly): mixed {
            if ($readOnly) {
                $this->db->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            }
            $this->db->fetchOne("SELECT set_config('recall.account_id', ?::uuid::text, true)", [$accountId]);

            return $operation();
        });
    }

    public function resolve(?string $accountId): ?string
    {
        if (null === $accountId) {
            return $this->db->fetchOne('SELECT id FROM app_user WHERE is_owner') ?: null;
        }

        return Uuid::isValid($accountId)
            ? ($this->db->fetchOne('SELECT id FROM app_user WHERE id = ?', [$accountId]) ?: null)
            : null;
    }
}
