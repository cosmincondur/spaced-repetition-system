<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227000100 extends AbstractMigration
{
    private const TABLES = ['deck', 'card', 'tag', 'card_tag', 'card_scheduling', 'review', 'progress_reset'];

    public function getDescription(): string
    {
        return 'Assign each collection row to the existing owner and scope relationships by account';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('LOCK TABLE app_user, deck, card, tag, card_tag, card_scheduling, review, progress_reset IN ACCESS EXCLUSIVE MODE');
        $this->addSql(<<<'SQL'
            DO $$
            BEGIN
                IF NOT EXISTS (SELECT FROM app_user)
                    AND (EXISTS (SELECT FROM deck) OR EXISTS (SELECT FROM tag))
                THEN
                    RAISE EXCEPTION 'Provision the existing collection owner before upgrading Recall.';
                END IF;
            END
            $$
            SQL);
        $this->addSql(<<<'SQL'
            CREATE FUNCTION recall_collection_account() RETURNS uuid
            LANGUAGE sql STABLE SET search_path FROM CURRENT
            RETURN (SELECT id FROM app_user)
            SQL);
        foreach (self::TABLES as $table) {
            $this->addSql("ALTER TABLE $table ADD COLUMN account_id uuid DEFAULT recall_collection_account() NOT NULL REFERENCES app_user(id)");
        }

        $this->dropRelationships();

        $this->addSql('ALTER TABLE deck DROP CONSTRAINT deck_pkey, ADD PRIMARY KEY (account_id, id)');
        $this->addSql('ALTER TABLE card DROP CONSTRAINT card_pkey, ADD PRIMARY KEY (account_id, id)');
        $this->addSql('ALTER TABLE tag DROP CONSTRAINT tag_pkey, ADD PRIMARY KEY (account_id, id), DROP CONSTRAINT tag_name_key, ADD UNIQUE (account_id, name)');
        $this->addSql('ALTER TABLE card_tag DROP CONSTRAINT card_tag_pkey, ADD PRIMARY KEY (account_id, card_id, tag_id)');
        $this->addSql('ALTER TABLE card_scheduling DROP CONSTRAINT card_scheduling_pkey, ADD PRIMARY KEY (account_id, card_id)');
        $this->addSql('ALTER TABLE progress_reset DROP CONSTRAINT progress_reset_pkey, ADD PRIMARY KEY (account_id, card_id, revision)');
        $this->addSql(<<<'SQL'
            ALTER TABLE review
                DROP CONSTRAINT review_pkey, ADD PRIMARY KEY (account_id, id),
                DROP CONSTRAINT review_submission_id_key, ADD UNIQUE (account_id, submission_id),
                DROP CONSTRAINT review_card_id_revision_key, ADD UNIQUE (account_id, card_id, revision)
            SQL);
        $this->addRelationships(true);
        $this->replaceIndexes(true);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('LOCK TABLE app_user, deck, card, tag, card_tag, card_scheduling, review, progress_reset IN ACCESS EXCLUSIVE MODE');
        $this->dropRelationships();
        foreach (self::TABLES as $table) {
            $this->addSql("ALTER TABLE $table DROP COLUMN account_id");
        }
        $this->addSql('DROP FUNCTION recall_collection_account()');
        $this->addSql('ALTER TABLE deck ADD PRIMARY KEY (id)');
        $this->addSql('ALTER TABLE card ADD PRIMARY KEY (id)');
        $this->addSql('ALTER TABLE tag ADD PRIMARY KEY (id), ADD UNIQUE (name)');
        $this->addSql('ALTER TABLE card_tag ADD PRIMARY KEY (card_id, tag_id)');
        $this->addSql('ALTER TABLE card_scheduling ADD PRIMARY KEY (card_id)');
        $this->addSql('ALTER TABLE progress_reset ADD PRIMARY KEY (card_id, revision)');
        $this->addSql('ALTER TABLE review ADD PRIMARY KEY (id), ADD UNIQUE (submission_id), ADD UNIQUE (card_id, revision)');
        $this->addRelationships(false);
        $this->replaceIndexes(false);
    }

    private function dropRelationships(): void
    {
        $this->addSql('ALTER TABLE deck DROP CONSTRAINT deck_parent_id_fkey');
        $this->addSql('ALTER TABLE card DROP CONSTRAINT card_deck_id_fkey');
        $this->addSql('ALTER TABLE card_tag DROP CONSTRAINT card_tag_card_id_fkey, DROP CONSTRAINT card_tag_tag_id_fkey');
        $this->addSql('ALTER TABLE card_scheduling DROP CONSTRAINT card_scheduling_card_id_fkey');
        $this->addSql('ALTER TABLE review DROP CONSTRAINT review_card_id_fkey, DROP CONSTRAINT review_deck_id_at_review_fkey');
        $this->addSql('ALTER TABLE progress_reset DROP CONSTRAINT progress_reset_card_id_fkey');
    }

    private function addRelationships(bool $scoped): void
    {
        $account = $scoped ? 'account_id, ' : '';
        $this->addSql("ALTER TABLE deck ADD CONSTRAINT deck_parent_id_fkey FOREIGN KEY ({$account}parent_id) REFERENCES deck ({$account}id) ON DELETE RESTRICT");
        $this->addSql("ALTER TABLE card ADD CONSTRAINT card_deck_id_fkey FOREIGN KEY ({$account}deck_id) REFERENCES deck ({$account}id) ON DELETE RESTRICT");
        $this->addSql("ALTER TABLE card_tag ADD CONSTRAINT card_tag_card_id_fkey FOREIGN KEY ({$account}card_id) REFERENCES card ({$account}id) ON DELETE CASCADE");
        $this->addSql("ALTER TABLE card_tag ADD CONSTRAINT card_tag_tag_id_fkey FOREIGN KEY ({$account}tag_id) REFERENCES tag ({$account}id)");
        $this->addSql("ALTER TABLE card_scheduling ADD CONSTRAINT card_scheduling_card_id_fkey FOREIGN KEY ({$account}card_id) REFERENCES card ({$account}id) ON DELETE CASCADE");
        $this->addSql("ALTER TABLE progress_reset ADD CONSTRAINT progress_reset_card_id_fkey FOREIGN KEY ({$account}card_id) REFERENCES card ({$account}id) ON DELETE CASCADE");
        $this->addSql("ALTER TABLE review ADD CONSTRAINT review_card_id_fkey FOREIGN KEY ({$account}card_id) REFERENCES card ({$account}id) ON DELETE CASCADE");
        $this->addSql("ALTER TABLE review ADD CONSTRAINT review_deck_id_at_review_fkey FOREIGN KEY ({$account}deck_id_at_review) REFERENCES deck ({$account}id) ON DELETE RESTRICT");
    }

    private function replaceIndexes(bool $scoped): void
    {
        $account = $scoped ? 'account_id, ' : '';
        $this->addSql('DROP INDEX IF EXISTS sibling_names, cards_by_deck, by_due_date, by_review_time, by_review_deck');
        $this->addSql("CREATE UNIQUE INDEX sibling_names ON deck ({$account}parent_id, lower(name)) NULLS NOT DISTINCT");
        $this->addSql("CREATE INDEX cards_by_deck ON card ({$account}deck_id)");
        $this->addSql("CREATE INDEX by_due_date ON card_scheduling ({$account}due_at)");
        $this->addSql("CREATE INDEX by_review_time ON review ({$account}reviewed_at)");
        $this->addSql("CREATE INDEX by_review_deck ON review ({$account}deck_id_at_review)");
    }
}
