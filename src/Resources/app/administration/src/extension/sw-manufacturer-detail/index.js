import template from './sw-manufacturer-detail.html.twig';

/* Manufacturer edit page: show linked PPOBase Supplier, no sync or core changes. */
const { Criteria } = Shopware.Data;
Shopware.Component.override('sw-manufacturer-detail', {
    template,
    inject: ['repositoryFactory'],
    data() { return { ppobaseSupplier: null }; },
    watch: {
        manufacturerId: {
            immediate: true,
            handler() { this.loadPpobaseSupplier(); },
        },
    },
    methods: {
        async loadPpobaseSupplier() {
            this.ppobaseSupplier = null;
            if (!this.manufacturerId) return;
            try {
                const criteria = new Criteria(1, 1);
                criteria.addFilter(Criteria.equals('manufacturerId', this.manufacturerId));
                criteria.addAssociation('supplier');
                const result = await this.repositoryFactory.create('ppobase_supplier_manufacturer').search(criteria, Shopware.Context.api);
                this.ppobaseSupplier = result.first()?.supplier || null;
            } catch (error) {
                // The native Manufacturer detail page must keep working without PPOBase permissions.
            }
        },
    },
});
