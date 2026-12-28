<template>
    <div class="shadow-lg ns-box w-[95vw] md:w-[85vw] lg:w-[70vw] h-[80vh] flex flex-col overflow-hidden">
        <div class="p-2 flex justify-between text-fontcolor items-center ns-box-header border-b">
            <h3 class="font-semibold">{{ __( 'Orders' ) }}</h3>
            <div>
                <ns-close-button @click="popup.close()"></ns-close-button>
            </div>
        </div>
        <div class="p-2 flex overflow-hidden flex-auto gap-2">
            <div class="w-1/2 flex flex-col overflow-hidden border-r">
                <ns-tabs :active="active" @changeTab="setActiveTab( $event )">
                    <ns-tabs-item identifier="ns.hold-orders" :label="__( 'On Hold' )" padding="p-0" class="flex flex-col overflow-hidden">
                        <ns-pos-pending-orders :orders="orders" :selected-order-id="selectedOrder ? selectedOrder.id : null" :save-detail="saveOrderDetail"
                            @selectOrder="selectOrder( $event )"
                            @searchOrder="searchOrder( $event )"
                            @printOrder="printOrder( $event )"
                            @proceedOpenOrder="proceedOpenOrder( $event )">
                        </ns-pos-pending-orders>
                    </ns-tabs-item>
                    <ns-tabs-item identifier="ns.unpaid-orders" :label="__( 'Unpaid' )" padding="p-0" class="flex flex-col overflow-hidden">
                        <ns-pos-pending-orders :orders="orders" :selected-order-id="selectedOrder ? selectedOrder.id : null" :save-detail="saveOrderDetail"
                            @selectOrder="selectOrder( $event )"
                            @searchOrder="searchOrder( $event )"
                            @printOrder="printOrder( $event )"
                            @proceedOpenOrder="proceedOpenOrder( $event )">
                        </ns-pos-pending-orders>
                    </ns-tabs-item>
                    <ns-tabs-item identifier="ns.partially-paid-orders" :label="__( 'Partially Paid' )" padding="p-0" class="flex flex-col overflow-hidden">
                        <ns-pos-pending-orders :orders="orders" :selected-order-id="selectedOrder ? selectedOrder.id : null" :save-detail="saveOrderDetail"
                            @selectOrder="selectOrder( $event )"
                            @searchOrder="searchOrder( $event )"
                            @printOrder="printOrder( $event )"
                            @proceedOpenOrder="proceedOpenOrder( $event )">
                        </ns-pos-pending-orders>
                    </ns-tabs-item>
                    <ns-tabs-item identifier="ns.orders" :label="__( 'History Orders' )" padding="p-0" class="flex flex-col overflow-hidden">
                        <div class="p-1 flex items-center justify-end gap-1 border-b text-xs">
                            <span class="mr-auto text-font">{{ __( 'Paid Orders' ) }}</span>
                            <button @click="historyRange = 30; loadOrderFromType( 'ns.orders' )" :class="historyRange === 30 ? 'info outline-hidden px-2 py-1' : 'outline-hidden px-2 py-1'">{{ __( 'Last 30 Days' ) }}</button>
                            <button @click="historyRange = 0; loadOrderFromType( 'ns.orders' )" :class="historyRange === 0 ? 'info outline-hidden px-2 py-1' : 'outline-hidden px-2 py-1'">{{ __( 'All' ) }}</button>
                        </div>
                        <ns-pos-pending-orders :orders="orders" :selected-order-id="selectedOrder ? selectedOrder.id : null" :save-detail="saveOrderDetail" :readonly="true"
                            @selectOrder="selectOrder( $event )"
                            @searchOrder="searchOrder( $event )"
                            @printOrder="printOrder( $event )"
                            @proceedOpenOrder="proceedOpenOrder( $event )">
                        </ns-pos-pending-orders>
                    </ns-tabs-item>
                </ns-tabs>
            </div>
            <div class="w-1/2 flex flex-col overflow-hidden ns-box-body">
                <div v-if="! selectedOrder" class="h-full flex items-center justify-center">
                    <h3 class="text-font">{{ __( 'Select an order to view its details.' ) }}</h3>
                </div>
                <template v-else>
                    <div class="p-2 border-b flex justify-between items-start">
                        <div class="overflow-hidden">
                            <h3 class="font-semibold text-fontcolor truncate" :title="selectedOrder.title">{{ selectedOrder.title || __( 'Untitled Order' ) }}</h3>
                            <p v-if="selectedOrder.note" class="text-xs text-font break-words">{{ selectedOrder.note }}</p>
                            <p class="text-xs text-font">{{ __( 'Code' ) }}: {{ selectedOrder.code }} | {{ __( 'Status' ) }}: {{ paymentStatusLabel }}</p>
                        </div>
                        <div class="flex flex-wrap justify-end gap-1 ml-2">
                            <ns-button type="warning" @click="printOrder( selectedOrder )">{{ __( 'Print' ) }}</ns-button>
                            <ns-button v-if="isHistoryTab && canRefund" type="info" @click="openRefundPopup( selectedOrder )">{{ __( 'Refunds' ) }}</ns-button>
                            <ns-button v-if="! isHistoryTab" type="success" @click="proceedOpenOrder( selectedOrder )">{{ __( 'Open' ) }}</ns-button>
                        </div>
                    </div>
                    <div class="p-2 overflow-y-auto flex-auto">
                        <div v-if="detailsLoading" class="flex justify-center p-4">
                            <ns-spinner></ns-spinner>
                        </div>
                        <template v-else>
                            <div id="pending-order-info" class="grid grid-cols-2 gap-x-3 gap-y-1 text-xs text-font mb-2">
                                <span>{{ __( 'Cashier' ) }}: <strong class="text-fontcolor">{{ cashierName }}</strong></span>
                                <span>{{ __( 'Customer' ) }}: <strong class="text-fontcolor">{{ customerName }}</strong></span>
                                <span>{{ __( 'Date' ) }}: {{ selectedOrder.created_at }}</span>
                                <span>{{ __( 'Type' ) }}: {{ orderTypeName }}</span>
                                <template v-if="isHistoryTab">
                                    <span>{{ __( 'Order Code' ) }}: {{ selectedOrder.code }}</span>
                                    <span>{{ __( 'Payment Status' ) }}: {{ paymentStatusLabel }}</span>
                                    <span v-if="selectedOrder.register">{{ __( 'Cash Register' ) }}: {{ selectedOrder.register.name }}</span>
                                    <span v-if="selectedOrder.note" class="col-span-2 break-words">{{ __( 'Note' ) }}: {{ selectedOrder.note }}</span>
                                </template>
                            </div>
                            <div id="pending-order-discount" v-if="isHoldTab" class="border p-2 mb-2 elevation-surface">
                                <div class="flex justify-between items-center mb-2">
                                    <strong class="text-fontcolor">{{ __( 'Discount' ) }}</strong>
                                    <button @click="toggleDiscountEditor()" class="info outline-hidden px-2 py-1 text-xs">
                                        <i class="las la-percent"></i> {{ __( 'Edit Discount' ) }}
                                    </button>
                                </div>
                                <p class="text-xs text-font">{{ __( 'Type' ) }}: {{ selectedOrder.discount_type || 'none' }} | {{ __( 'Value' ) }}: <ns-pos-amount :value="selectedOrder.discount" /></p>
                                <div v-if="discountEditor" class="flex flex-wrap gap-2 mt-2">
                                    <select v-model="discountType" class="p-1 border outline-hidden">
                                        <option value="none">{{ __( 'None' ) }}</option>
                                        <option value="flat">{{ __( 'Flat' ) }}</option>
                                        <option value="percentage">{{ __( 'Percentage' ) }}</option>
                                    </select>
                                    <input v-if="discountType !== 'none'" v-model="discountValue" type="number" min="0" step="0.01" class="p-1 border outline-hidden flex-auto">
                                    <button @click="saveDiscount()" :disabled="savingDiscount" class="info outline-hidden px-2 py-1">{{ __( 'Save' ) }}</button>
                                    <button @click="discountEditor = false" class="outline-hidden px-2 py-1">{{ __( 'Cancel' ) }}</button>
                                </div>
                            </div>
                            <table class="w-full text-sm mb-2">
                                <thead>
                                    <tr class="border-b text-font">
                                        <th class="text-left p-1">{{ __( 'Product' ) }}</th>
                                        <th class="text-right p-1">{{ __( 'Qty' ) }}</th>
                                        <th class="text-right p-1">{{ __( 'Unit Price' ) }}</th>
                                        <th class="text-right p-1">{{ __( 'Total' ) }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="product of selectedOrder.products" :key="product.id" class="border-b text-fontcolor">
                                        <td class="p-1">{{ product.name }}</td>
                                        <td class="text-right p-1">{{ product.quantity }}</td>
                                        <td class="text-right p-1"><ns-pos-amount :value="product.unit_price" /></td>
                                        <td class="text-right p-1"><ns-pos-amount :value="product.total_price" /></td>
                                    </tr>
                                    <tr v-if="! selectedOrder.products || selectedOrder.products.length === 0">
                                        <td colspan="4" class="p-2 text-center text-font">{{ __( 'No products on this order.' ) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                            <div id="pending-order-add-product" v-if="isHoldTab" class="mb-2">
                                <button @click="toggleProductPicker()" class="info outline-hidden px-2 py-1">
                                    <i class="las la-plus-circle"></i> {{ __( 'Add Product' ) }}
                                </button>
                                <div v-if="showProductPicker" class="border p-2 mt-2 elevation-surface">
                                    <div class="flex rounded border-2 input-group info mb-2">
                                        <input v-model="productSearch" @keyup.enter="searchProducts()" type="text" class="p-1 outline-hidden flex-auto" :placeholder="__( 'Search product by name, SKU or barcode' )">
                                        <button @click="searchProducts()" class="px-2"><i class="las la-search"></i></button>
                                    </div>
                                    <div v-if="productSearching" class="flex justify-center p-2">
                                        <ns-spinner></ns-spinner>
                                    </div>
                                    <ul v-else class="max-h-32 overflow-y-auto">
                                        <li v-for="product of productResults" :key="product.id" @click="chooseProduct( product )" class="cursor-pointer p-1 border-b text-fontcolor">
                                            {{ product.name }}
                                            <small class="text-xs text-font" v-if="product.unit_quantities && product.unit_quantities.length"><ns-pos-amount :value="product.unit_quantities[0].sale_price_edit || product.unit_quantities[0].sale_price" /></small>
                                        </li>
                                        <li v-if="productResults.length === 0" class="p-2 text-center text-font">{{ __( 'No product found.' ) }}</li>
                                    </ul>
                                    <div v-if="selectedProduct" class="flex flex-wrap gap-2 items-center mt-2">
                                        <span class="text-fontcolor text-sm flex-auto">{{ selectedProduct.name }}</span>
                                        <select v-if="selectedProduct.unit_quantities && selectedProduct.unit_quantities.length > 1" v-model="selectedUnitQuantityId" class="p-1 border outline-hidden">
                                            <option v-for="uq of selectedProduct.unit_quantities" :key="uq.id" :value="uq.id">{{ uq.unit ? uq.unit.name : uq.id }} - {{ nsCurrency( uq.sale_price_edit || uq.sale_price ) }}</option>
                                        </select>
                                        <input v-model.number="productQuantity" type="number" min="1" step="1" class="p-1 border outline-hidden w-20">
                                        <button @click="addSelectedProduct()" :disabled="addingProduct" class="success outline-hidden px-2 py-1">{{ __( 'Add to Order' ) }}</button>
                                    </div>
                                </div>
                            </div>
                            <div id="history-order-payments" v-if="isHistoryTab" class="border p-2 mb-2 elevation-surface">
                                <strong class="text-fontcolor text-sm">{{ __( 'Payments' ) }}</strong>
                                <table class="w-full text-sm mt-1">
                                    <thead>
                                        <tr class="border-b text-font">
                                            <th class="text-left p-1">{{ __( 'Payment Method' ) }}</th>
                                            <th class="text-left p-1">{{ __( 'Payment Account' ) }}</th>
                                            <th class="text-right p-1">{{ __( 'Amount' ) }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr v-for="payment of selectedOrder.payments" :key="payment.id" class="border-b text-fontcolor">
                                            <td class="p-1">{{ getPaymentLabel( payment ) }}</td>
                                            <td class="p-1">{{ getPaymentAccountLabel( payment ) }}</td>
                                            <td class="p-1 text-right"><ns-pos-amount :value="payment.value" /></td>
                                        </tr>
                                        <tr v-if="! selectedOrder.payments || selectedOrder.payments.length === 0">
                                            <td colspan="3" class="p-1 text-center text-font">{{ __( 'No Payment added.' ) }}</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                            <div id="history-order-details" v-if="isHistoryTab" class="border p-2 mb-2 elevation-surface">
                                <strong class="text-fontcolor text-sm">{{ __( 'Order Details' ) }}</strong>
                                <div class="grid grid-cols-2 gap-x-3 gap-y-1 text-xs text-font mt-1">
                                    <span>{{ __( 'Discount' ) }} ({{ discountTypeLabel }}): <ns-pos-amount :value="selectedOrder.discount" /></span>
                                    <span>{{ __( 'Coupons' ) }}: <ns-pos-amount :value="selectedOrder.total_coupons || 0" /></span>
                                    <span>{{ __( 'Tax' ) }}: <ns-pos-amount :value="selectedOrder.tax_value" /></span>
                                    <span>{{ __( 'Shipping' ) }}: <ns-pos-amount :value="selectedOrder.shipping" /></span>
                                    <span>{{ __( 'Subtotal' ) }}: <ns-pos-amount :value="selectedOrder.subtotal" /></span>
                                    <span class="font-bold text-fontcolor">{{ __( 'Total' ) }}: <ns-pos-amount :value="selectedOrder.total" /></span>
                                    <span>{{ __( 'Tendered' ) }}: <ns-pos-amount :value="selectedOrder.tendered" /></span>
                                    <span>{{ __( 'Change' ) }}: <ns-pos-amount :value="selectedOrder.change" /> ({{ changeMethodLabel }})</span>
                                    <span class="col-span-2">{{ __( 'Payment Account' ) }}: {{ paymentAccountsLabel }}</span>
                                </div>
                            </div>
                            <div id="history-order-refunds" v-if="isHistoryTab && selectedOrder.refunds && selectedOrder.refunds.length > 0" class="border p-2 mb-2 elevation-surface">
                                <strong class="text-fontcolor text-sm">{{ __( 'Refund Records' ) }}</strong>
                                <table class="w-full text-xs mt-1">
                                    <thead>
                                        <tr class="border-b text-font">
                                            <th class="text-left p-1">{{ __( 'Payment Method' ) }}</th>
                                            <th class="text-right p-1">{{ __( 'Total' ) }}</th>
                                            <th class="text-left p-1">{{ __( 'Date' ) }}</th>
                                            <th class="text-left p-1">{{ __( 'Cashier' ) }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr v-for="refund of selectedOrder.refunds" :key="refund.id" class="border-b text-fontcolor">
                                            <td class="p-1">{{ getPaymentMethodLabel( refund.payment_method ) }}</td>
                                            <td class="p-1 text-right"><ns-pos-amount :value="refund.total" /></td>
                                            <td class="p-1">{{ refund.created_at }}</td>
                                            <td class="p-1">{{ refund.author?.username || refund.author_id }}</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                            <div id="pending-order-totals" v-if="! isHistoryTab" class="border-t pt-2 text-sm text-font">
                                <div class="flex justify-between"><span>{{ __( 'Subtotal' ) }}</span><span><ns-pos-amount :value="selectedOrder.subtotal" /></span></div>
                                <div class="flex justify-between"><span>{{ __( 'Discount' ) }}</span><span>- <ns-pos-amount :value="selectedOrder.discount" /></span></div>
                                <div class="flex justify-between font-bold text-fontcolor"><span>{{ __( 'Total' ) }}</span><span><ns-pos-amount :value="selectedOrder.total" /></span></div>
                                <div class="flex justify-between"><span>{{ __( 'Tendered' ) }}</span><span><ns-pos-amount :value="selectedOrder.tendered" /></span></div>
                                <div class="flex justify-between"><span>{{ __( 'Remaining' ) }}</span><span><ns-pos-amount :value="selectedOrder.total - selectedOrder.tendered > 0 ? selectedOrder.total - selectedOrder.tendered : 0" /></span></div>
                            </div>
                        </template>
                    </div>
                </template>
            </div>
        </div>
        <div class="p-2 flex justify-between ns-box-footer border-t">
            <div></div>
            <div>
                <ns-button @click="popup.close()" type="info">{{ __( 'Close' ) }}</ns-button>
            </div>
        </div>
    </div>
</template>
<script lang="ts">
import nsPosConfirmPopupVue from './ns-pos-confirm-popup.vue';
import nsPosPendingOrders from './ns-pos-pending-orders.vue';
import nsOrdersRefundPopupVue from '~/popups/ns-orders-refund-popup.vue';
import { __ } from '~/libraries/lang';
import { nsCurrency } from '~/filters/currency';
import popupResolver from '~/libraries/popup-resolver';
import popupCloser from '~/libraries/popup-closer';
import { nsSnackBar } from '~/bootstrap.js';

declare const POS, Popup, nsHttpClient;

export default {
    props: [ 'popup' ],
    components: {
        nsPosPendingOrders
    },
    computed: {
        isHoldTab() {
            return this.active === 'ns.hold-orders';
        },
        isHistoryTab() {
            return this.active === 'ns.orders';
        },
        canRefund() {
            return typeof POS !== 'undefined' && typeof POS.userCan === 'function' && POS.userCan( 'nexopos.refund.orders' );
        },
        cashierName() {
            if ( ! this.selectedOrder ) {
                return __( 'N/A' );
            }

            return this.selectedOrder.user?.username
                || this.selectedOrder.author_username
                || __( 'N/A' );
        },
        customerName() {
            if ( ! this.selectedOrder ) {
                return __( 'N/A' );
            }

            if ( this.selectedOrder.customer ) {
                return [ this.selectedOrder.customer.first_name, this.selectedOrder.customer.last_name ]
                    .filter( value => value )
                    .join( ' ' ) || __( 'N/A' );
            }

            return [ this.selectedOrder.customer_first_name, this.selectedOrder.customer_last_name ]
                .filter( value => value )
                .join( ' ' ) || __( 'N/A' );
        },
        orderTypeName() {
            if ( ! this.selectedOrder || ! this.selectedOrder.type ) {
                return __( 'N/A' );
            }

            const type = this.selectedOrder.type;

            if ( type === 'takeaway' ) {
                return __( 'Takeaway' );
            }

            if ( type === 'delivery' ) {
                return __( 'Delivery' );
            }

            return type;
        },
        paymentStatusLabel() {
            const status = this.selectedOrder?.payment_status;

            if ( ! status ) {
                return __( 'N/A' );
            }

            const labels = {
                paid: 'Paid',
                unpaid: 'Unpaid',
                hold: 'On Hold',
                partially_paid: 'Partially Paid',
                refunded: 'Refunded',
            };

            return __( labels[ status ] || status );
        },
        discountTypeLabel() {
            if ( ! this.selectedOrder || ! this.selectedOrder.discount_type || this.selectedOrder.discount_type === 'none' ) {
                return __( 'None' );
            }

            if ( this.selectedOrder.discount_type === 'percentage' ) {
                return `${__( 'Percentage' )} (${this.selectedOrder.discount_percentage || 0}%)`;
            }

            return __( 'Flat' );
        },
        changeMethodLabel() {
            const typeId = this.selectedOrder?.change_payment_type;

            if ( typeId ) {
                const matched = ( this.paymentTypes || [] ).filter( payment => String( payment.id ) === String( typeId ) )[ 0 ];

                if ( matched ) {
                    return matched.label;
                }
            }

            return this.getPaymentMethodLabel( 'cash-payment' );
        },
        paymentAccountsLabel() {
            const accounts = [];

            ( this.selectedOrder?.payments || [] ).forEach( payment => {
                const account = this.getPaymentAccountLabel( payment );

                if ( account && ! accounts.includes( account ) ) {
                    accounts.push( account );
                }
            });

            return accounts.length > 0 ? accounts.join( '、' ) : __( 'N/A' );
        }
    },
    methods: {
        __,
        nsCurrency,
        popupResolver,
        popupCloser,

        historyQueryFilters() {
            const filters = { payment_status: 'paid' };

            if ( this.historyRange === 30 ) {
                const formatDate    =   ( date ) => {
                    const pad   =   ( value ) => String( value ).padStart( 2, '0' );
                    return `${date.getFullYear()}-${pad( date.getMonth() + 1 )}-${pad( date.getDate() )}`;
                };
                const end           =   new Date();
                const start         =   new Date();

                start.setDate( start.getDate() - 30 );

                filters[ 'nexopos_orders.created_at' ] = {
                    startDate: `${formatDate( start )} 00:00:00`,
                    endDate: `${formatDate( end )} 23:59:59`,
                };
            }

            return encodeURIComponent( JSON.stringify( filters ) );
        },

        buildListUrl( type, search = '' ) {
            const parts             =   [];

            if ( type === 'ns.orders' ) {
                parts.push( 'per_page=100' );
                parts.push( `queryFilters=${this.historyQueryFilters()}` );
            }

            if ( search ) {
                parts.push( `search=${encodeURIComponent( search )}` );
            }

            return `/api/crud/${type}${parts.length > 0 ? '?' + parts.join( '&' ) : ''}`;
        },

        getPaymentMethodLabel( identifierOrLabel ) {
            if ( ! identifierOrLabel ) {
                return __( 'N/A' );
            }

            const matched = ( this.paymentTypes || [] ).filter( payment =>
                payment.identifier === identifierOrLabel || String( payment.id ) === String( identifierOrLabel )
            )[ 0 ];

            return matched?.label || identifierOrLabel;
        },

        getPaymentLabel( payment ) {
            return this.getPaymentMethodLabel( payment.identifier || payment.label ) || __( 'Payment' );
        },

        getPaymentAccountLabel( payment ) {
            return payment?.type?.accounting_account?.name
                || payment?.type?.label
                || this.getPaymentLabel( payment );
        },

        async openRefundPopup( order ) {
            try {
                await new Promise( ( resolve, reject ) => {
                    Popup.show( nsOrdersRefundPopupVue, { order, resolve, reject });
                });
            } catch( exception ) {
                if ( exception && Object.keys( exception ).length > 0 ) {
                    nsSnackBar.error( exception.message );
                }
            }
        },

        extractOrders( result ) {
            return Array.isArray( result ) ? result : ( result?.data || [] );
        },

        searchOrder( search ) {
            nsHttpClient.get( this.buildListUrl( this.active, search ) )
                .subscribe({
                    next: (result) => {
                        const entries   =   this.extractOrders( result );
                        this.orders     =   entries;
                        this.syncSelectedOrder( entries );
                    },
                    error: error => {
                        nsSnackBar.error( error?.message || __( 'An unexpected error occurred.' ) );
                    }
                })
        },

        setActiveTab( event ) {
            this.active         =   event;
            this.selectedOrder  =   null;
            this.closeEditors();
            this.loadOrderFromType( event );
        },

        openOrder( order ) {
            POS.loadOrder( order.id );
            this.popup.close();
        },

        loadOrderFromType( type ) {
            nsHttpClient.get( this.buildListUrl( type ) )
                .subscribe({
                    next: result => {
                        const entries   =   this.extractOrders( result );
                        this.orders     =   entries;
                        this.syncSelectedOrder( entries );
                    },
                    error: error => {
                        nsSnackBar.error( error?.message || __( 'An unexpected error occurred.' ) );
                    }
                });
        },

        syncSelectedOrder( orders ) {
            if ( ! this.selectedOrder ) {
                if ( orders.length > 0 ) {
                    this.selectOrder( orders[0] );
                } else {
                    this.selectedOrder = null;
                }

                return;
            }

            const matching = orders.filter( order => order.id === this.selectedOrder.id )[0];

            if ( matching ) {
                this.selectedOrder = { ...this.selectedOrder, ...matching };
                this.loadSelectedDetails( matching.id );
            } else {
                this.selectedOrder = null;
                this.closeEditors();
            }
        },

        closeEditors() {
            this.discountEditor     =   false;
            this.showProductPicker  =   false;
            this.selectedProduct    =   null;
            this.productResults     =   [];
            this.productSearch      =   '';
        },

        selectOrder( order ) {
            this.selectedOrder  =   order;
            this.closeEditors();
            this.loadSelectedDetails( order.id );
        },

        loadSelectedDetails( orderId ) {
            const requestId = ++this.detailsRequest;
            this.detailsLoading = true;

            nsHttpClient.get( `/api/orders/${orderId}/pos` )
                .subscribe({
                    next: order => {
                        if ( requestId !== this.detailsRequest ) {
                            return;
                        }

                        this.detailsLoading = false;
                        this.selectedOrder  =   { ...this.selectedOrder, ...order };
                    },
                    error: error => {
                        if ( requestId !== this.detailsRequest ) {
                            return;
                        }

                        this.detailsLoading = false;
                        nsSnackBar.error( error?.message || __( 'An unexpected error occurred.' ) );
                    }
                });
        },

        async saveOrderDetail( order, field, value ) {
            try {
                const response = await new Promise( ( resolve, reject ) => {
                    nsHttpClient.patch( `/api/orders/${order.id}`, { [ field ]: value } )
                        .subscribe({ next: resolve, error: reject });
                });

                if ( this.selectedOrder && this.selectedOrder.id === order.id ) {
                    this.selectedOrder = { ...this.selectedOrder, ...response.data.order };
                }

                nsSnackBar.success( response.message );
                this.loadOrderFromType( this.active );
                return true;
            } catch ( error ) {
                nsSnackBar.error( error?.message || __( 'Unable to update the order details.' ) );
                return false;
            }
        },

        toggleDiscountEditor() {
            this.discountEditor     =   ! this.discountEditor;
            this.discountType       =   this.selectedOrder.discount_type || 'none';
            this.discountValue      =   this.discountType === 'percentage'
                ? ( this.selectedOrder.discount_percentage || 0 )
                : ( this.selectedOrder.discount || 0 );
        },

        saveDiscount() {
            if ( this.savingDiscount ) {
                return;
            }

            const value = parseFloat( this.discountValue );

            if ( this.discountType !== 'none' && ( isNaN( value ) || value < 0 ) ) {
                return nsSnackBar.error( __( 'The discount provided is not valid.' ) );
            }

            if ( this.discountType === 'percentage' && value > 100 ) {
                return nsSnackBar.error( __( 'The percentage discount provided is not valid.' ) );
            }

            this.savingDiscount = true;

            const payload = this.discountType === 'none'
                ? { discount_type: 'none', discount: 0, discount_percentage: 0 }
                : this.discountType === 'percentage'
                    ? { discount_type: 'percentage', discount: 0, discount_percentage: value }
                    : { discount_type: 'flat', discount: value, discount_percentage: 0 };

            nsHttpClient.patch( `/api/orders/${this.selectedOrder.id}/discount`, payload )
                .subscribe({
                    next: response => {
                        this.savingDiscount = false;
                        this.discountEditor = false;
                        nsSnackBar.success( response.message );
                        this.loadSelectedDetails( this.selectedOrder.id );
                        this.loadOrderFromType( this.active );
                    },
                    error: error => {
                        this.savingDiscount = false;
                        nsSnackBar.error( error?.message || __( 'Unable to update the discount.' ) );
                    }
                });
        },

        toggleProductPicker() {
            this.showProductPicker  =   ! this.showProductPicker;
            this.selectedProduct    =   null;
            this.productResults     =   [];
        },

        searchProducts() {
            this.productSearching = true;
            nsHttpClient.post( '/api/products/search', { search: this.productSearch } )
                .subscribe({
                    next: products => {
                        this.productSearching = false;
                        this.productResults = products || [];
                        if ( this.productResults.length === 0 ) {
                            nsSnackBar.info( __( 'No product found.' ) );
                        }
                    },
                    error: error => {
                        this.productSearching = false;
                        nsSnackBar.error( error?.message || __( 'Unable to search products.' ) );
                    }
                });
        },

        chooseProduct( product ) {
            this.selectedProduct = product;
            this.productQuantity = 1;
            this.selectedUnitQuantityId = product.unit_quantities && product.unit_quantities.length
                ? product.unit_quantities[0].id
                : null;
        },

        addSelectedProduct() {
            if ( this.addingProduct || ! this.selectedProduct ) {
                return;
            }

            const product = this.selectedProduct;
            const unitQuantity = product.unit_quantities
                ? product.unit_quantities.filter( uq => uq.id === this.selectedUnitQuantityId )[0]
                : null;

            if ( ! unitQuantity || ! unitQuantity.unit ) {
                return nsSnackBar.error( __( 'Unable to add a product without a valid unit.' ) );
            }

            const quantity = parseFloat( this.productQuantity );

            if ( isNaN( quantity ) || quantity <= 0 ) {
                return nsSnackBar.error( __( 'The quantity provided is not valid.' ) );
            }

            const unitPrice = parseFloat( unitQuantity.sale_price_edit ?? unitQuantity.sale_price ?? 0 );

            this.addingProduct = true;

            nsHttpClient.post( `/api/orders/${this.selectedOrder.id}/products`, {
                products: [ {
                    product_id: product.id,
                    unit_quantity_id: unitQuantity.id,
                    unit_id: unitQuantity.unit.id,
                    unit_name: unitQuantity.unit.name,
                    name: product.name,
                    mode: 'normal',
                    quantity,
                    unit_price: unitPrice,
                    total_price: unitPrice * quantity,
                    discount_type: 'none',
                    discount_percentage: 0,
                    tax_type: product.tax_type ?? 'disabled',
                    tax_group_id: product.tax_group_id ?? 0,
                    tax_value: 0,
                } ]
            }).subscribe({
                next: response => {
                    this.addingProduct = false;
                    this.showProductPicker = false;
                    this.selectedProduct = null;
                    nsSnackBar.success( response.message );
                    this.loadSelectedDetails( this.selectedOrder.id );
                    this.loadOrderFromType( this.active );
                },
                error: error => {
                    this.addingProduct = false;
                    nsSnackBar.error( error?.message || __( 'Unable to add the product to the order.' ) );
                }
            });
        },

        printOrder( order ) {
            if ( this.isHistoryTab ) {
                return POS.printOrderReceipt( order, 'silent' );
            }

            POS.print.process( order.id, 'sale' );
        },
        proceedOpenOrder( order ) {
            const products  =   POS.products.getValue();

            if ( products.length > 0 ) {
                return Popup.show( nsPosConfirmPopupVue, {
                    title: __( 'Confirm Your Action' ),
                    message: __( 'The cart is not empty. Opening an order will clear your cart would you proceed ?' ),
                    onAction: ( action ) => {
                        if ( action ) {
                            this.openOrder( order );
                        }
                    }
                })
            }

            this.openOrder( order );
        }
    },
    data() {
        return {
            active: 'ns.hold-orders',
            historyRange: 30,
            searchField: '',
            orders: [],
            selectedOrder: null,
            detailsLoading: false,
            detailsRequest: 0,
            discountEditor: false,
            discountType: 'none',
            discountValue: 0,
            savingDiscount: false,
            showProductPicker: false,
            productSearch: '',
            productResults: [],
            productSearching: false,
            selectedProduct: null,
            selectedUnitQuantityId: null,
            productQuantity: 1,
            addingProduct: false,
            paymentTypes: [],
            paymentTypesSubscription: null,
        }
    },
    mounted() {
        if ( typeof POS !== 'undefined' && POS.paymentsType && typeof POS.paymentsType.subscribe === 'function' ) {
            this.paymentTypesSubscription = POS.paymentsType.subscribe( paymentsType => {
                this.paymentTypes = paymentsType || [];
            });
        }

        this.loadOrderFromType( this.active );
        this.popupCloser();
    },
    unmounted() {
        if ( this.paymentTypesSubscription && typeof this.paymentTypesSubscription.unsubscribe === 'function' ) {
            this.paymentTypesSubscription.unsubscribe();
        }
    }
}
</script>
