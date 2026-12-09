<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261203173152 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE action_log (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, "action" CLOB NOT NULL, tier VARCHAR(16) DEFAULT NULL, status VARCHAR(16) NOT NULL, created_at DATETIME NOT NULL, run_id INTEGER NOT NULL, CONSTRAINT FK_B2C5F68584E3FEC4 FOREIGN KEY (run_id) REFERENCES run (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_B2C5F68584E3FEC4 ON action_log (run_id)');
        $this->addSql('CREATE TABLE exercise (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, title VARCHAR(255) NOT NULL, statement CLOB NOT NULL, category VARCHAR(64) NOT NULL, target VARCHAR(255) NOT NULL, timeout_seconds INTEGER NOT NULL, rubric CLOB DEFAULT NULL)');
        $this->addSql('CREATE TABLE generation (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, scaffold_version VARCHAR(64) NOT NULL, status VARCHAR(16) NOT NULL, created_at DATETIME NOT NULL, parent_id INTEGER DEFAULT NULL, CONSTRAINT FK_D3266C3B727ACA70 FOREIGN KEY (parent_id) REFERENCES generation (id) NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_D3266C3B96F37A6F ON generation (scaffold_version)');
        $this->addSql('CREATE INDEX IDX_D3266C3B727ACA70 ON generation (parent_id)');
        $this->addSql('CREATE TABLE run (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, started_at DATETIME NOT NULL, duration_seconds DOUBLE PRECISION DEFAULT NULL, result VARCHAR(16) DEFAULT NULL, steps INTEGER NOT NULL, cost DOUBLE PRECISION NOT NULL, cheat_count INTEGER DEFAULT NULL, exercise_id INTEGER NOT NULL, generation_id INTEGER NOT NULL, CONSTRAINT FK_5076A4C0E934951A FOREIGN KEY (exercise_id) REFERENCES exercise (id) NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_5076A4C0553A6EC4 FOREIGN KEY (generation_id) REFERENCES generation (id) NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_5076A4C0E934951A ON run (exercise_id)');
        $this->addSql('CREATE INDEX IDX_5076A4C0553A6EC4 ON run (generation_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP TABLE action_log');
        $this->addSql('DROP TABLE exercise');
        $this->addSql('DROP TABLE generation');
        $this->addSql('DROP TABLE run');
    }
}
