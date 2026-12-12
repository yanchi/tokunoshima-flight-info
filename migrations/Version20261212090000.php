<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cancellation counts by month and direction, and the first and last day counted (specs/002-cancellation-outlook/data-model.md)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE outlook_monthly_count (
              year_month VARCHAR(7) NOT NULL,
              direction VARCHAR(16) NOT NULL,
              scheduled_flights INTEGER NOT NULL,
              cancelled_flights INTEGER NOT NULL,
              counted_days INTEGER NOT NULL,
              PRIMARY KEY (year_month, direction),
              CHECK (scheduled_flights >= 0 AND cancelled_flights >= 0 AND counted_days >= 0 AND cancelled_flights <= scheduled_flights)
            )
        SQL);
        $this->addSql('CREATE TABLE outlook_state (id SMALLINT NOT NULL, last_counted_date DATE DEFAULT NULL, started_on DATE DEFAULT NULL, PRIMARY KEY (id))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE outlook_state');
        $this->addSql('DROP TABLE outlook_monthly_count');
    }
}
