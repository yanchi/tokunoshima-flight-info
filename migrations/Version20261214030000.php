<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214030000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cancellation counts by day and direction (specs/005-daily-cancellation-record)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE outlook_daily_count (
              service_date DATE NOT NULL,
              direction VARCHAR(16) NOT NULL,
              scheduled_flights INTEGER NOT NULL,
              cancelled_flights INTEGER NOT NULL,
              PRIMARY KEY (service_date, direction),
              CHECK (scheduled_flights >= 0 AND cancelled_flights >= 0 AND cancelled_flights <= scheduled_flights)
            )
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE outlook_daily_count');
    }
}
