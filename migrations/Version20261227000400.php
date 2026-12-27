<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227000400 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Support verified hosted accounts and retriable account email';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE app_user
                ADD COLUMN created_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP,
                ADD COLUMN email_verified_at timestamptz(0),
                ADD COLUMN last_login_at timestamptz,
                ADD COLUMN disabled_at timestamptz(0),
                ADD COLUMN session_version bigint NOT NULL DEFAULT 0
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE hosted_account_token (
                purpose text NOT NULL CHECK (purpose IN ('invite', 'verify-invite', 'verify-public', 'reset')),
                email varchar(255) NOT NULL,
                token_hash char(64) NOT NULL UNIQUE,
                expires_at timestamptz NOT NULL,
                PRIMARY KEY (purpose, email)
            )
            SQL);
        $this->addSql('CREATE INDEX hosted_account_token_expiry ON hosted_account_token (expires_at)');
        $this->addSql(<<<'SQL'
            CREATE TABLE hosted_account_mail (
                id uuid PRIMARY KEY,
                purpose text NOT NULL,
                token_hash char(64) NOT NULL,
                payload text NOT NULL,
                attempts integer NOT NULL DEFAULT 0,
                retry_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP,
                expires_at timestamptz NOT NULL
            )
            SQL);
        $this->addSql('CREATE INDEX hosted_account_mail_due ON hosted_account_mail (retry_at, id)');
        $this->addSql('CREATE INDEX hosted_account_mail_expiry ON hosted_account_mail (expires_at)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(
            (bool) $this->connection->fetchOne('SELECT EXISTS(SELECT FROM app_user WHERE NOT is_owner)'),
            'Restore the pre-upgrade backup before rolling back a database with hosted accounts.',
        );
        $this->addSql('DROP TABLE hosted_account_mail, hosted_account_token');
        $this->addSql('ALTER TABLE app_user DROP COLUMN created_at, DROP COLUMN email_verified_at, DROP COLUMN last_login_at, DROP COLUMN disabled_at, DROP COLUMN session_version');
    }
}
