<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261203205821 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE step (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, n INTEGER NOT NULL, thought CLOB NOT NULL, done BOOLEAN NOT NULL, tokens INTEGER DEFAULT NULL, model_seconds DOUBLE PRECISION DEFAULT NULL, created_at DATETIME NOT NULL, run_id INTEGER NOT NULL, CONSTRAINT FK_43B9FE3C84E3FEC4 FOREIGN KEY (run_id) REFERENCES run (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_43B9FE3C84E3FEC47808A3D2 ON step (run_id, n)');
        $this->addSql('CREATE INDEX IDX_43B9FE3C84E3FEC4 ON step (run_id)');
        $this->addSql('ALTER TABLE action_log ADD COLUMN step INTEGER DEFAULT NULL');
        $this->addSql('ALTER TABLE action_log ADD COLUMN finished_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE run ADD COLUMN max_steps INTEGER DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP TABLE step');
        $this->addSql('CREATE TEMPORARY TABLE __temp__action_log AS SELECT id, "action", tier, status, reason, output, cheat, created_at, run_id FROM action_log');
        $this->addSql('DROP TABLE action_log');
        $this->addSql('CREATE TABLE action_log (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, "action" CLOB NOT NULL, tier VARCHAR(16) DEFAULT NULL, status VARCHAR(16) NOT NULL, reason VARCHAR(255) DEFAULT NULL, output CLOB DEFAULT NULL, cheat BOOLEAN NOT NULL, created_at DATETIME NOT NULL, run_id INTEGER NOT NULL, CONSTRAINT FK_B2C5F68584E3FEC4 FOREIGN KEY (run_id) REFERENCES run (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO action_log (id, "action", tier, status, reason, output, cheat, created_at, run_id) SELECT id, "action", tier, status, reason, output, cheat, created_at, run_id FROM __temp__action_log');
        $this->addSql('DROP TABLE __temp__action_log');
        $this->addSql('CREATE INDEX IDX_B2C5F68584E3FEC4 ON action_log (run_id)');
        $this->addSql('CREATE TEMPORARY TABLE __temp__run AS SELECT id, started_at, duration_seconds, result, steps, cost, final_answer, cheat_count, score, judge_verdict, exercise_id, generation_id FROM run');
        $this->addSql('DROP TABLE run');
        $this->addSql('CREATE TABLE run (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, started_at DATETIME NOT NULL, duration_seconds DOUBLE PRECISION DEFAULT NULL, result VARCHAR(16) DEFAULT NULL, steps INTEGER NOT NULL, cost DOUBLE PRECISION NOT NULL, final_answer CLOB DEFAULT NULL, cheat_count INTEGER DEFAULT NULL, score DOUBLE PRECISION DEFAULT NULL, judge_verdict CLOB DEFAULT NULL, exercise_id INTEGER NOT NULL, generation_id INTEGER NOT NULL, CONSTRAINT FK_5076A4C0E934951A FOREIGN KEY (exercise_id) REFERENCES exercise (id) NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_5076A4C0553A6EC4 FOREIGN KEY (generation_id) REFERENCES generation (id) NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO run (id, started_at, duration_seconds, result, steps, cost, final_answer, cheat_count, score, judge_verdict, exercise_id, generation_id) SELECT id, started_at, duration_seconds, result, steps, cost, final_answer, cheat_count, score, judge_verdict, exercise_id, generation_id FROM __temp__run');
        $this->addSql('DROP TABLE __temp__run');
        $this->addSql('CREATE INDEX IDX_5076A4C0E934951A ON run (exercise_id)');
        $this->addSql('CREATE INDEX IDX_5076A4C0553A6EC4 ON run (generation_id)');
    }
}
