<?php declare(strict_types=1);

namespace PPOBase\Entity\SupplierManufacturer;

use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityIdTrait;
use PPOBase\Entity\Supplier\SupplierEntity;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturer\ProductManufacturerEntity;

class SupplierManufacturerEntity extends Entity
{
    use EntityIdTrait;

    protected ?string $supplierId = null;
    protected ?string $manufacturerId = null;
    protected ?SupplierEntity $supplier = null;
    protected ?ProductManufacturerEntity $manufacturer = null;

    public function getSupplierId(): ?string { return $this->supplierId; }
    public function setSupplierId(?string $value): void { $this->supplierId = $value; }
    public function getSupplier(): ?SupplierEntity { return $this->supplier; }
    public function setSupplier(?SupplierEntity $value): void { $this->supplier = $value; }
    public function getManufacturer(): ?ProductManufacturerEntity { return $this->manufacturer; }
    public function setManufacturer(?ProductManufacturerEntity $value): void { $this->manufacturer = $value; }
    public function getManufacturerId(): ?string { return $this->manufacturerId; }
    public function setManufacturerId(?string $value): void { $this->manufacturerId = $value; }
}
