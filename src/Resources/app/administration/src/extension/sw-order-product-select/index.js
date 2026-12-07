// Existing order lines retain Shopware's edit semantics (their stock is already
// reserved). Only new product selections for PPOBase manual orders are filtered.
Shopware.Component.override('sw-order-product-select', {
    computed: {
        productCriteria() {
            const criteria = this.$super('productCriteria');
            const order = Shopware.Store.get('swOrderDetail').order;
            if (order?.customFields?.ppobase_manual_order !== 'yes') return criteria;

            const { Criteria } = Shopware.Data;
            criteria.addFilter(Criteria.range('visibilities.visibility', { gte: 10 }));
            criteria.addFilter(Criteria.multi('OR', [
                Criteria.equals('isCloseout', false),
                Criteria.equals('available', true)
            ]));
            return criteria;
        }
    }
});
