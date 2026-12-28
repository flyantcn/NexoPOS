import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import test from 'node:test';

const readSource = ( relative ) => readFileSync( new URL( relative, import.meta.url ), 'utf8' );

const popupSource = readSource( '../../resources/ts/popups/ns-pos-pending-orders-popup.vue' );
const discountSource = readSource( '../../resources/ts/popups/ns-pos-discount-popup.vue' );
const numpadSource = readSource( '../../resources/ts/components/ns-numpad.vue' );
const cartSource = readSource( '../../resources/ts/pages/dashboard/pos/ns-pos-cart.vue' );
const zhLang = JSON.parse( readSource( '../../lang/zh.json' ) );

function loadOptions( source, sandboxExtra = {} ) {
    const script = source.match( /<script[^>]*>([\s\S]*?)<\/script>/ )[ 1 ];
    const sandbox = {
        __: ( value ) => value,
        nsCurrency: ( value ) => String( value ),
        nsSnackBar: { error: () => {}, success: () => {}, info: () => {} },
        Popup: { show: () => {} },
        nsPosConfirmPopupVue: { name: 'ns-pos-confirm-popup' },
        nsPosPendingOrders: { name: 'ns-pos-pending-orders' },
        nsOrdersRefundPopupVue: { name: 'ns-orders-refund-popup' },
        nsPosProductEntryToolbar: { name: 'ns-pos-product-entry-toolbar' },
        nsPosDropdown: { name: 'ns-pos-dropdown' },
        nsPosGridSortControl: { name: 'ns-pos-grid-sort-control' },
        nsPosGridRefreshButton: { name: 'ns-pos-grid-refresh-button' },
        nsPosCartCommentButton: { name: 'ns-pos-cart-comment-button' },
        nsPosCartTaxesButton: { name: 'ns-pos-cart-taxes-button' },
        nsPosCartCouponsButton: { name: 'ns-pos-cart-coupons-button' },
        nsPosCartSettingsButton: { name: 'ns-pos-cart-settings-button' },
        nsPosCartQuickProductButton: { name: 'ns-pos-cart-quick-product-button' },
        nsPosPayButton: { name: 'ns-pos-pay-button' },
        nsPosHoldButton: { name: 'ns-pos-hold-button' },
        nsPosVoidButton: { name: 'ns-pos-void-button' },
        nsPosPendingOrderButton: { name: 'ns-pos-pending-order-button' },
        popupResolver: () => {},
        popupCloser: () => {},
        popup: { close: () => {} },
        POS: {
            products: { getValue: () => [] },
            loadOrder: () => {},
            print: { process: () => {} },
            userCan: () => true,
        },
        nsHttpClient: {
            get: () => ( { subscribe: () => {} } ),
            post: () => ( { subscribe: () => {} } ),
            patch: () => ( { subscribe: () => {} } ),
        },
        switchTo: () => {},
        ref: ( value ) => ( { value } ),
        markRaw: ( value ) => value,
        console,
        Promise,
        ...sandboxExtra,
    };
    const code = script
        .replace( /^\s*import .*?;\s*$/gm, '' )
        .replace( / as Ref<[^>]+>/g, '' )
        .replace( /export default\s*/, 'globalThis.__component = ' )
        .replace( /declare const .*?;/g, '' );
    vm.runInNewContext( code, sandbox );
    return { component: sandbox.__component, sandbox };
}

function createInstance( options, extra = {} ) {
    const instance = {
        ...options.data(),
        ...extra,
        emitted: [],
        $emit( event, ...args ) {
            this.emitted.push( { event, args } );
        },
        $nextTick( callback ) {
            callback();
        },
    };
    for ( const [ name, method ] of Object.entries( options.methods || {} ) ) {
        instance[ name ] = method.bind( instance );
    }
    for ( const lifecycle of [ 'mounted', 'unmounted', 'beforeDestroy' ] ) {
        if ( typeof options[ lifecycle ] === 'function' ) {
            instance[ lifecycle ] = options[ lifecycle ].bind( instance );
        }
    }
    for ( const [ name, getter ] of Object.entries( options.computed || {} ) ) {
        Object.defineProperty( instance, name, {
            get: () => getter.call( instance ),
            configurable: true,
        } );
    }
    return instance;
}

test( 'history detail renders cashier, localized payment/change methods and refund records', () => {
    assert.match( popupSource, /id="pending-order-info"/ );
    assert.match( popupSource, /selectedOrder\.user\?\.username\s*\|\|\s*this\.selectedOrder\.author_username/ );
    assert.match( popupSource, /id="history-order-details" v-if="isHistoryTab"/ );
    assert.match( popupSource, /changeMethodLabel/ );
    assert.match( popupSource, /id="history-order-refunds" v-if="isHistoryTab && selectedOrder\.refunds/ );
    assert.match( popupSource, /v-if="selectedOrder\.register"/ );
    assert.match( popupSource, /getPaymentMethodLabel\( refund\.payment_method \)/ );
    assert.match( popupSource, /id="pending-order-totals" v-if="! isHistoryTab"/ );
    assert.doesNotMatch( popupSource, /selectedOrder\.user_username/ );

    assert.equal( zhLang[ 'Order Details' ], '订单详情' );
    assert.equal( zhLang[ 'Refund Records' ], '退款记录' );
    assert.equal( zhLang[ 'Subtotal' ], '小计' );
    assert.equal( zhLang[ 'Takeaway' ], '自取' );

    let unsubscribed = false;
    const paymentTypes = [
        { id: 1, identifier: 'cash-payment', label: '现金' },
        { id: 4, identifier: 'alipay-payment', label: '支付宝' },
        { id: 5, identifier: 'wechat-payment', label: '微信' },
    ];
    const { component } = loadOptions( popupSource, {
        POS: {
            paymentsType: {
                subscribe: ( callback ) => {
                    callback( paymentTypes );
                    return { unsubscribe: () => { unsubscribed = true; } };
                },
            },
            userCan: () => true,
        },
    } );

    const instance = createInstance( component, {
        active: 'ns.orders',
        selectedOrder: {
            id: 161,
            code: '261228-013',
            type: 'takeaway',
            payment_status: 'paid',
            created_at: '2026-12-28 11:45',
            user: { username: 'ssg105' },
            author_username: 'ssg105',
            customer: { first_name: 'Walk-in', last_name: '客户' },
            register: { name: '安卓收银机' },
            note: '少辣',
            discount_type: 'percentage',
            discount_percentage: 10,
            discount: 1.55,
            total_coupons: 0,
            tax_value: 0,
            shipping: 0,
            subtotal: 15.5,
            total: 13.95,
            tendered: 50,
            change: 34.5,
            change_payment_type: 5,
            payments: [
                { id: 1, identifier: 'cash-payment', value: 50 },
                { id: 2, identifier: 'wechat-payment', value: 2 },
            ],
            refunds: [
                {
                    id: 9,
                    total: 10,
                    payment_method: 'alipay-payment',
                    created_at: '2026-12-28 12:00',
                    author: { username: 'ssg105' },
                },
            ],
        },
    } );

    instance.mounted();
    assert.equal( instance.paymentTypes.length, 3 );

    assert.equal( instance.cashierName, 'ssg105' );
    assert.equal( instance.customerName, 'Walk-in 客户' );
    assert.equal( instance.orderTypeName, 'Takeaway' );
    assert.equal( instance.paymentStatusLabel, 'Paid' );
    assert.equal( zhLang[ 'Paid' ], '已付款' );
    assert.equal( instance.discountTypeLabel, 'Percentage (10%)' );
    assert.equal( instance.changeMethodLabel, '微信' );
    assert.equal( instance.getPaymentLabel( instance.selectedOrder.payments[ 0 ] ), '现金' );
    assert.equal( instance.getPaymentLabel( instance.selectedOrder.payments[ 1 ] ), '微信' );
    assert.equal( instance.getPaymentMethodLabel( 'alipay-payment' ), '支付宝' );
    assert.equal( instance.getPaymentMethodLabel( 'unknown-method' ), 'unknown-method' );

    instance.selectedOrder.change_payment_type = null;
    assert.equal( instance.changeMethodLabel, '现金' );

    instance.unmounted();
    assert.equal( unsubscribed, true );
} );

test( 'discount popup defaults to flat amount and percentage accepts direct values with clamping', () => {
    assert.match( discountSource, /<ns-numpad :key="mode" :floating="false" :decimal="true"/ );
    assert.match( numpadSource, /props: \[ 'value', 'currency', 'floating', 'limit', 'decimal' \]/ );
    assert.match( numpadSource, /key\.identifier === 'next' && keys\.length > 12 \? ' col-span-3'/ );
    assert.match( numpadSource, /key\.identifier === 'decimal'/ );

    const submitted = [];
    const popup = {
        params: {
            type: 'cart',
            reference: {},
            onSubmit: ( response ) => submitted.push( response ),
        },
        close: () => {},
    };
    const { component } = loadOptions( discountSource, { popup } );
    const instance = createInstance( component, { popup } );
    instance.mounted();

    assert.equal( instance.mode, 'flat' );
    assert.equal( instance.finalValue, 0 );
    instance.inputValue( '5' );
    assert.equal( instance.finalValue, '5' );
    instance.submitValue();
    assert.equal( submitted[ 0 ].discount_type, 'flat' );
    assert.equal( submitted[ 0 ].discount, 5 );
    assert.equal( submitted[ 0 ].discount_percentage, undefined );

    instance.setPercentageType( 'percentage' );
    assert.equal( instance.mode, 'percentage' );
    assert.equal( instance.finalValue, 0 );

    instance.inputValue( '5' );
    assert.equal( instance.finalValue, 5 );
    instance.inputValue( '12.5' );
    assert.equal( instance.finalValue, 12.5 );
    instance.inputValue( '150' );
    assert.equal( instance.finalValue, 100 );
    instance.inputValue( '-3' );
    assert.equal( instance.finalValue, 0 );
    instance.inputValue( '8' );
    instance.submitValue();
    assert.equal( submitted[ 1 ].discount_type, 'percentage' );
    assert.equal( submitted[ 1 ].discount_percentage, 8 );
    assert.equal( submitted[ 1 ].discount, undefined );

    const existing = createInstance( component, {
        popup: {
            params: { type: 'cart', reference: { discount_type: 'percentage', discount_percentage: 12 }, onSubmit: () => {} },
            close: () => {},
        },
    } );
    existing.mounted();
    assert.equal( existing.mode, 'percentage' );
    assert.equal( existing.finalValue, 12 );

    const product = createInstance( component, {
        popup: {
            params: { type: 'product', reference: { disable_flat: true }, onSubmit: () => {} },
            close: () => {},
        },
    } );
    product.mounted();
    assert.equal( product.mode, 'percentage' );
    assert.equal( product.finalValue, 0 );
} );

test( 'cart summary shows item kinds and total quantity and hides duplicate Sub', () => {
    assert.match( cartSource, /id="cart-items-count"/ );
    assert.match( cartSource, /\{\{ products\.length \}\}\{\{ __\( 'Types' \) \}\}\/\{\{ totalQuantity \}\}\{\{ __\( 'Pieces' \) \}\}/ );
    assert.match( cartSource, /v-if="hasCartAdjustments"[^>]*>\{\{ __\( 'Sub' \) \}\}/ );
    assert.match( cartSource, /totalQuantity\(\)/ );
    assert.match( cartSource, /hasCartAdjustments\(\)/ );
    assert.equal( zhLang[ 'Types' ], '种' );
    assert.equal( zhLang[ 'Pieces' ], '件' );

    const { component } = loadOptions( cartSource );
    const instance = createInstance( component, {
        products: [ { quantity: 2 }, { quantity: 3 } ],
        order: { subtotal: 10, total: 10 },
    } );

    assert.equal( instance.totalQuantity, 5 );
    assert.equal( instance.hasCartAdjustments, false );

    instance.order = { subtotal: 10, total: 8 };
    assert.equal( instance.hasCartAdjustments, true );

    instance.products = [ { quantity: 1.5 }, { quantity: 0.5 } ];
    assert.equal( instance.totalQuantity, 2 );
} );
