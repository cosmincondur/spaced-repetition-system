<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227000600 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record hosted account retirement requests, notices and completed removals';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE hosted_retirement (
                account_id uuid PRIMARY KEY REFERENCES app_user(id) ON DELETE CASCADE,
                reason text NOT NULL CHECK (reason IN ('closed', 'inactive')),
                requested_at timestamptz NOT NULL,
                billing_verified_at timestamptz
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE hosted_retention_notice (
                account_id uuid NOT NULL REFERENCES app_user(id) ON DELETE CASCADE,
                anchor timestamptz NOT NULL,
                days smallint NOT NULL CHECK (days IN (7, 30)),
                expires_at timestamptz NOT NULL,
                attempts smallint NOT NULL DEFAULT 0,
                retry_at timestamptz NOT NULL,
                sent_at timestamptz,
                PRIMARY KEY (account_id, anchor, days)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE INDEX hosted_retention_notice_due ON hosted_retention_notice (retry_at)
            WHERE sent_at IS NULL
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE hosted_account_removal (
                account_id uuid PRIMARY KEY,
                removed_at timestamptz NOT NULL
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(
            (bool) $this->connection->fetchOne('SELECT EXISTS(SELECT FROM hosted_retirement UNION ALL SELECT FROM hosted_account_removal)'),
            'Preserve the removal registry before rolling back hosted retirement.',
        );
        $this->addSql('DROP TABLE hosted_retention_notice, hosted_retirement, hosted_account_removal');
    }
}
