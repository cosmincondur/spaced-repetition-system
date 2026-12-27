<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227000200 extends AbstractMigration
{
    private const TABLES = ['deck', 'card', 'tag', 'card_tag', 'card_scheduling', 'review', 'progress_reset'];

    public function getDescription(): string
    {
        return 'Enforce account context for restricted PostgreSQL roles';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user ADD COLUMN is_owner boolean NOT NULL DEFAULT true');
        $this->addSql('DROP INDEX only_one_owner');
        $this->addSql('CREATE UNIQUE INDEX only_one_owner ON app_user ((true)) WHERE is_owner');
        $this->addSql(<<<'SQL'
            CREATE FUNCTION recall_session_account() RETURNS uuid
            LANGUAGE sql STABLE
            RETURN NULLIF(current_setting('recall.account_id', true), '')::uuid
            SQL);
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION recall_collection_account() RETURNS uuid
            LANGUAGE sql STABLE SET search_path FROM CURRENT
            RETURN COALESCE(recall_session_account(), (SELECT id FROM app_user WHERE is_owner))
            SQL);
        $this->addSql(<<<'SQL'
            CREATE FUNCTION recall_lock_collection() RETURNS void
            LANGUAGE sql VOLATILE SET search_path FROM CURRENT
            RETURN pg_advisory_xact_lock(hashtextextended(recall_collection_account()::text, 73510))
            SQL);
        foreach (self::TABLES as $table) {
            $this->addSql("CREATE POLICY account_access ON $table USING (account_id = recall_session_account()) WITH CHECK (account_id = recall_session_account())");
            $this->addSql("ALTER TABLE $table ENABLE ROW LEVEL SECURITY");
        }
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(
            (bool) $this->connection->fetchOne('SELECT EXISTS(SELECT FROM app_user WHERE NOT is_owner)'),
            'Restore the pre-upgrade backup before rolling back a database with hosted accounts.',
        );
        foreach (self::TABLES as $table) {
            $this->addSql("ALTER TABLE $table DISABLE ROW LEVEL SECURITY");
            $this->addSql("DROP POLICY account_access ON $table");
        }
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION recall_collection_account() RETURNS uuid
            LANGUAGE sql STABLE SET search_path FROM CURRENT
            RETURN (SELECT id FROM app_user)
            SQL);
        $this->addSql('DROP FUNCTION recall_lock_collection()');
        $this->addSql('DROP FUNCTION recall_session_account()');
        $this->addSql('DROP INDEX only_one_owner');
        $this->addSql('ALTER TABLE app_user DROP COLUMN is_owner');
        $this->addSql('CREATE UNIQUE INDEX only_one_owner ON app_user ((true))');
    }
}
