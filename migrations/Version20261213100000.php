<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cancellation counts by month, weather category and direction (specs/003-weather-outlook)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE outlook_weather_count (
              scheme VARCHAR(32) NOT NULL,
              year_month VARCHAR(7) NOT NULL,
              category VARCHAR(16) NOT NULL,
              direction VARCHAR(16) NOT NULL,
              scheduled_flights INTEGER NOT NULL,
              cancelled_flights INTEGER NOT NULL,
              counted_days INTEGER NOT NULL,
              PRIMARY KEY (scheme, year_month, category, direction),
              CHECK (scheduled_flights >= 0 AND cancelled_flights >= 0 AND counted_days >= 0 AND cancelled_flights <= scheduled_flights)
            )
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE outlook_weather_count');
    }
}
