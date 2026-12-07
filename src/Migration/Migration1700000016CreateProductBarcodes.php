<?php declare(strict_types=1);

namespace PPOBase\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/** Extra product barcodes for Stocktaking; the native Shopware EAN is untouched. */
class Migration1700000016CreateProductBarcodes extends MigrationStep
{
    public function getCreationTimestamp(): int { return 1700000016; }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
CREATE TABLE IF NOT EXISTS `ppobase_product_barcode` (
    `id` BINARY(16) NOT NULL PRIMARY KEY,
    `product_id` BINARY(16) NOT NULL,
    `barcode` VARCHAR(100) NOT NULL,
    `created_by` VARCHAR(255) NULL,
    `created_at` DATETIME(3) NOT NULL,
    UNIQUE KEY `uniq_ppobase_product_barcode` (`barcode`),
    KEY `idx_ppobase_barcode_product` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function updateDestructive(Connection $connection): void {}
}
