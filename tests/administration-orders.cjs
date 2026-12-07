// Run from the project root: node custom/plugins/PPOBase/tests/administration-orders.cjs
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.resolve(__dirname, '../../../..');
const source = path.resolve(__dirname, '../src/Resources/app/administration/src');
const definitions = {};
let editingOrder = null;
class Criteria {
    constructor(page, limit) { this.page = page; this.limit = limit; this.filters = []; this.sortings = []; }
    addFilter(filter) { this.filters.push(filter); }
    addSorting(sorting) { this.sortings.push(sorting); }
    setTotalCountMode(mode) { this.totalCountMode = mode; }
    static equals(field, value) { return { field, value }; }
    static sort(field, direction) { return { field, direction }; }
    static range(field, parameters) { return { field, parameters }; }
    static multi(operator, queries) { return { operator, queries }; }
}
const sandbox = {
    template: '', setTimeout, clearTimeout,
    Shopware: {
        Component: {
            register(name, definition) { definitions[name] = definition; },
            override(name, definition) { definitions[name] = definition; },
            extend(name, parent, definition) { definitions[name] = { ...definition, parent }; }
        },
        Mixin: { getByName() { return {}; } },
        Data: { Criteria }, State: { get() { return {}; } }, Context: { api: {} },
        Store: { get() { return { order: editingOrder }; } }
    }
};
vm.createContext(sandbox);
for (const module of ['manual-order-create', 'purchase-order-detail', 'purchase-order-create']) {
    const group = module.startsWith('manual') ? 'manual-order' : 'purchase-order';
    const file = path.join(source, `module/ppobase-${group}/page/ppobase-${module}/index.js`);
    vm.runInContext(fs.readFileSync(file, 'utf8').replace(/^import .*;\r?\n/gm, ''), sandbox, { filename: file });
}
const productPurchasePath = path.join(source, 'component/ppobase-product/ppobase-product-purchase');
vm.runInContext(fs.readFileSync(path.join(productPurchasePath, 'index.js'), 'utf8').replace(/^import .*;\r?\n/gm, ''), sandbox);
vm.runInContext(fs.readFileSync(path.join(source, 'extension/sw-order-product-select/index.js'), 'utf8'), sandbox);
function instance(name, extra = {}) {
    const definition = definitions[name];
    const parent = definition.parent ? definitions[definition.parent] : {};
    const result = {
        ...(parent.data?.() || {}), ...definition.data(),
        $tc(key) { return key; }, notifications: [],
        createNotificationError(value) { this.notifications.push(value); },
        createNotificationWarning(value) { this.notifications.push(value); },
        createNotificationInfo(value) { this.notifications.push(value); },
        ...extra
    };
    for (const [key, method] of Object.entries({ ...parent.methods, ...definition.methods })) result[key] = method.bind(result);
    for (const [key, computed] of Object.entries({ ...parent.computed, ...definition.computed })) {
        Object.defineProperty(result, key, { get: computed.bind(result), configurable: true });
    }
    return result;
}
function deferred() {
    let resolve, reject;
    const promise = new Promise((yes, no) => { resolve = yes; reject = no; });
    return { promise, resolve, reject };
}
function parent() {
    return { manualItemId: 'parent', productId: 'bundle', quantity: 2, taxRate: 19, ppobaseRemovedGroupedChildProductIds: [] };
}
function response(id) {
    return { success: true, data: [{ childProductId: id, productName: id, quantity: 3 }] };
}

(async () => {
    const requests = [];
    const form = instance('ppobase-manual-order-create', {
        ppobaseApiService: {
            getManualOrderGroupedProducts(...args) { const pending = deferred(); requests.push({ ...pending, args }); return pending.promise; },
            getShippingMethods() { return Promise.resolve({ success: true, data: [] }); },
            getPaymentMethods() { return Promise.resolve({ success: true, data: [] }); },
            getCustomerAddresses() { return Promise.resolve({ success: true, data: [] }); }
        }
    });
    form.salesChannelId = 'channel-a';
    form.selectedCustomer = { id: 'customer' };
    form.shippingAddressId = 'address';
    const paid = parent();
    form.orderItems = [paid];
    const first = form.addGroupedChildrenForParent(paid);
    assert.deepEqual(requests[0].args, ['bundle', 'channel-a', 'customer', 'address']);
    form.salesChannelId = 'channel-b';
    const second = form.refreshGroupedChildren();
    requests[1].resolve(response('new-channel-child'));
    await second;
    requests[0].resolve(response('stale-child'));
    await first;
    assert.deepEqual(form.orderItems.map(item => item.productId), ['bundle', 'new-channel-child']);
    assert.equal(form.orderItems[1].quantity, 6);
    assert.equal(form.orderItems[1].unitPrice, 0);
    assert.equal(form.groupedLoadingCount, 0);

    const removedRequest = form.addGroupedChildrenForParent(paid);
    form.onRemoveItem(0);
    requests[2].resolve(response('orphan'));
    await removedRequest;
    assert.equal(form.orderItems.length, 0, 'A pending request must not restore removed items.');

    form.orderItems = [parent()];
    const failed = form.refreshGroupedChildren();
    requests[3].reject(new Error('Unavailable'));
    await failed;
    assert.equal(form.groupedLoadError, true);
    assert.ok(!form.canCreate, 'Do not submit before bundle availability is checked.');
    form.orderItems[0].ppobaseRemovedGroupedChildProductIds = ['removed-child'];
    const retry = form.refreshGroupedChildren();
    requests[4].resolve(response('removed-child'));
    await retry;
    assert.equal(form.orderItems.length, 1, 'Explicitly removed grouped children must stay removed.');
    assert.equal(form.groupedLoadError, false);

    form.orderItems = [];
    form.salesChannels = [{ id: 'bound-channel' }];
    form.customerAddresses = [{ id: 'old-address' }];
    form.onSelectCustomer({ id: 'bound-customer', boundSalesChannelId: 'bound-channel' });
    assert.equal(form.salesChannelId, 'bound-channel');
    assert.equal(form.shippingAddressId, null);
    assert.equal(form.customerAddresses.length, 0);
    form.onSalesChannelChange('wrong-channel');
    assert.equal(form.salesChannelId, 'bound-channel', 'Bound customers must retain their required channel.');
    form.onChangeCustomer();
    form.onSalesChannelChange('other-channel');
    assert.equal(form.salesChannelId, 'other-channel', 'An unbound customer/channel selection must remain possible.');

    form.salesChannelId = null;
    form.salesChannelChosenByUser = false;
    form.salesChannels = [{ id: 'registered-channel' }, { id: 'other-channel' }];
    form.onSelectCustomer({ id: 'unbound', salesChannelId: 'registered-channel', boundSalesChannelId: null });
    assert.equal(form.salesChannelId, 'registered-channel', 'Customer-first selection must use the registered channel for unbound customers.');
    form.onSalesChannelChange('other-channel', true);
    form.onSelectCustomer({ id: 'unbound', salesChannelId: 'registered-channel', boundSalesChannelId: null });
    assert.equal(form.salesChannelId, 'registered-channel', 'Customer channel must take precedence over an automatic plugin default.');
    form.onSalesChannelChange('other-channel');
    form.onSelectCustomer({ id: 'unbound-2', salesChannelId: 'registered-channel', boundSalesChannelId: null });
    assert.equal(form.salesChannelId, 'other-channel', 'An explicitly selected compatible channel must be retained.');

    const previews = [];
    form.ppobaseApiService.previewManualOrder = payload => {
        const pending = deferred(); previews.push({ ...pending, payload }); return pending.promise;
    };
    form.shippingMethodId = 'shipping';
    form.paymentMethodId = 'payment';
    form.repriceOnContextChange = false;
    form.orderItems = [{ ...parent(), unitPrice: 12 }];
    const previewData = {
        success: true, data: {
            shippingMethods: [{ id: 'shipping' }], paymentMethods: [{ id: 'payment' }],
            products: { bundle: { price: 12, minPurchase: 1, maxPurchase: 10, purchaseSteps: 1, taxRate: 19 } },
            errors: []
        }
    };
    const previewing = form.refreshOrderContext();
    assert.ok(!form.canCreate, 'Creation must wait for the current context to finish validation.');
    previews[0].resolve(previewData);
    await previewing;
    assert.ok(form.canCreate, 'A validated customer/cart/channel context can be submitted.');
    form.shippingAddressId = 'another-address';
    assert.ok(!form.canCreate, 'A context change must invalidate submission immediately.');
    const oldPreview = form.refreshOrderContext();
    form.shippingAddressId = 'latest-address';
    const currentPreview = form.refreshOrderContext();
    previews[2].resolve(previewData);
    await currentPreview;
    previews[1].resolve({ success: true, data: { ...previewData.data, errors: ['Old address error'] } });
    await oldPreview;
    assert.equal(form.contextErrors.length, 0, 'Old preview responses must not replace the current address results.');
    const unavailablePreview = form.refreshOrderContext();
    previews[3].resolve({ success: true, data: { ...previewData.data, products: {} } });
    await unavailablePreview;
    assert.equal(form.orderItems[0].availabilityError, true);
    assert.ok(!form.canCreate, 'Products missing from the channel must block submission visibly.');
    const blockedPreview = form.refreshOrderContext();
    previews[4].resolve({ success: true, data: { ...previewData.data, errors: ['Shipping method not available for this address.'] } });
    await blockedPreview;
    assert.equal(form.contextErrors[0], 'Shipping method not available for this address.');
    assert.ok(!form.canCreate, 'Specific cart errors must be shown before submission.');

    const editCriteria = definitions['sw-order-product-select'].computed.productCriteria;
    editingOrder = { salesChannelId: 'saved-channel', customFields: { ppobase_manual_order: 'yes' } };
    const baseCriteria = new Criteria();
    baseCriteria.addFilter(Criteria.equals('visibilities.salesChannelId', editingOrder.salesChannelId));
    const scopedCriteria = editCriteria.call({ $super: () => baseCriteria });
    assert.equal(scopedCriteria.filters[0].value, 'saved-channel', 'Editing must preserve the existing order channel.');
    assert.equal(scopedCriteria.filters[1].parameters.gte, 10);
    assert.equal(scopedCriteria.filters[2].queries[1].field, 'available');
    editingOrder = { customFields: {} };
    assert.equal(editCriteria.call({ $super: () => new Criteria() }).filters.length, 0, 'Only PPOBase manual-order product selections are changed.');

    const detail = instance('ppobase-purchase-order-detail');
    detail.purchaseOrder = {
        poNumber: 'PO-001', supplier: { companyTradeName: 'Supplier', vatPercent: 19 }, total: 500,
        items: [
            { productName: 'Wooden lid', productNumber: 'LID', quantityOrdered: 2, taxRate: 19 },
            { productName: 'Wooden hammer', productNumber: 'HAM', quantityOrdered: 3, taxRate: 19 }
        ]
    };
    assert.equal(detail.pageTitle, 'PO-001 — Supplier');
    detail.itemFilters = { productName: 'WOODEN', productNumber: 'lid' };
    assert.equal(detail.sortedItems.length, 1);
    assert.equal(detail.sortedItems[0].productNumber, 'LID');
    detail.itemFilters = { quantityOrdered: '3', taxPercent: '19' };
    assert.equal(detail.sortedItems[0].productNumber, 'HAM');
    detail.itemFilters = { productName: 'missing' };
    assert.equal(detail.sortedItems.length, 0);
    assert.equal(detail.purchaseOrder.items.length, 2, 'Filters must not remove order items.');
    assert.equal(detail.purchaseOrder.total, 500, 'Filtering must not change totals.');

    const suppliers = [];
    const existingOrders = [];
    const create = instance('ppobase-purchase-order-create', {
        repositoryFactory: { create(entity) {
            if (entity === 'ppobase_supplier') return { get(id) { const pending = deferred(); suppliers.push({ ...pending, id }); return pending.promise; } };
            return {
                create() { return {}; },
                search(criteria) { const pending = deferred(); existingOrders.push({ ...pending, criteria }); return pending.promise; }
            };
        } }
    });
    create.generatePoNumber = async () => 'PO-002';
    const oldSelection = create.onSupplierSelected('old-supplier');
    const newSelection = create.onSupplierSelected('new-supplier');
    suppliers[1].resolve({ id: 'new-supplier', companyTradeName: 'New supplier' });
    existingOrders[1].resolve(Object.assign([{ id: 'existing', poNumber: 'PO-001' }], { total: 7 }));
    await newSelection;
    suppliers[0].resolve({ id: 'old-supplier', companyTradeName: 'Old supplier' });
    existingOrders[0].resolve(Object.assign([], { total: 0 }));
    await oldSelection;
    assert.equal(create.purchaseOrder.supplierId, 'new-supplier');
    assert.equal(create.existingSupplierOrderCount, 7, 'Warning must reflect the most recently selected supplier.');
    assert.equal(existingOrders[1].criteria.filters[0].value, 'new-supplier');
    assert.equal(create.pageTitle, 'PO-002 — New supplier');

    const draftRequests = [];
    const submissions = [];
    const purchaseTab = instance('ppobase-product-purchase', {
        $route: { params: { id: 'product' } },
        repositoryFactory: { create() { return {
            search(criteria) {
                const pending = deferred();
                draftRequests.push({ ...pending, criteria });
                return pending.promise;
            }
        }; } },
        ppobaseApiService: {
            async addProductToPo(productId, payload) {
                submissions.push({ productId, payload });
                return { success: true, data: { poNumber: 'PO-002' } };
            }
        }
    });
    purchaseTab.createNotificationSuccess = () => {};
    purchaseTab.loadPurchaseOrders = async () => {};
    purchaseTab.suppliers = [{ supplierId: 'supplier-a' }, { supplierId: 'supplier-b' }];
    const opening = purchaseTab.onOpenAddToPoModal();
    assert.equal(purchaseTab.isLoadingDraftPos, true);
    await purchaseTab.onAddToPo();
    assert.equal(submissions.length, 0, 'Wait for existing drafts before submitting.');
    assert.equal(draftRequests[0].criteria.filters[0].value, 'supplier-a');
    assert.equal(draftRequests[0].criteria.filters[1].value, 'draft');
    assert.equal(draftRequests[0].criteria.sortings[0].field, 'createdAt');
    assert.equal(draftRequests[0].criteria.sortings[0].direction, 'DESC');
    draftRequests[0].resolve([{ id: 'newest-draft' }, { id: 'older-draft' }]);
    await opening;
    assert.equal(purchaseTab.addToPoForm.purchaseOrderId, 'newest-draft');
    await purchaseTab.onAddToPo();
    assert.equal(submissions[0].payload.purchaseOrderId, 'newest-draft', 'Submit the preselected existing PO.');
    purchaseTab.addToPoForm.purchaseOrderId = 'older-draft';
    await purchaseTab.onAddToPo();
    assert.equal(submissions[1].payload.purchaseOrderId, 'older-draft', 'Allow a different draft to be selected.');
    purchaseTab.addToPoForm.purchaseOrderId = null;
    await purchaseTab.onAddToPo();
    assert.equal(submissions[2].payload.purchaseOrderId, null, 'Allow explicitly creating a new PO.');

    const staleLookup = purchaseTab.loadDraftPosForSupplier();
    purchaseTab.addToPoForm.supplierId = 'supplier-b';
    const currentLookup = purchaseTab.loadDraftPosForSupplier();
    assert.equal(purchaseTab.addToPoForm.purchaseOrderId, null, 'Changing suppliers must immediately clear the previous PO.');
    draftRequests[2].resolve([{ id: 'supplier-b-draft' }]);
    await currentLookup;
    draftRequests[1].resolve([{ id: 'supplier-a-draft' }]);
    await staleLookup;
    assert.equal(purchaseTab.addToPoForm.purchaseOrderId, 'supplier-b-draft', 'Ignore late results for the previous supplier.');
    const emptyLookup = purchaseTab.loadDraftPosForSupplier();
    draftRequests[3].resolve([]);
    await emptyLookup;
    assert.equal(purchaseTab.addToPoForm.purchaseOrderId, null, 'No drafts means create a new PO.');
    const failedLookup = purchaseTab.loadDraftPosForSupplier();
    draftRequests[4].reject(new Error('Network error'));
    await failedLookup;
    assert.equal(purchaseTab.draftPosLoadFailed, true);
    const countBeforeFailedSubmit = submissions.length;
    await purchaseTab.onAddToPo();
    assert.equal(submissions.length, countBeforeFailedSubmit, 'A failed lookup must not silently create a duplicate PO.');
    const retried = purchaseTab.loadDraftPosForSupplier();
    draftRequests[5].resolve([{ id: 'retried-draft' }]);
    await retried;
    assert.equal(purchaseTab.draftPosLoadFailed, false);
    assert.equal(purchaseTab.addToPoForm.purchaseOrderId, 'retried-draft');
    purchaseTab.addToPoForm.supplierId = null;
    await purchaseTab.loadDraftPosForSupplier();
    assert.equal(purchaseTab.addToPoForm.purchaseOrderId, null);
    assert.equal(purchaseTab.draftPurchaseOrders.length, 0);

    // Compile the changed templates without running an administration build.
    const { compileTemplate } = require(path.join(root, 'vendor/shopware/administration/Resources/app/administration/node_modules/@vue/compiler-sfc'));
    for (const module of ['manual-order-create', 'manual-order-detail', 'manual-order-list', 'purchase-order-create', 'purchase-order-detail']) {
        const group = module.startsWith('manual') ? 'manual-order' : 'purchase-order';
        const file = path.join(source, `module/ppobase-${group}/page/ppobase-${module}/ppobase-${module}.html.twig`);
        const result = compileTemplate({ source: fs.readFileSync(file, 'utf8').replace(/{%[\s\S]*?%}/g, ''), filename: file, id: module });
        assert.deepEqual(result.errors, [], `Template must compile: ${module}`);
    }
    const productTemplate = path.join(productPurchasePath, 'ppobase-product-purchase.html.twig');
    assert.deepEqual(compileTemplate({ source: fs.readFileSync(productTemplate, 'utf8'), filename: productTemplate, id: 'product-purchase' }).errors, []);
    console.log('Administration order behavior and template compilation checks passed.');
})().catch(error => { console.error(error); process.exitCode = 1; });
