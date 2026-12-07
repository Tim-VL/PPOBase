/* PPOBase overview: live module counts and actionable queues. */
import './ppobase-overview.scss';
const { Component, Mixin } = Shopware;
const { Criteria } = Shopware.Data;

Component.register('ppobase-overview', {
    inject: ['repositoryFactory'],
    mixins: [Mixin.getByName('notification')],
    data() {
        return {
            loading: false,
            metrics: [
                { key: 'purchase', label: 'Purchase Orders', entity: 'ppobase_purchase_order', route: 'ppobase.purchase.order.list', count: null },
                { key: 'receipts', label: 'Goods Receipts', entity: 'ppobase_goods_receipt', route: 'ppobase.goods.receipt.list', count: null },
                { key: 'suppliers', label: 'Suppliers', entity: 'ppobase_supplier', route: 'ppobase.supplier.list', count: null },
                { key: 'stocktaking', label: 'Stocktaking', entity: null, route: 'ppobase.stocktaking.index', count: null },
                { key: 'manual', label: 'Manual Orders', entity: null, route: 'ppobase.manual.order.list', count: null },
                { key: 'reports', label: 'Sales Reports', entity: null, route: 'ppobase.sales.report.dashboard', count: null },
                { key: 'grouped', label: 'Grouped Products', entity: 'ppobase_grouped_product', route: 'ppobase.grouped.product.list', count: null },
                { key: 'stockBookings', label: 'Stock Bookings', entity: 'ppobase_stock_booking', route: 'ppobase.purchase.order.overview', count: null },
                { key: 'logs', label: 'Activity Logs', entity: 'ppobase_activity_log', route: 'ppobase.activity.log.list', count: null },
                { key: 'tabs', label: 'Product Tab Positions', entity: null, route: 'ppobase.tab.positions.index', count: null },
            ],
            actions: [],
        };
    },
    created() { this.refresh(); },
    methods: {
        async getTotal(entity, filters = []) {
            // Aggregates only: avoid downloading entire datasets for dashboard counts.
            const criteria = new Criteria(1, 1);
            criteria.setTotalCountMode(1);
            filters.forEach(f => criteria.addFilter(f));
            const result = await this.repositoryFactory.create(entity).search(criteria, Shopware.Context.api);
            return result.total;
        },
        async refresh() {
            this.loading = true;
            const entities = this.metrics.filter(item => item.entity);
            await Promise.all(entities.map(async item => {
                try { item.count = await this.getTotal(item.entity); }
                catch (error) { item.count = null; }
            }));
            const actionChecks = [
                { label: 'Open Purchase Orders', entity: 'ppobase_purchase_order',
                    filter: Criteria.equalsAny('status', ['draft', 'sent', 'partial']), route: 'ppobase.purchase.order.list' },
                { label: 'Open Goods Receipts', entity: 'ppobase_goods_receipt',
                    filter: Criteria.equals('status', 'draft'), route: 'ppobase.goods.receipt.list' },
            ];
            this.actions = [];
            for (const action of actionChecks) {
                try {
                    const count = await this.getTotal(action.entity, [action.filter]);
                    if (count > 0) this.actions.push({ label: action.label, count, route: action.route });
                } catch (error) { /* Optional metric cannot block overview. */ }
            }
            // Stocktaking is read via its existing API, if available.
            try {
                const service = Shopware.Service('ppobaseApiService');
                if (service && typeof service.stocktakingList === 'function') {
                    const result = await service.stocktakingList();
                    const counts = Array.isArray(result?.data) ? result.data : [];
                    const active = counts.filter(item => item.status === 'draft').length;
                    const metric = this.metrics.find(item => item.key === 'stocktaking');
                    if (metric) metric.count = counts.length;
                    if (active) this.actions.push({ label: 'Active Stocktaking', count: active, route: 'ppobase.stocktaking.index' });
                }
            } catch (error) { /* Optional Stocktaking module is not installed everywhere. */ }
            this.loading = false;
        },
        go(route) {
            if (this.$router.hasRoute(route)) this.$router.push({ name: route });
        },
    },
    template: `
        <sw-page class="ppobase-overview">
            <template #smart-bar-header>
                <h2>PPOBase Overview</h2>
            </template>
            <template #smart-bar-actions>
                <sw-button @click="refresh" :disabled="loading" :isLoading="loading">Refresh</sw-button>
            </template>
            <template #content>
                <div class="ppobase-overview__content">
                    <!-- Use the standard Shopware card presentation for all module tiles. -->
                    <section class="ppobase-overview__section" aria-labelledby="ppobase-overview-modules-title">
                        <h3 id="ppobase-overview-modules-title" class="ppobase-overview__heading">Modules</h3>
                        <div class="ppobase-overview__grid">
                            <sw-card
                                v-for="item in metrics"
                                :key="item.key"
                                class="ppobase-overview__module-card"
                                :isLoading="loading"
                            >
                                <button
                                    type="button"
                                    class="ppobase-overview__module-button"
                                    @click="go(item.route)"
                                >
                                    <span class="ppobase-overview__module-title">{{ item.label }}</span>
                                    <span class="ppobase-overview__module-number" v-if="item.count !== null">{{ item.count }}</span>
                                    <span class="ppobase-overview__module-link" v-else>Open module</span>
                                    <span class="ppobase-overview__module-footer">View details</span>
                                </button>
                            </sw-card>
                        </div>
                    </section>

                    <section class="ppobase-overview__section" aria-labelledby="ppobase-overview-actions-title">
                        <h3 id="ppobase-overview-actions-title" class="ppobase-overview__heading">Open actions</h3>
                        <sw-card :isLoading="loading" class="ppobase-overview__actions-card">
                            <p v-if="!actions.length" class="ppobase-overview__empty">No open actions found.</p>
                            <button
                                v-for="action in actions"
                                :key="action.label"
                                type="button"
                                class="ppobase-overview__action"
                                @click="go(action.route)"
                            >
                                <span class="ppobase-overview__action-label">{{ action.label }}</span>
                                <span class="ppobase-overview__action-count">{{ action.count }}</span>
                            </button>
                        </sw-card>
                    </section>
                </div>
            </template>
        </sw-page>`,
});
