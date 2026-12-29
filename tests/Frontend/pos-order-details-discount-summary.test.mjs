import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import test from 'node:test';

const readSource = ( relative ) => readFileSync( new URL( relative, import.meta.url ), 'utf8' );

const popupSource = readSource( '../../resources/ts/popups/ns-pos-pending-orders-popup.vue' );
const discountSource = readSource( '../../resources/ts/popups/ns-pos-discount-popup.vue' );
const numpadSource = readSource( '../../resources/ts/components/ns-numpad.vue' );
const cartSource = readSource( '../../resources/ts/pages/dashboard/pos/ns-pos-cart.vue' );
const listSource = readSource( '../../resources/ts/popups/ns-pos-pending-orders.vue' );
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
    assert.match( popupSource, /id="history-order-summary" v-if="isHistoryTab"[^>]*>\s*<table/ );
    assert.doesNotMatch( popupSource, /\{\{ __\( 'Summary' \) \}\}/ );
    assert.match( popupSource, /<th class="text-left p-1">\{\{ __\( 'Product Types' \) \}\}<\/th>/ );
    assert.match( popupSource, /<th class="text-right p-1">\{\{ __\( 'Piece Count' \) \}\}<\/th>/ );
    assert.match( popupSource, /<th class="text-right p-1">\{\{ __\( 'Total' \) \}\}<\/th>/ );
    assert.doesNotMatch( popupSource, /\{\{ __\( 'Total Pieces' \) \}\}/ );
    assert.doesNotMatch( popupSource, /\{\{ __\( 'Payable' \) \}\}/ );
    assert.match( popupSource, /id="history-order-details" v-if="isHistoryTab"/ );
    assert.match( popupSource, /\{\{ __\( 'Payment Information' \) \}\}/ );
    assert.match( popupSource, /changeMethodLabel/ );
    assert.match( popupSource, /id="history-order-refunds" v-if="isHistoryTab && selectedOrder\.refunds/ );
    assert.match( popupSource, /v-if="selectedOrder\.register"/ );
    assert.match( popupSource, /getPaymentMethodLabel\( refund\.payment_method \)/ );
    assert.match( popupSource, /id="pending-order-totals" v-if="! isHistoryTab"/ );
    assert.match( popupSource, /\{\{ __\( 'Tendered' \) \}\}: <ns-pos-amount :value="selectedOrder\.tendered" \/> \({{ paymentAccountsLabel }}\)/ );
    assert.doesNotMatch( popupSource, /id="history-order-payments"/ );
    assert.doesNotMatch( popupSource, /\{\{ __\( 'Payment Account' \) \}\}:/ );
    assert.doesNotMatch( popupSource, /selectedOrder\.user_username/ );

    assert.equal( zhLang[ 'Refund Records' ], '退款记录' );
    assert.equal( zhLang[ 'Subtotal' ], '小计' );
    assert.equal( zhLang[ 'Takeaway' ], '自取' );
    assert.equal( zhLang[ 'Product Types' ], '商品种类' );
    assert.equal( zhLang[ 'Total Pieces' ], '商品件数' );
    assert.equal( zhLang[ 'Payable' ], '应付' );
    assert.equal( zhLang[ 'Payment Information' ], '支付信息' );
    assert.equal( zhLang[ 'Piece Count' ], '件数' );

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
            products: [
                { id: 1, name: 'Product A', quantity: 2, unit_price: 5, total_price: 10 },
                { id: 2, name: 'Product B', quantity: 1, unit_price: 5.5, total_price: 5.5 },
            ],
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
                { id: 1, identifier: 'cash-payment', value: 50, type: { label: '现金', accounting_account: { name: '现金' } } },
                { id: 2, identifier: 'wechat-payment', value: 2, type: { label: '微信', accounting_account: { name: '微信' } } },
                { id: 3, identifier: 'cash-payment', value: 1, type: { label: '现金', accounting_account: null } },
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
    assert.equal( instance.getPaymentAccountLabel( instance.selectedOrder.payments[ 0 ] ), '现金' );
    assert.equal( instance.getPaymentAccountLabel( instance.selectedOrder.payments[ 1 ] ), '微信' );
    assert.equal( instance.getPaymentAccountLabel( instance.selectedOrder.payments[ 2 ] ), '现金' );
    assert.equal( instance.getPaymentAccountLabel( { identifier: 'alipay-payment' } ), '支付宝' );
    assert.equal( instance.paymentAccountsLabel, '现金、微信' );
    assert.equal( instance.orderProductQuantity, 3 );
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

test( 'cart items capsule is larger and customer button is narrowed', () => {
    assert.match( cartSource, /id="cart-items-count" class="text-base font-semibold text-fontcolor px-1\.5 py-0\.5 rounded border border-solid border-info-secondary bg-input-button shrink-0 ml-auto"/ );
    assert.match( cartSource, /id="cart-items-count"[\s\S]*id="cart-total"/ );
    assert.match( cartSource, /max-w-32 truncate shrink-0/ );
    assert.doesNotMatch( cartSource, /id="cart-items-count" class="text-xs/ );
} );

test( 'discount popup shows original, discount and after-discount amounts with round off', () => {
    assert.match( discountSource, /id="screen" class="ns-box-body/ );
    assert.match( discountSource, /\{\{ __\( 'Original Amount' \) \}\}/ );
    assert.match( discountSource, /\{\{ __\( 'Applied Discount' \) \}\}/ );
    assert.match( discountSource, /\{\{ __\( 'After Discount' \) \}\}/ );
    assert.match( discountSource, /v-if="canRoundOff" id="round-off"/ );
    assert.match( discountSource, /\{\{ __\( 'Round Off' \) \}\}/ );
    assert.match( discountSource, /\{\{ __\( 'Cancel Round Off' \) \}\}/ );
    assert.match( discountSource, /bg-tab-active brightness-75 font-bold text-fontcolor/ );
    assert.match( discountSource, /bg-tab-inactive text-fontcolor-soft/ );
    assert.equal( zhLang[ 'Original Amount' ], '原金额' );
    assert.equal( zhLang[ 'Applied Discount' ], '本次折扣' );
    assert.equal( zhLang[ 'After Discount' ], '折后金额' );
    assert.equal( zhLang[ 'Round Off' ], '抹零' );
    assert.equal( zhLang[ 'Cancel Round Off' ], '取消抹零' );

    const submitted = [];
    let closed = 0;
    const popup = {
        params: {
            type: 'cart',
            reference: { subtotal: 15.5, total: 15.5, discount: 0, total_coupons: 0 },
            onSubmit: ( response ) => submitted.push( response ),
        },
        close: () => { closed++; },
    };
    const { component } = loadOptions( discountSource, { popup } );
    const instance = createInstance( component, { popup } );
    instance.mounted();

    assert.equal( instance.baseAmount, 15.5 );
    assert.equal( instance.appliedDiscount, 0 );
    assert.equal( instance.afterDiscountAmount, 15.5 );

    instance.inputValue( '0.5' );
    assert.equal( instance.appliedDiscount, 0.5 );
    assert.equal( instance.afterDiscountAmount, 15 );

    instance.setPercentageType( 'percentage' );
    instance.inputValue( '10' );
    assert.equal( instance.appliedDiscount, 1.55 );
    assert.equal( Number( instance.afterDiscountAmount.toFixed( 2 ) ), 13.95 );

    assert.equal( instance.canRoundOff, true );
    assert.equal( instance.roundOffAmount, 0.5 );
    assert.equal( instance.hasFraction, true );
    instance.roundOff();
    assert.equal( instance.roundOffApplied, true );
    assert.equal( instance.mode, 'flat' );
    assert.equal( instance.finalValue, 0.5 );
    assert.equal( instance.appliedDiscount, 0.5 );
    assert.equal( instance.afterDiscountAmount, 15 );
    assert.equal( submitted.length, 0 );
    assert.equal( closed, 0 );

    instance.submitValue();
    assert.equal( submitted.length, 1 );
    assert.equal( submitted[ 0 ].discount_type, 'flat' );
    assert.equal( submitted[ 0 ].discount, 0.5 );
    assert.equal( submitted[ 0 ].discount_percentage, undefined );
    assert.equal( closed, 1 );

    const toggle = createInstance( component, {
        popup: {
            params: {
                type: 'cart',
                reference: { subtotal: 15.5, total: 15.5, discount: 0, total_coupons: 0 },
                onSubmit: () => { throw new Error( 'should not submit before confirm' ); },
            },
            close: () => { throw new Error( 'should not close on round off' ); },
        },
    } );
    toggle.mounted();
    toggle.inputValue( '3' );
    toggle.roundOff();
    assert.equal( toggle.roundOffApplied, true );
    assert.equal( toggle.finalValue, 0.5 );
    toggle.roundOff();
    assert.equal( toggle.roundOffApplied, false );
    assert.equal( toggle.mode, 'flat' );
    assert.equal( Number( toggle.finalValue ), 3 );
    assert.equal( toggle.appliedDiscount, 3 );

    toggle.roundOff();
    toggle.inputValue( '2' );
    assert.equal( toggle.roundOffApplied, false );
    assert.equal( Number( toggle.finalValue ), 2 );

    const whole = createInstance( component, {
        popup: {
            params: {
                type: 'cart',
                reference: { subtotal: 15, total: 15 },
                onSubmit: () => { throw new Error( 'should not submit' ); },
            },
            close: () => {},
        },
    } );
    whole.mounted();
    assert.equal( whole.canRoundOff, true );
    assert.equal( whole.hasFraction, false );
    whole.roundOff();
    assert.equal( whole.roundOffApplied, false );

    const product = createInstance( component, {
        popup: {
            params: {
                type: 'product',
                reference: { total_price: 15.5, discount: 1.5, disable_flat: true },
                onSubmit: () => {},
            },
            close: () => {},
        },
    } );
    product.mounted();
    assert.equal( product.baseAmount, 17 );
    assert.equal( product.canRoundOff, false );

    const existingDiscount = createInstance( component, {
        popup: {
            params: {
                type: 'cart',
                reference: { subtotal: 20, total: 15.5, discount: 4.5, total_coupons: 0 },
                onSubmit: () => {},
            },
            close: () => {},
        },
    } );
    existingDiscount.mounted();
    assert.equal( existingDiscount.baseAmount, 20 );
    assert.equal( existingDiscount.appliedDiscount, 4.5 );
    assert.equal( existingDiscount.afterDiscountAmount, 15.5 );
    assert.equal( existingDiscount.roundOffAmount, 0.5 );

    const roundOffSubmitted = [];
    let roundOffClosed = 0;
    const roundOffInstance = createInstance( component, {
        popup: {
            params: {
                type: 'cart',
                reference: { subtotal: 20, total: 15.5, discount: 4.5, total_coupons: 0 },
                onSubmit: ( response ) => roundOffSubmitted.push( response ),
            },
            close: () => { roundOffClosed++; },
        },
    } );
    roundOffInstance.mounted();
    roundOffInstance.roundOff();
    assert.equal( roundOffSubmitted.length, 0 );
    assert.equal( roundOffInstance.finalValue, 5 );
    assert.equal( roundOffInstance.afterDiscountAmount, 15 );
    roundOffInstance.submitValue();
    assert.equal( roundOffSubmitted.length, 1 );
    assert.equal( roundOffSubmitted[ 0 ].discount, 5 );
    assert.equal( roundOffClosed, 1 );
} );

test( 'pending order list normalizes CurrencyCast comma decimals before nsCurrency', () => {
    assert.match( listSource, /formatOrderAmount\( order\.total \)/ );
    assert.match( listSource, /formatOrderAmount\( order\.tendered \)/ );

    const { component } = loadOptions( listSource, {
        nsCurrency: ( value ) => `CNY ${ Number( value ) }`,
        nsHooks: { applyFilters: ( name, columns ) => columns },
    } );
    const instance = createInstance( component, { orders: [] } );
    instance.mounted();

    const totalColumn = instance.columns.leftColumn.filter( column => column.label === 'Total' )[ 0 ];
    const tenderedColumn = instance.columns.leftColumn.filter( column => column.label === 'Tendered' )[ 0 ];

    assert.equal( totalColumn.value( { total: 'CNY 2,00 ' } ), 'CNY 2' );
    assert.equal( totalColumn.value( { total: 'CNY 15,50 ' } ), 'CNY 15.5' );
    assert.equal( totalColumn.value( { total: 'CNY 1.550,00 ' } ), 'CNY 1550' );
    assert.equal( totalColumn.value( { total: 'CNY 1,550.00 ' } ), 'CNY 1550' );
    assert.equal( totalColumn.value( { total: 15.5 } ), 'CNY 15.5' );
    assert.equal( tenderedColumn.value( { tendered: '2.00000' } ), 'CNY 2' );
    assert.equal( tenderedColumn.value( { tendered: '50.00000' } ), 'CNY 50' );
} );
