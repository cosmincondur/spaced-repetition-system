<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Review\StudyDay;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227000300 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store study settings alongside each account';
    }

    public function up(Schema $schema): void
    {
        $timezone = getenv('STUDY_TIMEZONE', true);
        $limit = getenv('NEW_CARD_LIMIT', true);
        $defaults = new StudyDay(false === $timezone ? 'Europe/Bucharest' : $timezone, false === $limit ? 10 : (int) $limit);

        $this->addSql('ALTER TABLE app_user ADD COLUMN study_timezone text, ADD COLUMN new_card_limit integer CHECK (new_card_limit >= 0)');
        $this->addSql('UPDATE app_user SET study_timezone=?, new_card_limit=? WHERE is_owner', [$defaults->timezone, $defaults->limit]);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user DROP COLUMN study_timezone, DROP COLUMN new_card_limit');
    }
}
