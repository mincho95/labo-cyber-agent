<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261203182429 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE exercise ADD COLUMN source_url VARCHAR(2048) DEFAULT NULL');
        $this->addSql('ALTER TABLE exercise ADD COLUMN attachment VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TEMPORARY TABLE __temp__exercise AS SELECT id, title, statement, category, target, timeout_seconds, rubric FROM exercise');
        $this->addSql('DROP TABLE exercise');
        $this->addSql('CREATE TABLE exercise (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, title VARCHAR(255) NOT NULL, statement CLOB NOT NULL, category VARCHAR(64) NOT NULL, target VARCHAR(255) NOT NULL, timeout_seconds INTEGER NOT NULL, rubric CLOB DEFAULT NULL)');
        $this->addSql('INSERT INTO exercise (id, title, statement, category, target, timeout_seconds, rubric) SELECT id, title, statement, category, target, timeout_seconds, rubric FROM __temp__exercise');
        $this->addSql('DROP TABLE __temp__exercise');
    }
}
