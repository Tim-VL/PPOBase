<?php declare(strict_types=1);

namespace PPOBase\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

class Migration1700000013CreateStocktakingTables extends MigrationStep
{
    public function getCreationTimestamp(): int { return 1700000013; }

    public function update(Connection $connection): void
    {
        // A unique nullable lock allows many closed counts, but only one draft.
        $connection->executeStatement(<<<'SQL'
CREATE TABLE IF NOT EXISTS `ppobase_stocktaking` (
    `id` BINARY(16) NOT NULL PRIMARY KEY,
    `reference` VARCHAR(24) NOT NULL UNIQUE,
    `name` VARCHAR(255) NOT NULL,
    `status` VARCHAR(16) NOT NULL DEFAULT 'draft',
    `active_lock` TINYINT NULL DEFAULT 1,
    `created_by` VARCHAR(255) NULL,
    `updated_by` VARCHAR(255) NULL,
    `closed_by` VARCHAR(255) NULL,
    `created_at` DATETIME(3) NOT NULL,
    `updated_at` DATETIME(3) NOT NULL,
    `closed_at` DATETIME(3) NULL,
    UNIQUE KEY `uniq_active_stocktaking` (`active_lock`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
        $connection->executeStatement(<<<'SQL'
CREATE TABLE IF NOT EXISTS `ppobase_stocktaking_item` (
    `id` BINARY(16) NOT NULL PRIMARY KEY,
    `stocktaking_id` BINARY(16) NOT NULL,
    `product_id` BINARY(16) NOT NULL,
    `stock_at_count` INT NOT NULL,
    `counted_stock` INT NOT NULL,
    `product_number` VARCHAR(100) NOT NULL,
    `product_name` VARCHAR(255) NOT NULL,
    `ean` VARCHAR(255) NULL,
    `purchase_price` DOUBLE NULL,
    `purchase_currency` VARCHAR(3) NULL,
    `changed_by` VARCHAR(255) NULL,
    `updated_at` DATETIME(3) NOT NULL,
    UNIQUE KEY `uniq_stocktaking_product` (`stocktaking_id`, `product_id`),
    KEY `idx_stocktaking_updated` (`stocktaking_id`, `updated_at`),
    CONSTRAINT `fk_stocktaking_items_count` FOREIGN KEY (`stocktaking_id`)
        REFERENCES `ppobase_stocktaking` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function updateDestructive(Connection $connection): void {}
}
