<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * One loyalty account per customer.
 *
 * The wallet's lazy first load used to race itself into duplicate accounts.
 * The unique index (plus an idempotent INSERT ... ON CONFLICT DO NOTHING in
 * LoyaltyService) makes a concurrent first load resolve to a single row.
 *
 * The migration fails loudly if existing duplicate rows would violate the new
 * constraint; consolidate those deliberately rather than dropping balances.
 */
final class Version20261130130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Make loyalty_points.customer_id unique so concurrent wallet loads cannot duplicate accounts';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP INDEX IF EXISTS idx_customer_id');
        $this->addSql('CREATE UNIQUE INDEX uniq_loyalty_points_customer ON loyalty_points (customer_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IF EXISTS uniq_loyalty_points_customer');
        $this->addSql('CREATE INDEX idx_customer_id ON loyalty_points (customer_id)');
    }
}
