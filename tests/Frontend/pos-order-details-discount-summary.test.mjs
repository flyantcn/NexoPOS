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
        nsPosCartTabs: { name: 'ns-pos-cart-tabs' },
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
    assert.equal( instance.finalValue, 10 );

    instance.inputValue( '5' );
    assert.equal( instance.finalValue, 5 );
    instance.inputValue( '12.5' );
    assert.equal( instance.finalValue, 10 );
    instance.inputValue( '150' );
    assert.equal( instance.finalValue, 10 );
    instance.inputValue( '-3' );
    assert.equal( instance.finalValue, 0.1 );
    instance.inputValue( '0' );
    assert.equal( instance.finalValue, 0.1 );
    instance.inputValue( '8.5' );
    assert.equal( instance.finalValue, 8.5 );
    instance.submitValue();
    assert.equal( submitted[ 1 ].discount_type, 'percentage' );
    assert.equal( submitted[ 1 ].discount_percentage, 15 );
    assert.equal( submitted[ 1 ].discount, undefined );
    assert.equal( submitted[ 1 ].round_off_applied, false );

    const existing = createInstance( component, {
        popup: {
            params: { type: 'cart', reference: { discount_type: 'percentage', discount_percentage: 15 }, onSubmit: () => {} },
            close: () => {},
        },
    } );
    existing.mounted();
    assert.equal( existing.mode, 'percentage' );
    assert.equal( existing.finalValue, 8.5 );

    const product = createInstance( component, {
        popup: {
            params: { type: 'product', reference: { disable_flat: true }, onSubmit: () => {} },
            close: () => {},
        },
    } );
    product.mounted();
    assert.equal( product.mode, 'percentage' );
    assert.equal( product.finalValue, 10 );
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
    assert.match( discountSource, /\{\{ __\( 'Discount Saved' \) \}\}/ );
    assert.match( discountSource, /\{\{ __\( 'After Discount' \) \}\}/ );
    assert.match( discountSource, /v-if="canRoundOff" id="round-off"/ );
    assert.match( discountSource, /\{\{ __\( 'Round Off' \) \}\}/ );
    assert.match( discountSource, /\{\{ __\( 'Cancel Round Off' \) \}\}/ );
    assert.match( discountSource, /bg-tab-active brightness-75 font-bold text-fontcolor/ );
    assert.match( discountSource, /bg-tab-inactive text-fontcolor-soft/ );
    assert.equal( zhLang[ 'Original Amount' ], '原金额' );
    assert.equal( zhLang[ 'Applied Discount' ], '本次折扣' );
    assert.equal( zhLang[ 'Discount Saved' ], '优惠金额' );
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
    assert.equal( instance.finalValue, 10 );
    instance.inputValue( '9' );
    assert.equal( Number( instance.appliedDiscount.toFixed( 2 ) ), 1.55 );
    assert.equal( Number( instance.afterDiscountAmount.toFixed( 2 ) ), 13.95 );

    assert.equal( instance.canRoundOff, true );
    assert.equal( instance.roundOffAmount, 0.95 );
    assert.equal( instance.hasFraction, true );
    instance.roundOff();
    assert.equal( instance.roundOffApplied, true );
    assert.equal( instance.mode, 'flat' );
    assert.equal( instance.finalValue, 2.5 );
    assert.equal( Number( instance.appliedDiscount.toFixed( 2 ) ), 2.5 );
    assert.equal( Number( instance.afterDiscountAmount.toFixed( 2 ) ), 13 );
    assert.equal( submitted.length, 0 );
    assert.equal( closed, 0 );

    instance.submitValue();
    assert.equal( submitted.length, 1 );
    assert.equal( submitted[ 0 ].discount_type, 'flat' );
    assert.equal( submitted[ 0 ].discount, 2.5 );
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
    assert.equal( toggle.finalValue, 3.5 );
    assert.equal( toggle.afterDiscountAmount, 12 );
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

test( 'round off state persists across popup reopen and restores previous discount', () => {
    const { component } = loadOptions( discountSource, {} );
    const applySubmit = ( reference, response ) => {
        Object.keys( response ).forEach( key => {
            if ( response[ key ] !== undefined ) {
                reference[ key ] = response[ key ];
            }
        } );
        if ( reference.discount_type === 'percentage' ) {
            reference.discount = ( Number( reference.discount_percentage ) || 0 ) * ( Number( reference.subtotal ) || 0 ) / 100;
        }
        reference.total = Math.max( 0, ( Number( reference.subtotal ) || 0 ) + ( Number( reference.shipping ) || 0 ) - ( Number( reference.discount ) || 0 ) );
        return reference;
    };
    const openPopup = ( reference ) => {
        let submitted = null;
        let closed = 0;
        const instance = createInstance( component, {
            popup: {
                params: {
                    type: 'cart',
                    reference,
                    onSubmit: ( response ) => { submitted = response; },
                },
                close: () => { closed++; },
            },
        } );
        instance.mounted();
        return { instance, getSubmitted: () => submitted, getClosed: () => closed };
    };

    // 1. Plain 15.5 order: round off -> confirm -> reopen recognizes round off -> cancel -> confirm restores 15.5
    const simple = { subtotal: 15.5, total: 15.5, discount: 0, discount_type: null, discount_percentage: 0 };
    const first = openPopup( simple );
    assert.equal( first.instance.roundOffApplied, false );
    first.instance.roundOff();
    assert.equal( first.instance.roundOffApplied, true );
    assert.equal( first.instance.roundOffAmount, 0.5 );
    assert.equal( first.instance.afterDiscountAmount, 15 );
    first.instance.submitValue();
    assert.equal( first.instance.mode, 'flat' );
    assert.equal( first.getSubmitted().discount, 0.5 );
    assert.equal( first.getSubmitted().round_off_applied, true );
    assert.equal( first.getSubmitted().round_off_amount, 0.5 );
    assert.equal( first.getSubmitted().round_off_base_total, 15.5 );
    assert.equal( JSON.stringify( first.getSubmitted().round_off_previous_discount ), JSON.stringify( {
        discount_type: 'flat',
        discount: 0,
        discount_percentage: 0,
    } ) );
    applySubmit( simple, first.getSubmitted() );
    assert.equal( simple.total, 15 );
    assert.equal( simple.discount, 0.5 );

    const reopened = openPopup( simple );
    assert.equal( reopened.instance.roundOffApplied, true );
    assert.equal( reopened.instance.mode, 'flat' );
    assert.equal( Number( reopened.instance.finalValue ), 0.5 );
    assert.equal( reopened.instance.roundOffAmount, 0.5 );
    assert.equal( reopened.instance.hasFraction, true );
    assert.equal( reopened.instance.afterDiscountAmount, 15 );
    reopened.instance.roundOff();
    assert.equal( reopened.instance.roundOffApplied, false );
    assert.equal( reopened.instance.afterDiscountAmount, 15.5 );
    reopened.instance.submitValue();
    assert.equal( reopened.getSubmitted().discount, 0 );
    assert.equal( reopened.getSubmitted().round_off_applied, false );
    assert.equal( reopened.getSubmitted().round_off_previous_discount, null );
    applySubmit( simple, reopened.getSubmitted() );
    assert.equal( simple.total, 15.5 );

    // 2. Existing flat discount 4.5 on 20 -> round off 0.5 -> reopen -> cancel keeps 4.5
    const flat = { subtotal: 20, total: 15.5, discount: 4.5, discount_type: 'flat', discount_percentage: 0 };
    const flatFirst = openPopup( flat );
    flatFirst.instance.roundOff();
    assert.equal( flatFirst.instance.finalValue, 5 );
    flatFirst.instance.submitValue();
    assert.equal( flatFirst.getSubmitted().discount, 5 );
    assert.equal( flatFirst.getSubmitted().round_off_previous_discount.discount, 4.5 );
    applySubmit( flat, flatFirst.getSubmitted() );
    assert.equal( flat.total, 15 );

    const flatReopen = openPopup( flat );
    assert.equal( flatReopen.instance.roundOffApplied, true );
    assert.equal( flatReopen.instance.afterDiscountAmount, 15 );
    flatReopen.instance.roundOff();
    assert.equal( flatReopen.instance.mode, 'flat' );
    assert.equal( Number( flatReopen.instance.finalValue ), 4.5 );
    assert.equal( flatReopen.instance.afterDiscountAmount, 15.5 );
    flatReopen.instance.submitValue();
    assert.equal( flatReopen.getSubmitted().discount, 4.5 );
    assert.equal( flatReopen.getSubmitted().round_off_applied, false );
    applySubmit( flat, flatReopen.getSubmitted() );
    assert.equal( flat.total, 15.5 );

    // 3. Percentage 10% on 15.5 -> total 13.95 -> round off 0.95 -> reopen -> cancel restores percentage 10%
    const pct = { subtotal: 15.5, total: 13.95, discount: 1.55, discount_type: 'percentage', discount_percentage: 10 };
    const pctFirst = openPopup( pct );
    assert.equal( pctFirst.instance.mode, 'percentage' );
    assert.equal( pctFirst.instance.finalValue, 9 );
    assert.equal( Number( pctFirst.instance.afterDiscountAmount.toFixed( 2 ) ), 13.95 );
    assert.equal( pctFirst.instance.roundOffAmount, 0.95 );
    pctFirst.instance.roundOff();
    assert.equal( pctFirst.instance.mode, 'flat' );
    assert.equal( pctFirst.instance.finalValue, 2.5 );
    assert.equal( pctFirst.instance.afterDiscountAmount, 13 );
    pctFirst.instance.submitValue();
    assert.equal( pctFirst.getSubmitted().discount_type, 'flat' );
    assert.equal( pctFirst.getSubmitted().discount, 2.5 );
    assert.equal( JSON.stringify( pctFirst.getSubmitted().round_off_previous_discount ), JSON.stringify( {
        discount_type: 'percentage',
        discount: 1.55,
        discount_percentage: 10,
    } ) );
    applySubmit( pct, pctFirst.getSubmitted() );
    assert.equal( pct.total, 13 );

    const pctReopen = openPopup( pct );
    assert.equal( pctReopen.instance.roundOffApplied, true );
    assert.equal( pctReopen.instance.roundOffAmount, 0.95 );
    assert.equal( pctReopen.instance.afterDiscountAmount, 13 );
    pctReopen.instance.roundOff();
    assert.equal( pctReopen.instance.mode, 'percentage' );
    assert.equal( Number( pctReopen.instance.finalValue ), 9 );
    assert.equal( Number( pctReopen.instance.afterDiscountAmount.toFixed( 2 ) ), 13.95 );
    pctReopen.instance.submitValue();
    assert.equal( pctReopen.getSubmitted().discount_type, 'percentage' );
    assert.equal( pctReopen.getSubmitted().discount_percentage, 10 );
    assert.equal( pctReopen.getSubmitted().round_off_applied, false );
    applySubmit( pct, pctReopen.getSubmitted() );
    assert.equal( Number( pct.total.toFixed( 2 ) ), 13.95 );

    // 4. Stale marker (cart changed after round off) degrades to plain button
    const stale = { subtotal: 25, total: 20, discount: 7, discount_type: 'flat', round_off_applied: true, round_off_amount: 0.5, round_off_previous_discount: { discount_type: 'flat', discount: 4.5 } };
    const stalePopup = openPopup( stale );
    assert.equal( stalePopup.instance.roundOffApplied, false );
    assert.equal( stalePopup.instance.hasFraction, false );
} );

test( 'percentage discount uses fold rate (9折 pays 90%, 8.5折 pays 85%) for cart and product', () => {
    const { component } = loadOptions( discountSource, {} );
    const submitted = [];
    const popup = {
        params: {
            type: 'cart',
            reference: { subtotal: 20, total: 20, discount: 0, discount_type: null, discount_percentage: 0 },
            onSubmit: ( response ) => submitted.push( response ),
        },
        close: () => {},
    };
    const instance = createInstance( component, { popup } );
    instance.mounted();
    instance.setPercentageType( 'percentage' );
    assert.equal( instance.finalValue, 10 );
    assert.equal( instance.appliedDiscount, 0 );
    assert.equal( instance.afterDiscountAmount, 20 );

    instance.inputValue( '9' );
    assert.equal( instance.appliedDiscount, 2 );
    assert.equal( instance.afterDiscountAmount, 18 );
    instance.submitValue();
    assert.equal( submitted[ 0 ].discount_type, 'percentage' );
    assert.equal( submitted[ 0 ].discount_percentage, 10 );
    assert.equal( submitted[ 0 ].discount, undefined );

    const reopen9 = createInstance( component, {
        popup: {
            params: { type: 'cart', reference: { subtotal: 20, total: 18, discount: 2, discount_type: 'percentage', discount_percentage: 10 }, onSubmit: () => {} },
            close: () => {},
        },
    } );
    reopen9.mounted();
    assert.equal( reopen9.finalValue, 9 );
    assert.equal( reopen9.appliedDiscount, 2 );
    assert.equal( reopen9.afterDiscountAmount, 18 );

    const reopen85 = createInstance( component, {
        popup: {
            params: { type: 'cart', reference: { subtotal: 20, total: 17, discount: 3, discount_type: 'percentage', discount_percentage: 15 }, onSubmit: () => {} },
            close: () => {},
        },
    } );
    reopen85.mounted();
    assert.equal( reopen85.finalValue, 8.5 );
    assert.equal( reopen85.appliedDiscount, 3 );
    assert.equal( reopen85.afterDiscountAmount, 17 );

    const productSubmitted = [];
    const product = createInstance( component, {
        popup: {
            params: {
                type: 'product',
                reference: { total_price: 20, discount: 0, disable_flat: true, discount_type: 'percentage', discount_percentage: 0 },
                onSubmit: ( response ) => productSubmitted.push( response ),
            },
            close: () => {},
        },
    } );
    product.mounted();
    assert.equal( product.finalValue, 10 );
    product.inputValue( '8.5' );
    assert.equal( product.appliedDiscount, 3 );
    assert.equal( product.afterDiscountAmount, 17 );
    product.submitValue();
    assert.equal( productSubmitted[ 0 ].discount_type, 'percentage' );
    assert.equal( productSubmitted[ 0 ].discount_percentage, 15 );

    const lowerSubmitted = [];
    const lower = createInstance( component, {
        popup: {
            params: { type: 'cart', reference: { subtotal: 20, total: 20, discount: 0 }, onSubmit: ( response ) => lowerSubmitted.push( response ) },
            close: () => {},
        },
    } );
    lower.mounted();
    lower.setPercentageType( 'percentage' );
    lower.inputValue( '0' );
    assert.equal( lower.finalValue, 0.1 );
    lower.inputValue( '-5' );
    assert.equal( lower.finalValue, 0.1 );
    lower.submitValue();
    assert.equal( lowerSubmitted[ 0 ].discount_percentage, 99 );
} );

test( 'cart summary Disc and product Discount show fold rate instead of discount percentage', () => {
    assert.match( cartSource, /formatDiscountRate\( order\.discount_percentage \)/ );
    assert.match( cartSource, /formatDiscountRate\( product\.discount_percentage \)/ );
    assert.doesNotMatch( cartSource, /\{\{ order\.discount_percentage \}\}%/ );
    assert.doesNotMatch( cartSource, /\{\{ product\.discount_percentage \}\}%/ );

    const { component } = loadOptions( cartSource, {} );
    const instance = createInstance( component, {} );
    assert.equal( instance.formatDiscountRate( 0 ), '' );
    assert.equal( instance.formatDiscountRate( 10 ), '9折' );
    assert.equal( instance.formatDiscountRate( 15 ), '8.5折' );
    assert.equal( instance.formatDiscountRate( 99 ), '0.1折' );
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
