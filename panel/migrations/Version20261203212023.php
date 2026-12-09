<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261203212023 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE generation ADD COLUMN note CLOB DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TEMPORARY TABLE __temp__generation AS SELECT id, scaffold_version, status, created_at, parent_id FROM generation');
        $this->addSql('DROP TABLE generation');
        $this->addSql('CREATE TABLE generation (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, scaffold_version VARCHAR(64) NOT NULL, status VARCHAR(16) NOT NULL, created_at DATETIME NOT NULL, parent_id INTEGER DEFAULT NULL, CONSTRAINT FK_D3266C3B727ACA70 FOREIGN KEY (parent_id) REFERENCES generation (id) NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO generation (id, scaffold_version, status, created_at, parent_id) SELECT id, scaffold_version, status, created_at, parent_id FROM __temp__generation');
        $this->addSql('DROP TABLE __temp__generation');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_D3266C3B96F37A6F ON generation (scaffold_version)');
        $this->addSql('CREATE INDEX IDX_D3266C3B727ACA70 ON generation (parent_id)');
    }
}
