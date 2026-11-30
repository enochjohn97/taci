<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * POS exact money + till sessions + fuel stock ledger.
 *
 * - sales.total_amount / discount_amount / loyalty_points_used and
 *   sale_items.unit_price / subtotal move from double precision to
 *   NUMERIC(19,4). Existing values are cast in place.
 * - pos_shifts: per-cashier till sessions with cash reconciliation.
 * - sales.pos_shift_id: the session a sale belongs to (SET NULL on delete).
 * - products.fuel_type: marks litre-based fuel products.
 * - fuel_stocks / fuel_stock_movements: on-hand litres and an immutable
 *   movement ledger tied to the sale that moved them.
 */
final class Version20261130120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'POS till sessions, fuel stock ledger and exact NUMERIC(19,4) money columns';
    }

    public function up(Schema $schema): void
    {
        // 1. Money columns: float -> exact decimal.
        $this->addSql('ALTER TABLE sales ALTER total_amount TYPE NUMERIC(19,4) USING total_amount::numeric(19,4)');
        $this->addSql('ALTER TABLE sales ALTER discount_amount TYPE NUMERIC(19,4) USING discount_amount::numeric(19,4)');
        $this->addSql('ALTER TABLE sales ALTER loyalty_points_used TYPE NUMERIC(19,4) USING loyalty_points_used::numeric(19,4)');
        $this->addSql('ALTER TABLE sale_items ALTER unit_price TYPE NUMERIC(19,4) USING unit_price::numeric(19,4)');
        $this->addSql('ALTER TABLE sale_items ALTER subtotal TYPE NUMERIC(19,4) USING subtotal::numeric(19,4)');

        // 2. Fuel products.
        $this->addSql('ALTER TABLE products ADD fuel_type VARCHAR(20) DEFAULT NULL');

        // 3. Till sessions.
        $this->addSql(<<<'SQL'
            CREATE TABLE "pos_shifts" (
                id SERIAL PRIMARY KEY,
                opened_by_id INT NOT NULL,
                closed_by_id INT DEFAULT NULL,
                status VARCHAR(20) DEFAULT 'open' NOT NULL,
                opening_float NUMERIC(19,4) NOT NULL,
                cash_sales NUMERIC(19,4) NOT NULL,
                cashless_sales NUMERIC(19,4) NOT NULL,
                total_sales NUMERIC(19,4) NOT NULL,
                transaction_count INT DEFAULT 0 NOT NULL,
                counted_cash NUMERIC(19,4) DEFAULT NULL,
                expected_cash NUMERIC(19,4) DEFAULT NULL,
                variance NUMERIC(19,4) DEFAULT NULL,
                notes TEXT DEFAULT NULL,
                opened_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                closed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL
            )
        SQL);
        $this->addSql('ALTER TABLE "pos_shifts" ADD CONSTRAINT fk_pos_shifts_opened_by FOREIGN KEY (opened_by_id) REFERENCES "users" (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE "pos_shifts" ADD CONSTRAINT fk_pos_shifts_closed_by FOREIGN KEY (closed_by_id) REFERENCES "users" (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX idx_pos_shifts_status ON "pos_shifts" (status)');
        $this->addSql('CREATE INDEX idx_pos_shifts_opened_by ON "pos_shifts" (opened_by_id)');

        // 4. Sales belong to a session.
        $this->addSql('ALTER TABLE sales ADD pos_shift_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE sales ADD CONSTRAINT fk_sales_pos_shift FOREIGN KEY (pos_shift_id) REFERENCES "pos_shifts" (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX idx_sales_pos_shift ON sales (pos_shift_id)');
        $this->addSql('ALTER TABLE sales ADD customer_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE sales ADD CONSTRAINT fk_sales_customer FOREIGN KEY (customer_id) REFERENCES "users" (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX idx_sales_customer ON sales (customer_id)');

        // 5. Fuel stock balances.
        $this->addSql(<<<'SQL'
            CREATE TABLE "fuel_stocks" (
                id SERIAL PRIMARY KEY,
                fuel_type VARCHAR(20) NOT NULL,
                liters_on_hand NUMERIC(19,4) NOT NULL,
                updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL
            )
        SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_fuel_stocks_type ON "fuel_stocks" (fuel_type)');

        // 6. Fuel stock movement ledger.
        $this->addSql(<<<'SQL'
            CREATE TABLE "fuel_stock_movements" (
                id SERIAL PRIMARY KEY,
                fuel_stock_id INT NOT NULL,
                sale_id INT DEFAULT NULL,
                type VARCHAR(20) NOT NULL,
                liters NUMERIC(19,4) NOT NULL,
                balance_after NUMERIC(19,4) NOT NULL,
                performed_by_id INT NOT NULL,
                reference VARCHAR(100) DEFAULT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL
            )
        SQL);
        $this->addSql('ALTER TABLE "fuel_stock_movements" ADD CONSTRAINT fk_fuel_movements_stock FOREIGN KEY (fuel_stock_id) REFERENCES "fuel_stocks" (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE "fuel_stock_movements" ADD CONSTRAINT fk_fuel_movements_sale FOREIGN KEY (sale_id) REFERENCES sales (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE "fuel_stock_movements" ADD CONSTRAINT fk_fuel_movements_user FOREIGN KEY (performed_by_id) REFERENCES "users" (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE "fuel_stock_movements" ADD pos_shift_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE "fuel_stock_movements" ADD CONSTRAINT fk_fuel_movements_pos_shift FOREIGN KEY (pos_shift_id) REFERENCES "pos_shifts" (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX idx_fuel_movements_shift ON "fuel_stock_movements" (pos_shift_id)');
        $this->addSql('CREATE INDEX idx_fuel_movements_sale ON "fuel_stock_movements" (sale_id)');
        $this->addSql('CREATE INDEX idx_fuel_movements_stock ON "fuel_stock_movements" (fuel_stock_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE "fuel_stock_movements"');
        $this->addSql('DROP TABLE "fuel_stocks"');

        $this->addSql('ALTER TABLE sales DROP CONSTRAINT fk_sales_pos_shift');
        $this->addSql('DROP INDEX idx_sales_pos_shift');
        $this->addSql('ALTER TABLE sales DROP pos_shift_id');
        $this->addSql('ALTER TABLE sales DROP CONSTRAINT fk_sales_customer');
        $this->addSql('DROP INDEX idx_sales_customer');
        $this->addSql('ALTER TABLE sales DROP customer_id');

        $this->addSql('DROP TABLE "pos_shifts"');
        $this->addSql('ALTER TABLE products DROP fuel_type');

        $this->addSql('ALTER TABLE sale_items ALTER unit_price TYPE DOUBLE PRECISION USING unit_price::double precision');
        $this->addSql('ALTER TABLE sale_items ALTER subtotal TYPE DOUBLE PRECISION USING subtotal::double precision');
        $this->addSql('ALTER TABLE sales ALTER total_amount TYPE DOUBLE PRECISION USING total_amount::double precision');
        $this->addSql('ALTER TABLE sales ALTER discount_amount TYPE DOUBLE PRECISION USING discount_amount::double precision');
        $this->addSql('ALTER TABLE sales ALTER loyalty_points_used TYPE DOUBLE PRECISION USING loyalty_points_used::double precision');
    }
}
