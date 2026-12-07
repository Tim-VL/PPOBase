import template from './ppobase-stocktaking-index.html.twig';

Shopware.Component.register('ppobase-stocktaking-index', {
    template,
    inject: ['ppobaseApiService'],
    mixins: [Shopware.Mixin.getByName('notification')],
    data() { return { rows: [], busy: false, filter: '' }; },
    computed: {
        openCount() { return this.rows.find(row => row.status === 'draft'); },
        closedRows() {
            const query = this.filter.toLowerCase();
            return this.rows.filter(row => row.status !== 'draft' &&
                (`${row.reference} ${row.name}`).toLowerCase().includes(query));
        },
    },
    created() { this.load(); },
    methods: {
        async load() {
            this.busy = true;
            try { this.rows = (await this.ppobaseApiService.stocktakingList()).data; }
            catch (error) { this.error(error); }
            finally { this.busy = false; }
        },
        async create() {
            this.busy = true;
            try {
                const result = await this.ppobaseApiService.stocktakingCreate();
                this.$router.push({ name: 'ppobase.stocktaking.detail', params: { id: result.data.id } });
            } catch (error) { this.error(error); }
            finally { this.busy = false; }
        },
        open(row) { this.$router.push({ name: 'ppobase.stocktaking.detail', params: { id: row.id } }); },
        async remove(row) {
            if (!window.confirm(`Delete draft ${row.reference}? This cannot be undone.`)) { return; }
            try { await this.ppobaseApiService.stocktakingDelete(row.id); await this.load(); }
            catch (error) { this.error(error); }
        },
        error(error) {
            this.createNotificationError({ title: 'Stocktaking', message: error.response?.data?.message || error.message });
        },
    },
});
