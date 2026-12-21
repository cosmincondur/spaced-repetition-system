<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221000100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Single owner, hierarchical decks, tagged cards and versioned review history';
    }

    public function up(Schema $schema): void
    {
        $ddl = <<<'SQL'
            CREATE TABLE app_user (
                id uuid PRIMARY KEY,
                email varchar(255) NOT NULL UNIQUE,
                password varchar(255) NOT NULL,
                encrypted_seed varchar(255) NOT NULL,
                backup_codes json NOT NULL
            );
            CREATE UNIQUE INDEX only_one_owner ON app_user ((true));

            CREATE TABLE deck (
                id uuid PRIMARY KEY,
                parent_id uuid REFERENCES deck ON DELETE RESTRICT,
                name varchar(120) NOT NULL CHECK (btrim(name) <> ''),
                description text NOT NULL DEFAULT '',
                created_at timestamptz NOT NULL DEFAULT now(),
                CHECK (parent_id IS DISTINCT FROM id)
            );
            CREATE UNIQUE INDEX sibling_names ON deck(parent_id, lower(name)) NULLS NOT DISTINCT;

            CREATE TABLE card (
                id uuid PRIMARY KEY,
                deck_id uuid NOT NULL REFERENCES deck ON DELETE RESTRICT,
                question text NOT NULL CHECK (btrim(question) <> ''),
                answer text NOT NULL CHECK (btrim(answer) <> ''),
                source varchar(1024) NOT NULL DEFAULT '',
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                suspended_at timestamptz,
                archived_at timestamptz
            );
            CREATE INDEX cards_by_deck ON card(deck_id);
            CREATE TABLE tag (
                id uuid PRIMARY KEY,
                name varchar(60) NOT NULL UNIQUE CHECK (btrim(name) <> '')
            );
            CREATE TABLE card_tag (
                card_id uuid NOT NULL REFERENCES card ON DELETE CASCADE,
                tag_id uuid NOT NULL REFERENCES tag,
                PRIMARY KEY (card_id, tag_id)
            );

            CREATE TABLE card_scheduling (
                card_id uuid PRIMARY KEY REFERENCES card ON DELETE CASCADE,
                revision integer NOT NULL DEFAULT 0 CHECK (revision >= 0),
                due_at timestamptz,
                memory jsonb NOT NULL DEFAULT '{}',
                CHECK ((due_at IS NULL) = (memory = '{}'::jsonb))
            );
            CREATE INDEX by_due_date ON card_scheduling(due_at);

            CREATE TABLE review (
                id uuid PRIMARY KEY,
                submission_id uuid NOT NULL UNIQUE,
                card_id uuid NOT NULL REFERENCES card ON DELETE CASCADE,
                deck_id_at_review uuid NOT NULL REFERENCES deck ON DELETE RESTRICT,
                reviewed_at timestamptz NOT NULL,
                rating smallint NOT NULL CHECK (rating BETWEEN 1 AND 4),
                previous_state jsonb NOT NULL,
                new_state jsonb NOT NULL,
                algorithm varchar(100) NOT NULL,
                revision integer NOT NULL CHECK (revision > 0),
                UNIQUE(card_id, revision)
            );
            CREATE INDEX by_review_time ON review(reviewed_at);
            CREATE INDEX by_review_deck ON review(deck_id_at_review);
            SQL;
        foreach (explode(';', rtrim($ddl, ';')) as $statement) {
            $this->addSql($statement);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE review, card_scheduling, card_tag, tag, card, deck, app_user');
    }
}
