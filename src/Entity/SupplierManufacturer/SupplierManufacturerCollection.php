<?php declare(strict_types=1);

namespace PPOBase\Entity\SupplierManufacturer;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;

/** @extends EntityCollection<SupplierManufacturerEntity> */
class SupplierManufacturerCollection extends EntityCollection
{
    protected function getExpectedClass(): string { return SupplierManufacturerEntity::class; }
}
