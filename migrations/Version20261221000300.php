<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221000300 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store optional private images on each card side';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE card ADD question_image jsonb, ADD answer_image jsonb');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(
            (bool) $this->connection->fetchOne('SELECT EXISTS(SELECT 1 FROM card WHERE question_image IS NOT NULL OR answer_image IS NOT NULL)'),
            'Export the collection before rolling back. This migration cannot be reverted while cards contain images.',
        );
        $this->addSql('ALTER TABLE card DROP question_image, DROP answer_image');
    }
}
