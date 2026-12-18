<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218030000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The stage shown the day before, and counts of how often it was right (specs/004-outlook-accuracy)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE outlook_stage_note (
              service_date DATE NOT NULL,
              direction VARCHAR(16) NOT NULL,
              stage VARCHAR(8) NOT NULL,
              scheme VARCHAR(32) NOT NULL,
              scale VARCHAR(32) NOT NULL,
              PRIMARY KEY (service_date, direction),
              CHECK (stage IN ('few', 'some', 'many'))
            )
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE outlook_accuracy_count (
              scheme VARCHAR(32) NOT NULL,
              scale VARCHAR(32) NOT NULL,
              year_month VARCHAR(7) NOT NULL,
              direction VARCHAR(16) NOT NULL,
              stage VARCHAR(8) NOT NULL,
              scheduled_flights INTEGER NOT NULL,
              cancelled_flights INTEGER NOT NULL,
              counted_days INTEGER NOT NULL,
              PRIMARY KEY (scheme, scale, year_month, direction, stage),
              CHECK (scheduled_flights >= 0 AND cancelled_flights >= 0 AND cancelled_flights <= scheduled_flights AND counted_days >= 0 AND stage IN ('few', 'some', 'many'))
            )
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE outlook_accuracy_count');
        $this->addSql('DROP TABLE outlook_stage_note');
    }
}
