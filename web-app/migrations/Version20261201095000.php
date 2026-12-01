<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Persist the physical-vs-ledger variance of every tank dip.
 *
 * Until now a dip stored the measured litres and the ledger balance next to each
 * other and the variance was derived on the fly, so it disappeared with the
 * closing response. Storing it makes the variance per tank, per shift
 * reportable long after the till session closed.
 */
final class Version20261201095000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Persist fuel_stock_movements.variance for tank dip readings';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE fuel_stock_movements ADD variance NUMERIC(19,4) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE fuel_stock_movements DROP variance');
    }
}
