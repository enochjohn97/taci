<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Client idempotency keys for POS sales.
 *
 * A retried or double-submitted sale used to insert a second sale row and
 * debit dry goods and fuel twice. The key is scoped per cashier, and the
 * unique index turns a concurrent duplicate into a constraint violation
 * instead of a second charge.
 */
final class Version20261201090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add sales.idempotency_key, unique per cashier, so POS sale submissions are idempotent';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sales ADD idempotency_key VARCHAR(80) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_sales_cashier_idempotency ON sales (cashier_id, idempotency_key)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX uniq_sales_cashier_idempotency');
        $this->addSql('ALTER TABLE sales DROP idempotency_key');
    }
}
