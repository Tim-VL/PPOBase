<?php declare(strict_types=1);

namespace PPOBase\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

class Migration1700000015SupplierManufacturers extends MigrationStep
{
    public function getCreationTimestamp(): int { return 1700000015; }

    public function update(Connection $connection): void
    {
        // Each Manufacturer may have one linked Supplier; one Supplier may have many Manufacturers.
        $connection->executeStatement('CREATE TABLE IF NOT EXISTS `ppobase_supplier_manufacturer` (
            `id` BINARY(16) NOT NULL,
            `supplier_id` BINARY(16) NOT NULL,
            `manufacturer_id` BINARY(16) NOT NULL,
            `created_at` DATETIME(3) NOT NULL,
            `updated_at` DATETIME(3) NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_ppobase_manufacturer` (`manufacturer_id`),
            KEY `idx_ppobase_supplier` (`supplier_id`),
            CONSTRAINT `fk_ppobase_sm_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `ppobase_supplier` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
            CONSTRAINT `fk_ppobase_sm_manufacturer` FOREIGN KEY (`manufacturer_id`) REFERENCES `product_manufacturer` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;');

        // Preserve all Manufacturer links created by the previous single-link implementation.
        $connection->executeStatement('INSERT IGNORE INTO `ppobase_supplier_manufacturer`
            (`id`, `supplier_id`, `manufacturer_id`, `created_at`)
            SELECT UNHEX(REPLACE(UUID(), "-", "")), `id`, `manufacturer_id`, NOW(3)
            FROM `ppobase_supplier` WHERE `manufacturer_id` IS NOT NULL');
    }

    public function updateDestructive(Connection $connection): void {}
}
