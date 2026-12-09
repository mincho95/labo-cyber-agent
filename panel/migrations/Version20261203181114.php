<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261203181114 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE run ADD COLUMN final_answer CLOB DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TEMPORARY TABLE __temp__run AS SELECT id, started_at, duration_seconds, result, steps, cost, cheat_count, exercise_id, generation_id FROM run');
        $this->addSql('DROP TABLE run');
        $this->addSql('CREATE TABLE run (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, started_at DATETIME NOT NULL, duration_seconds DOUBLE PRECISION DEFAULT NULL, result VARCHAR(16) DEFAULT NULL, steps INTEGER NOT NULL, cost DOUBLE PRECISION NOT NULL, cheat_count INTEGER DEFAULT NULL, exercise_id INTEGER NOT NULL, generation_id INTEGER NOT NULL, CONSTRAINT FK_5076A4C0E934951A FOREIGN KEY (exercise_id) REFERENCES exercise (id) NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_5076A4C0553A6EC4 FOREIGN KEY (generation_id) REFERENCES generation (id) NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO run (id, started_at, duration_seconds, result, steps, cost, cheat_count, exercise_id, generation_id) SELECT id, started_at, duration_seconds, result, steps, cost, cheat_count, exercise_id, generation_id FROM __temp__run');
        $this->addSql('DROP TABLE __temp__run');
        $this->addSql('CREATE INDEX IDX_5076A4C0E934951A ON run (exercise_id)');
        $this->addSql('CREATE INDEX IDX_5076A4C0553A6EC4 ON run (generation_id)');
    }
}
