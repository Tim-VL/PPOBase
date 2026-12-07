import template from './ppobase-manual-order-create.html.twig';
import './ppobase-manual-order-create.scss';

var ShopwareComponent = Shopware.Component;
var ShopwareMixin = Shopware.Mixin;

var ShopwareCriteria = Shopware.Data.Criteria;

ShopwareComponent.register('ppobase-manual-order-create', {
    template: template,

    inject: ['ppobaseApiService', 'repositoryFactory'],

    mixins: [ShopwareMixin.getByName('notification')],

    data: function() {
        return {
            isLoading: false,
            isCreating: false,

            // Sales Channel
            salesChannelId: null,
            salesChannelChosenByUser: false,
            salesChannels: [],

            // Customer
            selectedCustomer: null,
            customerSearchTerm: '',
            customerSearchResults: [],
            customerSearchLoading: false,
            showCustomerResults: false,
            showNewCustomerForm: false,
            newCustomerValidationActive: false,
            newCustomer: {
                salutationId: null,
                firstName: '',
                lastName: '',
                email: '',
                phone: '',
                company: '',
                street: '',
                zipcode: '',
                city: '',
                countryId: null
            },
            savingCustomer: false,

            // Shipping
            shippingMethodId: null,
            shippingMethods: [],
            shippingDate: null,
            shippingCosts: 0,
            shippingAddressId: null,
            customerAddresses: [],
            showNewAddressForm: false,
            newAddressValidationActive: false,
            newAddress: {
                salutationId: null,
                firstName: '',
                lastName: '',
                street: '',
                additionalAddressLine1: '',
                zipcode: '',
                city: '',
                countryId: null,
                phone: '',
                company: ''
            },
            savingAddress: false,

            // Payment
            paymentMethodId: null,
            paymentMethods: [],

            // Items
            productSearchTerm: '',
            productSearchResults: [],
            productSearchLoading: false,
            showProductResults: false,
            orderItems: [],
            manualOrderItemCounter: 0,
            groupedContextVersion: 0,
            groupedLoadingCount: 0,
            groupedLoadError: false,
            isContextLoading: false,
            contextLoadError: '',
            contextErrors: [],
            contextRequestId: 0,
            validatedContextSignature: null,
            contextRefreshTimeout: null,
            repriceOnContextChange: false,

            // Options
            orderReference: '',
            notes: '',
            sendConfirmation: false,

            // Debounce timers
            customerSearchTimeout: null,
            productSearchTimeout: null
        };
    },

    computed: {
        orderContextSignature: function() {
            return JSON.stringify(this.getContextPayload());
        },
        salesChannelRepository: function() {
            return this.repositoryFactory.create('sales_channel');
        },

        configuredSalesChannelId: function() {
            var state = Shopware.State.get('systemConfig') || {};
            return state['PPOBase.config.defaultSalesChannelId'] || null;
        },

        subtotal: function() {
            var total = 0;
            for (var i = 0; i < this.orderItems.length; i++) {
                total += this.orderItems[i].lineTotal;
            }
            return Math.round(total * 100) / 100;
        },

        taxAmount: function() {
            var total = 0;
            // Tax on line items (extracted from gross price)
            for (var i = 0; i < this.orderItems.length; i++) {
                var item = this.orderItems[i];
                var tax = item.lineTotal * (item.taxRate / (100 + item.taxRate));
                total += tax;
            }
            // Tax on shipping costs (uses first item's tax rate, same as backend)
            var shipping = Number(this.shippingCosts) || 0;
            if (shipping > 0 && this.orderItems.length > 0) {
                var shippingTaxRate = this.orderItems[0].taxRate || 0;
                total += shipping - (shipping / (1 + shippingTaxRate / 100));
            }
            return Math.round(total * 100) / 100;
        },

        grandTotal: function() {
            return Math.round((this.subtotal + (Number(this.shippingCosts) || 0)) * 100) / 100;
        },

        shippingAddressOptions: function() {
            var options = [
                { value: null, label: this.$tc('ppobase-manual-order.create.optionDefaultAddress') }
            ];
            for (var i = 0; i < this.customerAddresses.length; i++) {
                var addr = this.customerAddresses[i];
                var label = addr.street + ', ' + addr.zipcode + ' ' + addr.city;
                if (addr.countryName) {
                    label += ', ' + addr.countryName;
                }
                options.push({ value: addr.id, label: label });
            }
            return options;
        },

        canCreate: function() {
            return this.salesChannelId &&
                   this.selectedCustomer &&
                   this.orderItems.length > 0 &&
                   this.shippingMethodId &&
                   this.paymentMethodId &&
                   (!this.selectedCustomer.boundSalesChannelId || this.selectedCustomer.boundSalesChannelId === this.salesChannelId) &&
                   this.groupedLoadingCount === 0 &&
                   !this.groupedLoadError &&
                   !this.isContextLoading && !this.contextLoadError && this.contextErrors.length === 0 &&
                   this.validatedContextSignature === this.orderContextSignature &&
                   !this.orderItems.some(item => item.availabilityError) &&
                   !this.isCreating;
        }
    },

    watch: {
        orderContextSignature: function() {
            this.scheduleContextRefresh();
        }
    },

    created: function() {
        this.loadSalesChannels();
    },

    beforeUnmount: function() {
        if (this.customerSearchTimeout) clearTimeout(this.customerSearchTimeout);
        if (this.productSearchTimeout) clearTimeout(this.productSearchTimeout);
        if (this.contextRefreshTimeout) clearTimeout(this.contextRefreshTimeout);
        this.contextRequestId += 1;
    },

    methods: {
        getContextPayload: function() {
            return {
                salesChannelId: this.salesChannelId,
                customerId: this.selectedCustomer?.id || null,
                shippingAddressId: this.shippingAddressId || null,
                shippingMethodId: this.shippingMethodId || null,
                paymentMethodId: this.paymentMethodId || null,
                shippingCosts: this.shippingCosts,
                items: this.orderItems.filter(item => !item.ppobaseGroupedChild).map(item => ({
                    productId: item.productId, quantity: item.quantity, unitPrice: item.unitPrice,
                    ppobaseRemovedGroupedChildProductIds: item.ppobaseRemovedGroupedChildProductIds || []
                }))
            };
        },

        scheduleContextRefresh: function() {
            clearTimeout(this.contextRefreshTimeout);
            this.contextRequestId += 1;
            this.validatedContextSignature = null;
            this.contextErrors = [];
            this.contextLoadError = '';
            this.productSearchResults = [];
            this.showProductResults = false;
            this.isContextLoading = !!this.salesChannelId;
            if (!this.salesChannelId) return;
            this.contextRefreshTimeout = setTimeout(() => this.refreshOrderContext(), 200);
        },

        refreshOrderContext: async function() {
            clearTimeout(this.contextRefreshTimeout);
            if (!this.salesChannelId) return;
            var requestId = ++this.contextRequestId;
            var signature = this.orderContextSignature;
            this.isContextLoading = true;
            this.contextLoadError = '';
            try {
                var response = await this.ppobaseApiService.previewManualOrder(this.getContextPayload());
                if (requestId !== this.contextRequestId || signature !== this.orderContextSignature) return;
                if (!response.success) throw new Error(response.error);
                var data = response.data;
                this.shippingMethods = data.shippingMethods;
                this.paymentMethods = data.paymentMethods;
                var choose = function(current, methods, defaultId) {
                    if (methods.some(method => method.id === current)) return current;
                    return methods.some(method => method.id === defaultId) ? defaultId : (methods[0]?.id || null);
                };
                this.shippingMethodId = choose(this.shippingMethodId, this.shippingMethods, data.defaultShippingMethodId);
                this.paymentMethodId = choose(this.paymentMethodId, this.paymentMethods, data.defaultPaymentMethodId);
                this.contextErrors = data.errors || [];
                for (var item of this.orderItems.filter(item => !item.ppobaseGroupedChild)) {
                    var product = data.products[item.productId];
                    item.availabilityError = !product;
                    if (!product) continue;
                    item.minPurchase = product.minPurchase;
                    item.maxPurchase = product.maxPurchase;
                    item.purchaseSteps = product.purchaseSteps;
                    item.taxRate = product.taxRate;
                    var boundedQuantity = Math.max(product.minPurchase, Math.min(item.quantity, product.maxPurchase));
                    var normalizedQuantity = product.minPurchase + Math.floor((boundedQuantity - product.minPurchase) / product.purchaseSteps) * product.purchaseSteps;
                    if (item.quantity !== normalizedQuantity) {
                        item.quantity = normalizedQuantity;
                        this.syncGroupedChildrenForParent(item);
                    }
                    if (this.repriceOnContextChange) item.unitPrice = product.price;
                    item.lineTotal = Math.round(item.unitPrice * item.quantity * 100) / 100;
                }
                this.repriceOnContextChange = false;
                if (signature !== this.orderContextSignature) {
                    this.scheduleContextRefresh();
                } else {
                    this.validatedContextSignature = signature;
                }
            } catch (error) {
                if (requestId !== this.contextRequestId || signature !== this.orderContextSignature) return;
                this.contextLoadError = error.response?.data?.error || error.message;
                this.shippingMethods = [];
                this.paymentMethods = [];
            } finally {
                if (requestId === this.contextRequestId) this.isContextLoading = false;
            }
        },

        selectCustomerSalesChannel: function() {
            var customer = this.selectedCustomer;
            var channelId = customer?.boundSalesChannelId || (!this.salesChannelChosenByUser ? customer?.salesChannelId : null);
            if (!channelId || channelId === this.salesChannelId) return;
            if (this.salesChannels.some(channel => channel.id === channelId)) {
                this.onSalesChannelChange(channelId, true);
            } else if (customer?.boundSalesChannelId) {
                this.createNotificationError({ message: this.$tc('ppobase-manual-order.create.customerChannelUnavailable') });
            }
        },

        // === Sales Channel ===
        loadSalesChannels: async function() {
            var me = this;
            try {
                var response = await me.ppobaseApiService.getSalesChannels();
                if (!response.success) throw new Error(response.error);
                me.salesChannels = response.data;
                me.selectCustomerSalesChannel();

                // Auto-select if plugin config has a default sales channel
                var configuredId = me.configuredSalesChannelId;
                if (!me.salesChannelId && !me.selectedCustomer && configuredId && me.salesChannels.some(function(sc) { return sc.id === configuredId; })) {
                    me.onSalesChannelChange(configuredId, true);
                }
            } catch (error) {
                me.createNotificationError({ message: error.response?.data?.error || error.message });
            }
        },

        onSalesChannelChange: function(value, automatic = false) {
            if (this.selectedCustomer && this.selectedCustomer.boundSalesChannelId && this.selectedCustomer.boundSalesChannelId !== value) {
                this.createNotificationWarning({
                    message: this.$tc('ppobase-manual-order.create.customerChannelRequired')
                });
                return;
            }
            if (!automatic) this.salesChannelChosenByUser = !!value;
            this.salesChannelId = value;
            this.repriceOnContextChange = true;
            this.productSearchResults = [];
            this.showProductResults = false;
            this.shippingMethodId = null;
            this.paymentMethodId = null;
            this.shippingMethods = [];
            this.paymentMethods = [];

            this.refreshGroupedChildren();
        },

        onShippingMethodChange: function(value) {
            this.shippingMethodId = value;
        },

        onShippingAddressChange: function(value) {
            this.shippingAddressId = value;
            this.refreshGroupedChildren();
        },

        onPaymentMethodChange: function(value) {
            this.paymentMethodId = value;
        },

        // === Customer Search ===
        onCustomerSearchInput: function(value) {
            this.customerSearchTerm = value;
            var me = this;

            if (me.customerSearchTimeout) clearTimeout(me.customerSearchTimeout);

            if (!value || value.length < 2) {
                me.customerSearchResults = [];
                me.showCustomerResults = false;
                return;
            }

            me.customerSearchTimeout = setTimeout(function() {
                me.customerSearchLoading = true;
                me.ppobaseApiService.searchOrderCustomers(value).then(function(response) {
                    if (response.success) {
                        me.customerSearchResults = response.data;
                        me.showCustomerResults = true;
                    }
                    me.customerSearchLoading = false;
                }).catch(function() {
                    me.customerSearchLoading = false;
                });
            }, 300);
        },

        onSelectCustomer: function(customer) {
            this.selectedCustomer = customer;
            this.customerAddresses = [];
            this.shippingAddressId = null;
            this.showNewAddressForm = false;
            this.showCustomerResults = false;
            this.customerSearchTerm = '';
            this.customerSearchResults = [];
            this.showNewCustomerForm = false;

            this.selectCustomerSalesChannel();
            this.refreshGroupedChildren();
            this.loadCustomerAddresses(customer.id);
        },

        onChangeCustomer: function() {
            this.selectedCustomer = null;
            this.customerAddresses = [];
            this.shippingAddressId = null;
            this.showNewAddressForm = false;
            this.refreshGroupedChildren();
        },

        onToggleNewCustomerForm: function() {
            this.showNewCustomerForm = !this.showNewCustomerForm;
            this.showCustomerResults = false;
            if (!this.showNewCustomerForm) {
                this.newCustomerValidationActive = false;
            }
        },

        onSaveNewCustomer: function() {
            var me = this;

            if (!me.salesChannelId) {
                me.createNotificationError({
                    title: me.$tc('ppobase-manual-order.create.validationError'),
                    message: me.$tc('ppobase-manual-order.create.salesChannelRequiredMsg')
                });
                return;
            }

            me.newCustomerValidationActive = true;

            if (!me.newCustomer.salutationId ||
                !me.newCustomer.firstName ||
                !me.newCustomer.lastName ||
                !me.newCustomer.email ||
                !me.newCustomer.street ||
                !me.newCustomer.zipcode ||
                !me.newCustomer.city ||
                !me.newCustomer.countryId
            ) {
                me.createNotificationError({
                    title: me.$tc('ppobase-manual-order.create.validationError'),
                    message: 'Please fill all required customer fields.'
                });
                return;
            }

            me.savingCustomer = true;

            var data = Object.assign({}, me.newCustomer, { salesChannelId: me.salesChannelId });

            me.ppobaseApiService.createInlineCustomer(data).then(function(response) {
                me.savingCustomer = false;
                if (response.success) {
                    me.createNotificationSuccess({
                        title: me.$tc('ppobase-manual-order.create.successTitle'),
                        message: me.$tc('ppobase-manual-order.create.customerCreatedMessage')
                    });

                    var customer = {
                        id: response.customerId,
                        firstName: me.newCustomer.firstName,
                        lastName: me.newCustomer.lastName,
                        email: me.newCustomer.email,
                        customerNumber: '',
                        company: me.newCustomer.company,
                        salesChannelId: me.salesChannelId
                    };
                    me.onSelectCustomer(customer);

                    // Reset form
                    me.newCustomerValidationActive = false;
                    me.newCustomer = {
                        salutationId: null,
                        firstName: '',
                        lastName: '',
                        email: '',
                        phone: '',
                        company: '',
                        street: '',
                        zipcode: '',
                        city: '',
                        countryId: null
                    };
                }
            }).catch(function(err) {
                me.savingCustomer = false;
                me.createNotificationError({
                    title: me.$tc('ppobase-manual-order.create.errorTitle'),
                    message: err.response && err.response.data && err.response.data.error ? err.response.data.error : me.$tc('ppobase-manual-order.create.errorMessage')
                });
            });
        },

        loadCustomerAddresses: function(customerId) {
            var me = this;
            me.ppobaseApiService.getCustomerAddresses(customerId).then(function(response) {
                if (response.success && me.selectedCustomer && me.selectedCustomer.id === customerId) {
                    me.customerAddresses = response.data;
                }
            });
        },

        // === Shipping Address ===
        onToggleNewAddressForm: function() {
            this.showNewAddressForm = !this.showNewAddressForm;
            if (!this.showNewAddressForm) {
                this.newAddressValidationActive = false;
            }
        },

        onCancelNewAddress: function() {
            this.showNewAddressForm = false;
            this.newAddressValidationActive = false;
        },

        onSaveNewAddress: function() {
            var me = this;

            if (!me.selectedCustomer) return;

            me.newAddressValidationActive = true;

            if (!me.newAddress.salutationId ||
                !me.newAddress.firstName ||
                !me.newAddress.lastName ||
                !me.newAddress.street ||
                !me.newAddress.zipcode ||
                !me.newAddress.city ||
                !me.newAddress.countryId
            ) {
                me.createNotificationError({
                    title: me.$tc('ppobase-manual-order.create.validationError'),
                    message: 'Please fill all required address fields.'
                });
                return;
            }

            me.savingAddress = true;

            me.ppobaseApiService.createCustomerAddress(me.selectedCustomer.id, me.newAddress).then(function(response) {
                me.savingAddress = false;
                if (response.success) {
                    me.createNotificationSuccess({
                        title: me.$tc('ppobase-manual-order.create.successTitle'),
                        message: me.$tc('ppobase-manual-order.create.addressCreatedMessage')
                    });

                    // Reload addresses and auto-select new one
                    me.loadCustomerAddresses(me.selectedCustomer.id);
                    me.shippingAddressId = response.addressId;
                    me.refreshGroupedChildren();
                    me.showNewAddressForm = false;
                    me.newAddressValidationActive = false;

                    // Reset form
                    me.newAddress = {
                        salutationId: null,
                        firstName: '',
                        lastName: '',
                        street: '',
                        additionalAddressLine1: '',
                        zipcode: '',
                        city: '',
                        countryId: null,
                        phone: '',
                        company: ''
                    };
                }
            }).catch(function(err) {
                me.savingAddress = false;
                me.createNotificationError({
                    title: me.$tc('ppobase-manual-order.create.errorTitle'),
                    message: err.response && err.response.data && err.response.data.error ? err.response.data.error : 'Failed to create address.'
                });
            });
        },

        // === Product Search ===
        onProductSearchInput: function(value) {
            this.productSearchTerm = value;
            var me = this;

            if (me.productSearchTimeout) clearTimeout(me.productSearchTimeout);

            if (!value || value.length < 2 || !me.salesChannelId) {
                me.productSearchResults = [];
                me.showProductResults = false;
                return;
            }

            me.productSearchTimeout = setTimeout(function() {
                var salesChannelId = me.salesChannelId;
                var signature = me.orderContextSignature;
                me.productSearchLoading = true;
                me.ppobaseApiService.searchOrderProducts(value, salesChannelId, me.getContextPayload()).then(function(response) {
                    if (response.success && signature === me.orderContextSignature && value === me.productSearchTerm) {
                        me.productSearchResults = response.data;
                        me.showProductResults = true;
                    }
                    me.productSearchLoading = false;
                }).catch(function(error) {
                    me.productSearchLoading = false;
                    me.createNotificationError({ message: error.response?.data?.error || error.message });
                });
            }, 300);
        },

        onSelectProduct: async function(product) {
            // Check if product already in list
            for (var i = 0; i < this.orderItems.length; i++) {
                if (this.orderItems[i].productId === product.id && !this.orderItems[i].ppobaseGroupedChild) {
                    this.onItemQuantityChange(i, this.orderItems[i].quantity + (this.orderItems[i].purchaseSteps || 1));
                    this.showProductResults = false;
                    this.productSearchTerm = '';
                    return;
                }
            }

            var parentItem = {
                manualItemId: this.createManualItemId(),
                productId: product.id,
                productName: product.name,
                productNumber: product.productNumber,
                unitPrice: product.price,
                quantity: product.minPurchase || 1,
                minPurchase: product.minPurchase || 1,
                maxPurchase: product.maxPurchase,
                purchaseSteps: product.purchaseSteps || 1,
                taxRate: product.taxRate,
                lineTotal: product.price * (product.minPurchase || 1),
                ppobaseRemovedGroupedChildProductIds: []
            };

            this.orderItems.push(parentItem);
            await this.addGroupedChildrenForParent(parentItem);

            this.showProductResults = false;
            this.productSearchTerm = '';
            this.productSearchResults = [];
        },

        onItemPriceChange: function(index, value) {
            if (this.orderItems[index].ppobaseGroupedChild) {
                return;
            }
            this.orderItems[index].unitPrice = Number(value) || 0;
            this.recalcLineTotal(index);
        },

        onItemQuantityChange: function(index, value) {
            if (this.orderItems[index].ppobaseGroupedChild) {
                return;
            }
            var qty = parseInt(value) || 1;
            var item = this.orderItems[index];
            var minimum = item.minPurchase || 1;
            var steps = item.purchaseSteps || 1;
            qty = Math.max(minimum, Math.min(qty, item.maxPurchase ?? Number.MAX_SAFE_INTEGER));
            qty = minimum + Math.floor((qty - minimum) / steps) * steps;
            this.orderItems[index].quantity = qty;
            this.recalcLineTotal(index);
            this.syncGroupedChildrenForParent(this.orderItems[index]);
        },

        recalcLineTotal: function(index) {
            var item = this.orderItems[index];
            item.lineTotal = Math.round(item.unitPrice * item.quantity * 100) / 100;
        },

        onRemoveItem: function(index) {
            var item = this.orderItems[index];
            if (item && item.ppobaseGroupedChild) {
                this.rememberRemovedGroupedChild(item);
                this.orderItems.splice(index, 1);
                return;
            }

            if (item) {
                this.orderItems = this.orderItems.filter(function(orderItem) {
                    return orderItem.manualItemId !== item.manualItemId
                        && orderItem.ppobaseGroupedParentItemId !== item.manualItemId;
                });
                return;
            }

            this.orderItems.splice(index, 1);
        },

        createManualItemId: function() {
            this.manualOrderItemCounter += 1;
            return 'manual-' + Date.now() + '-' + this.manualOrderItemCounter;
        },

        refreshGroupedChildren: async function() {
            this.groupedContextVersion += 1;
            this.groupedLoadError = false;
            this.orderItems = this.orderItems.filter(function(item) { return !item.ppobaseGroupedChild; });
            if (!this.salesChannelId) return;
            await Promise.all(this.orderItems.map(parent => this.addGroupedChildrenForParent(parent)));
        },

        addGroupedChildrenForParent: async function(parentItem) {
            if (!this.salesChannelId) return;
            var contextVersion = this.groupedContextVersion;
            var requestId = (parentItem.groupedRequestId || 0) + 1;
            parentItem.groupedRequestId = requestId;
            this.groupedLoadingCount += 1;
            try {
                var response = await this.ppobaseApiService.getManualOrderGroupedProducts(
                    parentItem.productId, this.salesChannelId,
                    this.selectedCustomer ? this.selectedCustomer.id : null, this.shippingAddressId
                );
                if (contextVersion !== this.groupedContextVersion || requestId !== parentItem.groupedRequestId ||
                    !this.orderItems.some(item => item.manualItemId === parentItem.manualItemId)) {
                    return;
                }
                if (!response || !response.success) throw new Error(response && response.error);
                this.orderItems = this.orderItems.filter(item => item.ppobaseGroupedParentItemId !== parentItem.manualItemId);

                var children = response.data || [];
                for (var i = 0; i < children.length; i++) {
                    var child = children[i];
                    if (!child.childProductId || this.isGroupedChildRemoved(parentItem, child.childProductId)) {
                        continue;
                    }

                    this.orderItems.push({
                        manualItemId: this.createManualItemId(),
                        productId: child.childProductId,
                        productName: child.productName,
                        productNumber: child.productNumber,
                        unitPrice: 0,
                        quantity: parentItem.quantity * (parseInt(child.quantity, 10) || 1),
                        taxRate: parentItem.taxRate || 0,
                        lineTotal: 0,
                        ppobaseGroupedChild: true,
                        ppobaseGroupedParentItemId: parentItem.manualItemId,
                        ppobaseGroupedParentProductId: parentItem.productId,
                        ppobaseChildBaseQty: parseInt(child.quantity, 10) || 1
                    });
                }
            } catch (error) {
                if (contextVersion !== this.groupedContextVersion || requestId !== parentItem.groupedRequestId ||
                    !this.orderItems.some(item => item.manualItemId === parentItem.manualItemId)) return;
                this.groupedLoadError = true;
                this.createNotificationError({
                    title: this.$tc('ppobase-manual-order.create.errorTitle'),
                    message: error.response?.data?.error || error.message || this.$tc('ppobase-manual-order.create.errorMessage')
                });
            } finally {
                this.groupedLoadingCount -= 1;
            }
        },

        syncGroupedChildrenForParent: function(parentItem) {
            if (!parentItem || !parentItem.manualItemId) {
                return;
            }

            for (var i = 0; i < this.orderItems.length; i++) {
                var child = this.orderItems[i];
                if (child.ppobaseGroupedParentItemId !== parentItem.manualItemId) {
                    continue;
                }

                child.quantity = parentItem.quantity * (child.ppobaseChildBaseQty || 1);
                child.unitPrice = 0;
                child.lineTotal = 0;
            }
            return this.addGroupedChildrenForParent(parentItem);
        },

        rememberRemovedGroupedChild: function(childItem) {
            var parentItem = null;
            for (var i = 0; i < this.orderItems.length; i++) {
                if (this.orderItems[i].manualItemId === childItem.ppobaseGroupedParentItemId) {
                    parentItem = this.orderItems[i];
                    break;
                }
            }

            if (!parentItem) {
                return;
            }

            if (!Array.isArray(parentItem.ppobaseRemovedGroupedChildProductIds)) {
                parentItem.ppobaseRemovedGroupedChildProductIds = [];
            }

            if (parentItem.ppobaseRemovedGroupedChildProductIds.indexOf(childItem.productId) === -1) {
                parentItem.ppobaseRemovedGroupedChildProductIds.push(childItem.productId);
            }
        },

        isGroupedChildRemoved: function(parentItem, childProductId) {
            return Array.isArray(parentItem.ppobaseRemovedGroupedChildProductIds)
                && parentItem.ppobaseRemovedGroupedChildProductIds.indexOf(childProductId) !== -1;
        },

        // === Create Order ===
        onCreateOrder: function() {
            var me = this;
            if (!me.canCreate) return;

            // Validate
            if (!me.salesChannelId) {
                me.createNotificationError({ title: me.$tc('ppobase-manual-order.create.validationError'), message: me.$tc('ppobase-manual-order.create.salesChannelRequiredMsg') });
                return;
            }
            if (!me.selectedCustomer) {
                me.createNotificationError({ title: me.$tc('ppobase-manual-order.create.validationError'), message: me.$tc('ppobase-manual-order.create.customerRequiredMsg') });
                return;
            }
            if (me.orderItems.length === 0) {
                me.createNotificationError({ title: me.$tc('ppobase-manual-order.create.validationError'), message: me.$tc('ppobase-manual-order.create.itemsRequiredMsg') });
                return;
            }
            if (!me.shippingMethodId) {
                me.createNotificationError({ title: me.$tc('ppobase-manual-order.create.validationError'), message: me.$tc('ppobase-manual-order.create.shippingRequiredMsg') });
                return;
            }
            if (!me.paymentMethodId) {
                me.createNotificationError({ title: me.$tc('ppobase-manual-order.create.validationError'), message: me.$tc('ppobase-manual-order.create.paymentRequiredMsg') });
                return;
            }

            var items = [];
            for (var i = 0; i < me.orderItems.length; i++) {
                var item = me.orderItems[i];
                items.push({
                    productId: item.productId,
                    quantity: item.quantity,
                    unitPrice: item.ppobaseGroupedChild ? 0 : item.unitPrice,
                    ppobaseGroupedChild: item.ppobaseGroupedChild === true,
                    ppobaseGroupedParentProductId: item.ppobaseGroupedParentProductId || null,
                    ppobaseChildBaseQty: item.ppobaseChildBaseQty || null,
                    ppobaseRemovedGroupedChildProductIds: item.ppobaseRemovedGroupedChildProductIds || []
                });
            }

            if (items.length === 0) {
                me.createNotificationError({ title: me.$tc('ppobase-manual-order.create.validationError'), message: me.$tc('ppobase-manual-order.create.itemsRequiredMsg') });
                return;
            }

            var payload = {
                salesChannelId: me.salesChannelId,
                customerId: me.selectedCustomer.id,
                shippingMethodId: me.shippingMethodId,
                paymentMethodId: me.paymentMethodId,
                shippingAddressId: me.shippingAddressId || null,
                billingAddressId: null,
                shippingCosts: me.shippingCosts || 0,
                orderReference: me.orderReference || null,
                shippingDate: me.shippingDate || null,
                notes: me.notes || null,
                sendConfirmation: me.sendConfirmation,
                items: items
            };

            me.isCreating = true;

            me.ppobaseApiService.createManualOrder(payload).then(function(response) {
                me.isCreating = false;
                if (response.success) {
                    me.createNotificationSuccess({
                        title: me.$tc('ppobase-manual-order.create.successTitle'),
                        message: me.$tc('ppobase-manual-order.create.successMessage') + ' ' + response.orderNumber
                    });
                    me.$router.push({ name: 'ppobase.manual.order.list' });
                } else {
                    me.createNotificationError({
                        title: me.$tc('ppobase-manual-order.create.errorTitle'),
                        message: response.error || me.$tc('ppobase-manual-order.create.errorMessage')
                    });
                }
            }).catch(function(err) {
                me.isCreating = false;
                var msg = me.$tc('ppobase-manual-order.create.errorMessage');
                if (err.response && err.response.data && err.response.data.error) {
                    msg = err.response.data.error;
                }
                me.createNotificationError({
                    title: me.$tc('ppobase-manual-order.create.errorTitle'),
                    message: msg
                });
            });
        },

        resetForm: function() {
            this.selectedCustomer = null;
            this.customerSearchTerm = '';
            this.customerSearchResults = [];
            this.showNewCustomerForm = false;
            this.shippingMethodId = null;
            this.shippingDate = null;
            this.shippingCosts = 0;
            this.shippingAddressId = null;
            this.customerAddresses = [];
            this.showNewAddressForm = false;
            this.paymentMethodId = null;
            this.orderItems = [];
            this.orderReference = '';
            this.notes = '';
            this.sendConfirmation = false;
            this.productSearchTerm = '';
            this.productSearchResults = [];
        },

        onCancel: function() {
            this.$router.push({ name: 'ppobase.manual.order.list' });
        },

        formatPrice: function(value) {
            if (value === null || value === undefined) return '0.00';
            return Number(value).toFixed(2);
        },

        requiredFieldError: function(active, value) {
            if (!active) return null;
            if (value === null || value === undefined) return { code: 'REQUIRED', detail: 'This field is required.' };
            if (typeof value === 'string' && value.trim() === '') return { code: 'REQUIRED', detail: 'This field is required.' };
            return null;
        }
    }
});
