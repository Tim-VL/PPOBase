<?php declare(strict_types=1);

namespace PPOBase\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

class Migration1700000014SupplierManufacturerLink extends MigrationStep
{
    public function getCreationTimestamp(): int { return 1700000014; }

    public function update(Connection $connection): void
    {
        // Leave existing Supplier records untouched.
        $columns = $connection->fetchFirstColumn('SHOW COLUMNS FROM `ppobase_supplier` LIKE "manufacturer_id"');
        if (!$columns) {
            $connection->executeStatement('ALTER TABLE `ppobase_supplier` ADD COLUMN `manufacturer_id` BINARY(16) NULL DEFAULT NULL');
            $connection->executeStatement('CREATE INDEX `idx_ppobase_supplier_manufacturer` ON `ppobase_supplier` (`manufacturer_id`)');
        }
    }

    public function updateDestructive(Connection $connection): void {}
}
