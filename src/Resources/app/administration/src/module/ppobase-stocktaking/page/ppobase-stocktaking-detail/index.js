import './ppobase-stocktaking-detail.scss';
import template from './ppobase-stocktaking-detail.html.twig';

Shopware.Component.register('ppobase-stocktaking-detail', {
    template,
    inject: ['ppobaseApiService'],
    mixins: [Shopware.Mixin.getByName('notification')],
    props: { countId: { type: String, required: true } },
    data() {
        return {
            count: { items: [] }, search: '', matches: [], current: null, quantity: null,
            busy: false, notice: '', preview: null, bookMode: 'counted', confirmZero: false, confirmChanges: false,
            previousUpdatedAt: null, barcodeModalOpen: false, unknownBarcode: '',
            barcodeProductSearch: '', barcodeMatches: [], barcodeProduct: null,
        };
    },
    computed: {
        isDraft() { return this.count.status === 'draft'; },
        diff() { return this.current ? Number(this.quantity || 0) - Number(this.current.stock || 0) : 0; },
        columns() { return [
            { property: 'sku', label: 'SKU', primary: true },
            { property: 'name', label: 'Product' },
            { property: 'purchasePrice', label: 'Purchase price' },
            { property: 'ean', label: 'EAN' },
            { property: 'stockAtCount', label: 'Original stock' },
            { property: 'countedStock', label: 'New stock' },
            { property: 'difference', label: 'Difference' },
            { property: 'updatedAt', label: 'Last changed' },
        ]; },
        countedItems() { return (this.count.items || []).map(item => ({
            ...item, difference: Number(item.countedStock) - Number(item.stockAtCount),
        })); },
    },
    created() { this.load(); },
    mounted() { this.focusSearch(); },
    methods: {
        focusSearch() {
            this.$nextTick(() => {
                if (this.isDraft && !this.barcodeModalOpen && !this.current) {
                    this.$refs.barcode?.focus();
                }
            });
        },
        async load() {
            this.busy = true;
            try { this.count = (await this.ppobaseApiService.stocktakingGet(this.countId)).data; }
            catch (error) { this.error(error); }
            finally {
                this.busy = false;
                // The scan field is rendered only after the draft has loaded.
                // Focus it after Vue has created the field, not on initial mount.
                if (this.isDraft && !this.barcodeModalOpen) { this.focusSearch(); }
            }
        },
        async find() {
            if (!this.isDraft || !this.search.trim()) { return; }
            this.current = null; this.notice = ''; this.matches = [];
            try {
                // Reload teammates' changes before deciding whether a barcode was already counted.
                const latest = (await this.ppobaseApiService.stocktakingGet(this.countId)).data;
                this.count.items = latest.items;
                const result = (await this.ppobaseApiService.stocktakingSearch(this.search.trim())).data;
                this.matches = result;
                // Barcode readers usually append Enter. Exact EAN or SKU selects immediately.
                const exact = result.filter(row => row.ean === this.search.trim() || row.sku === this.search.trim() || row.extraBarcodeMatched);
                if (exact.length === 1) { this.select(exact[0]); }
                else if (exact.length > 1) { this.matches = exact; this.notice = 'Barcode matches multiple products. Select the correct one.'; }
                else if (!result.length) {
                    this.notice = 'Barcode or product not found.';
                    this.unknownBarcode = this.search.trim();
                }
            } catch (error) { this.error(error); }
        },
        openBarcodeModal() {
            if (!this.unknownBarcode) { return; }
            this.barcodeModalOpen = true;
            this.barcodeProduct = null;
            this.barcodeProductSearch = '';
            this.barcodeMatches = [];
            // Focus the product lookup after the Shopware modal has rendered.
            this.$nextTick(() => {
                const input = this.$refs.barcodeProductInput;
                input?.focus();
            });
        },
        closeBarcodeModal() {
            this.barcodeModalOpen = false;
            this.barcodeProduct = null;
            this.barcodeMatches = [];
            this.focusSearch();
        },
        async findBarcodeProduct() {
            if (!this.barcodeProductSearch.trim()) { return; }
            try {
                this.barcodeMatches = (await this.ppobaseApiService.stocktakingSearch(this.barcodeProductSearch.trim())).data;
            } catch (error) { this.error(error); }
        },
        async saveBarcodeLink() {
            if (!this.barcodeProduct || this.busy) { return; }
            this.busy = true;
            try {
                const result = (await this.ppobaseApiService.stocktakingLinkBarcode(
                    this.unknownBarcode, this.barcodeProduct.id)).data;
                this.closeBarcodeModal();
                this.search = result.barcode;
                this.unknownBarcode = '';
                this.select(result.product);
                this.createNotificationSuccess({ title: 'Barcode linked',
                    message: 'Extra barcode saved; Shopware EAN unchanged.' });
            } catch (error) { this.error(error); }
            finally { this.busy = false; }
        },
        select(product) {
            this.current = product; this.matches = []; this.preview = null; this.unknownBarcode = ''; 
            const previous = (this.count.items || []).find(item => item.productId === product.id);
            this.notice = previous ? 'Product already counted. Update the existing quantity.' : '';
            this.previousUpdatedAt = previous?.updatedAt || null;
            this.quantity = previous ? Number(previous.countedStock) : null;
            this.$nextTick(() => this.$refs.quantity?.focus());
        },
        cancelSelection() { this.current = null; this.search = ''; this.notice = ''; this.unknownBarcode = ''; this.focusSearch(); },
        async saveItem() {
            if (!this.current || !Number.isInteger(Number(this.quantity)) || this.quantity === null ||
                this.quantity === '' || Number(this.quantity) < 0) {
                this.notice = 'Enter a whole number, zero or higher.'; return;
            }
            this.busy = true;
            try {
                this.count = (await this.ppobaseApiService.stocktakingSave(this.countId,
                    { productId: this.current.id, countedStock: Number(this.quantity),
                      expectedItemUpdatedAt: this.previousUpdatedAt })).data;
                this.cancelSelection(); this.preview = null;
            } catch (error) { this.error(error); }
            finally { this.busy = false; this.focusSearch(); }
        },
        async refresh() { await this.load(); this.focusSearch(); },
        async saveDraft({ silent = false } = {}) {
            // Booking saves the name first, without showing a misleading Draft saved notification.
            try {
                this.count = (await this.ppobaseApiService.stocktakingSave(this.countId,
                    { name: this.count.name })).data;
                if (!silent) {
                    this.createNotificationSuccess({ title: 'Saved', message: 'Draft saved.' });
                }
            } catch (error) { this.error(error); error._ppobaseAlreadyNotified = true; throw error; }
            if (!silent) { this.focusSearch(); }
        },
        async selectItem(row) {
            const match = (await this.ppobaseApiService.stocktakingSearch(row.sku)).data.find(p => p.id === row.productId);
            if (match) { this.select(match); }
            else { this.notice = 'This product is no longer active; it cannot be edited.'; }
        },
        async remove(row) {
            if (!window.confirm(`Remove ${row.sku} from this count?`)) { return; }
            try { this.count = (await this.ppobaseApiService.stocktakingRemoveItem(this.countId, row.productId)).data;
                this.preview = null;
            } catch (error) { this.error(error); }
            this.focusSearch();
        },
        async checkBook() {
            if (this.busy || !this.isDraft) { return; }
            this.busy = true;
            this.preview = null;
            try {
                // Save pending count metadata, then open a visible confirmation modal.
                await this.saveDraft({ silent: true });
                this.preview = (await this.ppobaseApiService.stocktakingPreview(this.countId)).data;
                this.bookMode = 'counted'; // Only counted products are booked by default.
                this.confirmZero = false;
                this.confirmChanges = false;
            } catch (error) {
                // saveDraft already displays API errors; preview errors need their own notice.
                if (!error._ppobaseAlreadyNotified) { this.error(error); }
            } finally {
                this.busy = false;
            }
        },
        closeBookingPreview() {
            this.preview = null;
            this.confirmZero = false;
            this.confirmChanges = false;
            this.focusSearch();
        },
        async book() {
            if (!this.preview || !this.confirmChanges || (this.bookMode === 'all' && !this.confirmZero) || this.busy) { return; }
            this.busy = true;
            try {
                this.count = (await this.ppobaseApiService.stocktakingBook(this.countId, {
                    bookMode: this.bookMode, // Server also enforces this selection.
                    confirmUncountedZero: this.bookMode === 'all' && this.confirmZero,
                    confirmStockChanges: this.confirmChanges,
                    expectedUncounted: this.preview.uncounted,
                    expectedChanged: this.preview.stockChanged.length,
                    expectedTotal: this.preview.totalProducts,
                    confirmationToken: this.preview.confirmationToken,
                })).data;
                this.preview = null;
                this.createNotificationSuccess({ title: 'Booked', message: 'Stocktaking closed.' });
            } catch (error) { this.preview = null; this.error(error); }
            finally { this.busy = false; }
        },
        async exportExcel() {
            if (this.isDraft) { await this.saveDraft(); }
            try {
                const blob = await this.ppobaseApiService.stocktakingExport(this.countId);
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a'); a.href = url;
                a.download = `${this.count.reference}.xlsx`; a.click();
                URL.revokeObjectURL(url);
            } catch (error) { this.error(error); }
        },
        error(error) { this.createNotificationError({ title: 'Stocktaking',
            message: error.response?.data?.message || error.message }); },
    },
});
