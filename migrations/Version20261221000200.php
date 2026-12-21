<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221000200 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remember explicit progress resets without removing reviews';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE progress_reset (
                card_id uuid NOT NULL REFERENCES card ON DELETE CASCADE,
                revision integer NOT NULL CHECK (revision > 0),
                reset_at timestamptz NOT NULL DEFAULT now(),
                previous_state jsonb NOT NULL CHECK (previous_state <> '{}'),
                PRIMARY KEY (card_id, revision)
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE progress_reset');
    }
}
