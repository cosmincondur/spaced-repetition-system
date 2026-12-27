<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227000500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store managed subscription entitlements and a durable Stripe event inbox';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE billing_account (
                account_id uuid PRIMARY KEY REFERENCES app_user(id) ON DELETE CASCADE,
                customer_id text UNIQUE,
                subscription_id text UNIQUE,
                subscription_status text,
                paid_plan text CHECK (paid_plan IN ('plus', 'pro')),
                access_until timestamptz,
                cancel_at_period_end boolean NOT NULL DEFAULT false,
                checkout_key uuid UNIQUE,
                checkout_plan text CHECK (checkout_plan IN ('plus', 'pro')),
                checkout_price text,
                checkout_session_id text UNIQUE,
                checkout_started_at timestamptz
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE billing_event (
                id text PRIMARY KEY,
                customer_id text NOT NULL,
                subscription_id text NOT NULL,
                received_at timestamptz NOT NULL DEFAULT now(),
                next_attempt_at timestamptz NOT NULL DEFAULT now(),
                attempts integer NOT NULL DEFAULT 0,
                processed_at timestamptz,
                last_error text
            )
            SQL);
        $this->addSql('CREATE INDEX billing_event_ready ON billing_event (next_attempt_at, id) WHERE processed_at IS NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(
            (bool) $this->connection->fetchOne('SELECT EXISTS(SELECT FROM billing_account WHERE customer_id IS NOT NULL)'),
            'Reconcile externally provisioned Stripe accounts before removing billing records.',
        );
        $this->addSql('DROP TABLE billing_event, billing_account');
    }
}
