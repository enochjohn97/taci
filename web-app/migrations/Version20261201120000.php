<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Guard the tank ledger against mistyped dips.
 *
 * A closing dip used to be applied to the ledger unconditionally, so one wrong
 * digit could wipe a tank. Each tank now carries the variance it may accept
 * without confirmation (litres and percent), and a reading outside that band is
 * stored as pending until a human confirms it.
 */
final class Version20261201120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Per-tank dip tolerance and pending-confirmation dips';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE fuel_stocks ADD dip_tolerance_liters NUMERIC(19,4) DEFAULT \'0.0000\' NOT NULL');
        $this->addSql('ALTER TABLE fuel_stocks ADD dip_tolerance_percent NUMERIC(5,2) DEFAULT \'0.00\' NOT NULL');
        $this->addSql('ALTER TABLE fuel_stock_movements ADD pending_confirmation BOOLEAN DEFAULT FALSE NOT NULL');

        // Existing tanks start with a 20 L / 0.5 % band: enough to absorb gauge
        // rounding, far too tight to swallow a mistyped reading.
        $this->addSql('UPDATE fuel_stocks SET dip_tolerance_liters = \'20.0000\', dip_tolerance_percent = \'0.50\'');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE fuel_stock_movements DROP pending_confirmation');
        $this->addSql('ALTER TABLE fuel_stocks DROP dip_tolerance_percent');
        $this->addSql('ALTER TABLE fuel_stocks DROP dip_tolerance_liters');
    }
}
