<?php declare(strict_types=1);

namespace PPOBase\Entity\SupplierManufacturer;

use PPOBase\Entity\Supplier\SupplierDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturer\ProductManufacturerDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ApiAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;

class SupplierManufacturerDefinition extends EntityDefinition
{
    public const ENTITY_NAME = 'ppobase_supplier_manufacturer';

    public function getEntityName(): string { return self::ENTITY_NAME; }
    public function getEntityClass(): string { return SupplierManufacturerEntity::class; }
    public function getCollectionClass(): string { return SupplierManufacturerCollection::class; }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new ApiAware(), new PrimaryKey(), new Required()),
            (new FkField('supplier_id', 'supplierId', SupplierDefinition::class))->addFlags(new ApiAware(), new Required()),
            (new FkField('manufacturer_id', 'manufacturerId', ProductManufacturerDefinition::class))->addFlags(new ApiAware(), new Required()),
            (new ManyToOneAssociationField('supplier', 'supplier_id', SupplierDefinition::class, 'id', false))->addFlags(new ApiAware()),
            (new ManyToOneAssociationField('manufacturer', 'manufacturer_id', ProductManufacturerDefinition::class, 'id', false))->addFlags(new ApiAware()),
        ]);
    }
}
