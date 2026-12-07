/**
 * Bulk Manufacturer import for PPOBase.
 * Manufacturer and Supplier data are imported once and remain independently editable.
 */
import template from './ppobase-manufacturer-import.html.twig';

const { Component, Mixin } = Shopware;
const { Criteria } = Shopware.Data;

Component.register('ppobase-manufacturer-import', {
    template,
    inject: ['repositoryFactory'],
    mixins: [Mixin.getByName('notification')],

    data() {
        return {
            manufacturers: [],
            selected: {},
            linkedManufacturerIds: [],
            suppliers: [],
            searchTerm: '',
            bulkSupplierId: null,
            page: 1,
            limit: 50,
            total: 0,
            isLoading: false,
            importing: false,
            results: [],
        };
    },

    computed: {
        manufacturerRepository() { return this.repositoryFactory.create('product_manufacturer'); },
        supplierRepository() { return this.repositoryFactory.create('ppobase_supplier'); },
        productRepository() { return this.repositoryFactory.create('product'); },
        supplierProductRepository() { return this.repositoryFactory.create('ppobase_supplier_product'); },
        manufacturerLinkRepository() { return this.repositoryFactory.create('ppobase_supplier_manufacturer'); },
        selectedRows() { return Object.values(this.selected); },
        selectedCount() { return this.selectedRows.length; },
        unconfiguredCount() {
            return this.selectedRows.filter(row => row.mode === 'existing' && !row.supplierId).length;
        },
    },

    created() { this.load(); },

    methods: {
        // Refresh the existing links and Supplier selector before each import session.
        async load() {
            this.isLoading = true;
            try {
                const context = Shopware.Context.api;
                const supplierRows = [];
                let supplierPage = 1;
                while (true) {
                    const batch = await this.supplierRepository.search(new Criteria(supplierPage, 100), context);
                    supplierRows.push(...batch);
                    if (supplierRows.length >= batch.total || batch.length === 0) break;
                    supplierPage += 1;
                }
                this.suppliers = supplierRows.sort((a, b) => (a.companyTradeName || '').localeCompare(b.companyTradeName || ''));
                // Existing original links are migrated into the many-to-one mapping table.
                const linkedIds = [];
                let linkPage = 1;
                while (true) {
                    const batch = await this.manufacturerLinkRepository.search(new Criteria(linkPage, 100), context);
                    linkedIds.push(...[...batch].map(link => link.manufacturerId));
                    if (linkedIds.length >= batch.total || batch.length === 0) break;
                    linkPage += 1;
                }
                this.linkedManufacturerIds = linkedIds;
                const criteria = new Criteria(this.page, this.limit);
                if (this.searchTerm.trim()) criteria.setTerm(this.searchTerm.trim());
                criteria.addSorting(Criteria.sort('name', 'ASC'));
                const result = await this.manufacturerRepository.search(criteria, context);
                this.manufacturers = [...result];
                this.total = result.total;
            } catch (error) {
                this.createNotificationError({ title: 'Unable to load manufacturers', message: error.message });
            } finally { this.isLoading = false; }
        },

        onSearch() { this.page = 1; this.load(); },
        nextPage() { if (this.page * this.limit < this.total) { this.page += 1; this.load(); } },
        previousPage() { if (this.page > 1) { this.page -= 1; this.load(); } },
        isLinked(manufacturer) { return this.linkedManufacturerIds.includes(manufacturer.id); },
        isSelected(manufacturer) { return !!this.selected[manufacturer.id]; },
        toggleSelection(manufacturer) {
            if (this.importing || this.isLinked(manufacturer)) return;
            const next = { ...this.selected };
            if (next[manufacturer.id]) delete next[manufacturer.id];
            else next[manufacturer.id] = { id: manufacturer.id, name: manufacturer.translated?.name || manufacturer.name, mode: 'existing', supplierId: null, status: 'pending', message: '' };
            this.selected = next;
        },
        updateRow(id, changes) {
            if (!this.selected[id]) return;
            this.selected = { ...this.selected, [id]: { ...this.selected[id], ...changes } };
        },
        // Assign several Manufacturers to one existing Supplier in a single action.
        assignBulkSupplier() {
            if (!this.bulkSupplierId || this.importing) return;
            const next = {};
            for (const [id, row] of Object.entries(this.selected)) {
                next[id] = { ...row, mode: 'existing', supplierId: this.bulkSupplierId };
            }
            this.selected = next;
        },
        clearSelection() { if (!this.importing) this.selected = {}; },

        // Read every Manufacturer product, including variants where manufacturerId is set.
        async linkProducts(manufacturerId, supplierId) {
            const context = Shopware.Context.api;
            let page = 1;
            let created = 0;
            while (true) {
                const criteria = new Criteria(page, 100);
                criteria.addFilter(Criteria.equals('manufacturerId', manufacturerId));
                const products = await this.productRepository.search(criteria, context);
                if (!products.length) break;
                const ids = products.map(item => item.id);
                const existing = new Criteria(1, 500);
                existing.addFilter(Criteria.equals('supplierId', supplierId));
                existing.addFilter(Criteria.equalsAny('productId', ids));
                const mapped = await this.supplierProductRepository.search(existing, context);
                const existingIds = new Set([...mapped].map(row => row.productId));
                for (const product of products) {
                    if (existingIds.has(product.id)) continue;
                    const mapping = this.supplierProductRepository.create(context);
                    mapping.supplierId = supplierId;
                    mapping.productId = product.id;
                    await this.supplierProductRepository.save(mapping, context);
                    created += 1;
                }
                if (products.length < 100) break;
                page += 1;
            }
            return created;
        },

        async importRow(row) {
            const context = Shopware.Context.api;
            // One Manufacturer belongs to one Supplier, while Suppliers can have many Manufacturers.
            const criteria = new Criteria(1, 1);
            criteria.addFilter(Criteria.equals('manufacturerId', row.id));
            if ((await this.manufacturerLinkRepository.search(criteria, context)).total > 0) {
                throw new Error('Manufacturer is already linked to a PPOBase Supplier.');
            }
            let supplier;
            if (row.mode === 'existing') {
                if (!row.supplierId) throw new Error('Select an existing Supplier.');
                // Do not change any Supplier fields when linking another Manufacturer.
                supplier = await this.supplierRepository.get(row.supplierId, context);
            } else {
                const manufacturer = await this.manufacturerRepository.get(row.id, context);
                supplier = this.supplierRepository.create(context);
                supplier.active = true;
                supplier.companyTradeName = manufacturer.translated?.name || manufacturer.name;
                supplier.companyOfficialName = supplier.companyTradeName;
                supplier.website = manufacturer.link || null;
                supplier.currency = Shopware.Context.app.systemCurrencyISOCode || 'EUR';
                // Keep the legacy primary logo visible for newly created Suppliers.
                supplier.manufacturerId = manufacturer.id;
                await this.supplierRepository.save(supplier, context);
            }
            const link = this.manufacturerLinkRepository.create(context);
            link.supplierId = supplier.id;
            link.manufacturerId = row.id;
            await this.manufacturerLinkRepository.save(link, context);
            try {
                const products = await this.linkProducts(row.id, supplier.id);
                return `${supplier.companyTradeName}: ${products} product links added.`;
            } catch (error) {
                // Preserve Supplier/product records and make partial failures visible.
                throw new Error(`Supplier linked, product import incomplete: ${error.message}`);
            }
        },

        async importSelected() {
            if (this.importing || !this.selectedCount || this.unconfiguredCount) return;
            this.importing = true;
            this.results = [];
            try {
                // Sequential operations avoid simultaneously assigning the same Supplier.
                for (const row of this.selectedRows) {
                    try {
                        const message = await this.importRow(row);
                        this.results.push({ name: row.name, success: true, message });
                        this.linkedManufacturerIds.push(row.id);
                    } catch (error) {
                        this.results.push({ name: row.name, success: false, message: error.message });
                    }
                }
                const completed = this.results.filter(result => result.success).length;
                if (completed) this.createNotificationSuccess({ title: 'Manufacturer import', message: `${completed} of ${this.results.length} manufacturers imported.` });
                if (completed !== this.results.length) this.createNotificationError({ title: 'Some imports failed', message: 'Review the results below. Completed imports are retained.' });
                this.selected = {};
                await this.load();
            } finally { this.importing = false; }
        },
    },
});
