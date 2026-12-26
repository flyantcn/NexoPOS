import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import test from 'node:test';

const readSource = ( relative ) => readFileSync( new URL( relative, import.meta.url ), 'utf8' );

const popupSource = readSource( '../../resources/ts/popups/ns-pos-payment-popup.vue' );
const sampleSource = readSource( '../../resources/ts/pages/dashboard/pos/payments/sample-payment.vue' );
const accountSource = readSource( '../../resources/ts/pages/dashboard/pos/payments/account-payment.vue' );
const posInitSource = readSource( '../../resources/ts/pos-init.ts' );
const cartSource = readSource( '../../resources/ts/pages/dashboard/pos/ns-pos-cart.vue' );
const posRootSource = readSource( '../../resources/ts/pages/dashboard/pos/ns-pos.vue' );

function loadOptions( source ) {
    const script = source.match( /<script[^>]*>([\s\S]*?)<\/script>/ )[ 1 ];
    const sandbox = {
        __: ( value ) => value,
        nsCurrency: ( value ) => String( value ),
        nsSnackBar: { error: () => {}, success: () => {}, info: () => {} },
        nsHttpClient: { get: () => ( { subscribe: () => {} } ) },
        popupCloser: () => {},
        popupResolver: () => {},
        Popup: { show: () => {} },
        nsPosDiscountPopupVue: { name: 'ns-pos-discount-popup' },
        nsPosConfirmPopupVue: { name: 'ns-pos-confirm-popup' },
        nsPosLoadingPopupVue: { name: 'ns-pos-loading-popup' },
        nsSelectPopupVue: { name: 'ns-select-popup' },
        nsNumpad: { name: 'ns-numpad' },
        resolveIfQueued: () => {},
        ns: { currency: { ns_currency_precision: '2' } },
        nsShortcuts: { ns_pos_amount_shortcut: null },
        nsHotPress: { create: () => ({ whenVisible: () => ({ whenPressed: () => {} }) }), destroy: () => {} },
        shallowRef: ( value ) => value,
        ref: ( value ) => value,
        POS: {},
        nsHooks: {},
        console,
        Promise,
    };
    const code = script
        .replace( /^\s*import .*?;\s*$/gm, '' )
        .replace( /export default\s*/, 'globalThis.__component = ' )
        .replace( /declare const .*?;/g, '' )
        .replace( /:\s*HttpStatusResponse/g, '' );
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

function makePOS( order, { cartDiscount = true } = {} ) {
    const hooks = {};
    const pos = {
        order: {
            getValue: () => order,
            next: ( next ) => { order = next; },
            subscribe: ( callback ) => {
                callback( order );
                return { unsubscribe: () => {} };
            },
        },
        settings: {
            getValue: () => ( { cart_discount: cartDiscount } ),
            next: () => {},
            subscribe: ( callback ) => {
                callback( { cart_discount: cartDiscount } );
                return { unsubscribe: () => {} };
            },
        },
        paymentsType: { subscribe: () => ( { unsubscribe: () => {} } ) },
        selectedPaymentType: {
            next: () => {},
            subscribe: () => ( { unsubscribe: () => {} } ),
        },
        _isSubmitting: false,
        addPayment( payment ) {
            order.payments.push( payment );
            this.computePaid();
            return true;
        },
        removePayment( payment ) {
            order.payments.splice( order.payments.indexOf( payment ), 1 );
            this.computePaid();
        },
        computePaid() {
            order.tendered = order.payments.reduce( ( sum, payment ) => sum + payment.value, 0 );
            order.payment_status = order.tendered >= order.total ? 'paid' : ( order.tendered > 0 ? 'partially_paid' : 'unpaid' );
            order.change = order.tendered - order.total;
            this.order.next( order );
        },
        setPaymentActive: ( payment ) => {
            pos.selectedPaymentType.lastCalled = payment.identifier;
        },
        updateCart: async ( current, update ) => {
            Object.assign( current, update );
            if ( current.discount_type === 'percentage' ) {
                current.discount = ( current.discount_percentage * current.subtotal ) / 100;
            }
            current.total = current.subtotal - current.discount;
            pos.computePaid();
            return Promise.resolve();
        },
        selectCustomer: () => {},
        submitOrder() {
            if ( this._isSubmitting ) {
                return Promise.reject( { message: 'An order is currently being processed.' } );
            }
            this._isSubmitting = true;
            return Promise.resolve( { message: 'The order has been placed.', data: { order } } );
        },
    };
    const nsHooks = {
        addAction( tag, name, callback ) {
            hooks[ `${ tag }:${ name }` ] = callback;
        },
        removeAction( tag, name ) {
            delete hooks[ `${ tag }:${ name }` ];
        },
        doAction( tag, ...args ) {
            for ( const key of Object.keys( hooks ) ) {
                if ( key.startsWith( `${ tag }:` ) ) {
                    hooks[ key ]( ...args );
                }
            }
        },
        hooks,
    };
    return { pos, nsHooks, getOrder: () => order };
}

test( 'sample-payment Full Payment has no confirmation popup and guards repeated clicks', () => {
    const { component, sandbox } = loadOptions( sampleSource );
    assert.doesNotMatch( sampleSource, /nsPosConfirmPopupVue/ );

    const { pos, nsHooks, getOrder } = makePOS( { total: 100, tendered: 0, change: 0, discount: 0, payments: [] } );
    sandbox.POS = pos;
    sandbox.nsHooks = nsHooks;

    const instance = createInstance( component, { label: 'Cash', identifier: 'cash-payment' } );
    instance.mounted();

    instance.makeFullPayment();
    instance.makeFullPayment();
    instance.makeFullPayment();
    nsHooks.doAction( 'ns-pos-payment-submit-settled' );

    assert.equal( getOrder().payments.length, 1 );
    assert.equal( getOrder().payments[ 0 ].value, 100 );
    assert.equal( getOrder().payments[ 0 ].identifier, 'cash-payment' );
    assert.equal( getOrder().tendered, 100 );
    assert.equal( instance.emitted.filter( ( e ) => e.event === 'submit' ).length, 1 );
    assert.equal( sandbox.Popup.showCalls, undefined );
    instance.unmounted();
} );

test( 'sample-payment skips top-up payment when the order is already fully tendered', () => {
    const { component, sandbox } = loadOptions( sampleSource );
    const { pos, nsHooks, getOrder } = makePOS( {
        total: 100,
        tendered: 100,
        change: 0,
        discount: 0,
        payments: [ { identifier: 'cash-payment', value: 100 } ],
    } );
    sandbox.POS = pos;
    sandbox.nsHooks = nsHooks;

    const instance = createInstance( component, { label: 'Cash', identifier: 'cash-payment' } );
    instance.mounted();
    instance.makeFullPayment();

    assert.equal( getOrder().payments.length, 1 );
    assert.equal( instance.emitted.filter( ( e ) => e.event === 'submit' ).length, 1 );
    instance.unmounted();
} );

test( 'account-payment Full Payment removes confirmation and debits the account once on double click', () => {
    const { component, sandbox } = loadOptions( accountSource );
    assert.doesNotMatch( accountSource, /nsPosConfirmPopupVue/ );
    assert.match( accountSource, /toggleDiscount\(\)/ );

    const { pos, nsHooks, getOrder } = makePOS( {
        total: 80,
        tendered: 0,
        change: 0,
        discount: 0,
        payments: [],
        customer: { account_amount: 200 },
    } );
    sandbox.POS = pos;
    sandbox.nsHooks = nsHooks;
    sandbox.nsSnackBar = { error: ( message ) => { sandbox.lastError = message; }, success: () => {} };

    const instance = createInstance( component, { label: 'Customer Account', identifier: 'account-payment' } );
    instance.mounted();
    instance.makeFullPayment();
    instance.makeFullPayment();
    nsHooks.doAction( 'ns-pos-payment-submit-settled' );

    assert.equal( getOrder().payments.length, 1 );
    assert.equal( getOrder().payments[ 0 ].value, 80 );
    assert.equal( getOrder().customer.account_amount, 120 );
    assert.equal( instance.emitted.filter( ( e ) => e.event === 'submit' ).length, 1 );
    instance.unmounted();
} );

test( 'payment popup discount recomputes total, paid and remaining consistently', async () => {
    const { component, sandbox } = loadOptions( sampleSource );
    const { pos, nsHooks, getOrder } = makePOS( {
        total: 100,
        subtotal: 100,
        tendered: 0,
        change: 0,
        discount: 0,
        discount_type: 'flat',
        payments: [],
    } );
    sandbox.POS = pos;
    sandbox.nsHooks = nsHooks;

    let discountSubmitted = null;
    sandbox.Popup.show = ( popup, params ) => {
        assert.equal( popup.name, 'ns-pos-discount-popup' );
        discountSubmitted = params.onSubmit;
    };

    const instance = createInstance( component, { label: 'Cash', identifier: 'cash-payment' } );
    instance.mounted();
    instance.toggleDiscount();

    assert.ok( discountSubmitted );
    await discountSubmitted( { discount_type: 'flat', discount: 15 } );

    assert.equal( getOrder().discount, 15 );
    assert.equal( getOrder().total, 85 );
    assert.equal( getOrder().tendered, 0 );
    assert.equal( getOrder().change, -85 );

    instance.makeFullPayment();
    assert.equal( getOrder().payments[ 0 ].value, 85 );
    assert.equal( getOrder().tendered, 85 );
    assert.equal( getOrder().change, 0 );
    assert.equal( getOrder().payment_status, 'paid' );
    instance.unmounted();
} );

test( 'payment popup discount respects settings.cart_discount switch', () => {
    const { component, sandbox } = loadOptions( sampleSource );
    const { pos, nsHooks } = makePOS( { total: 100, tendered: 0, payments: [] }, { cartDiscount: false } );
    sandbox.POS = pos;
    sandbox.nsHooks = nsHooks;
    let popupShown = false;
    let errorShown = false;
    sandbox.Popup.show = () => { popupShown = true; };
    sandbox.nsSnackBar = { error: () => { errorShown = true; } };

    const instance = createInstance( component );
    instance.mounted();
    instance.toggleDiscount();

    assert.equal( popupShown, false );
    assert.equal( errorShown, true );
} );

test( 'Combined payment adds multiple payments, shows remaining amount and submits at full tender', async () => {
    assert.match( popupSource, /v-model="combinedPayment" @change="toggleCombinedPayment\(\)"/ );
    assert.match( popupSource, /id="payment-list" v-if="combinedPayment"/ );
    assert.match( popupSource, /\{\{ displayedChange > 0 \? __\( 'Change' \) : __\( 'Remaining' \) \}\}/ );
    assert.match( popupSource, /v-if="order\.tendered >= order\.total" type="success" @click="submitOrder\(\)"/ );
    assert.match( popupSource, /submiAsUnpaid\(\)/ );

    const { component, sandbox } = loadOptions( popupSource );
    const order = { total: 100, tendered: 0, change: 0, payments: [] };
    const { pos, nsHooks } = makePOS( order );
    sandbox.POS = pos;
    sandbox.nsHooks = nsHooks;
    sandbox.nsSnackBar = { error: () => {} };

    const instance = createInstance( component, {
        popup: { close: () => {} },
        order,
        combinedPayment: true,
        paymentsType: [ { identifier: 'cash-payment', label: 'Cash' }, { identifier: 'bank-payment', label: 'Bank' } ],
        activePayment: { identifier: 'cash-payment', label: 'Cash' },
    } );

    instance.mounted();

    instance.backValue = '40';
    instance.confirmAmount();
    assert.equal( order.payments.length, 1 );
    assert.equal( order.tendered, 40 );
    assert.equal( instance.remainingAmount, 60 );
    assert.equal( instance.backValue, '0' );

    instance.activePayment = { identifier: 'bank-payment', label: 'Bank' };
    instance.backValue = '60';
    instance.confirmAmount();
    assert.equal( order.payments.length, 2 );
    assert.equal( order.payments[ 1 ].identifier, 'bank-payment' );
    assert.equal( order.tendered, 100 );
    assert.equal( instance.remainingAmount, 0 );
    assert.equal( order.payment_status, 'paid' );

    instance.unmounted();
} );

test( 'sample-payment Full Payment tops up an existing payment once and blocks repeated clicks', () => {
    const { component, sandbox } = loadOptions( sampleSource );
    const { pos, nsHooks, getOrder } = makePOS( {
        total: 100,
        tendered: 40,
        change: -60,
        discount: 0,
        payment_status: 'partially_paid',
        payments: [ { identifier: 'cash-payment', value: 40 } ],
    } );
    sandbox.POS = pos;
    sandbox.nsHooks = nsHooks;

    const instance = createInstance( component, { label: 'Cash', identifier: 'cash-payment' } );
    instance.mounted();

    instance.makeFullPayment();
    instance.makeFullPayment();
    instance.makeFullPayment();
    nsHooks.doAction( 'ns-pos-payment-submit-settled' );

    assert.equal( getOrder().payments.length, 2 );
    assert.deepEqual( getOrder().payments.map( ( payment ) => payment.value ), [ 40, 60 ] );
    assert.equal( getOrder().tendered, 100 );
    assert.equal( getOrder().change, 0 );
    assert.equal( getOrder().payment_status, 'paid' );
    assert.equal( instance.emitted.filter( ( e ) => e.event === 'submit' ).length, 1 );
    instance.unmounted();
} );

test( 'sample-payment releases isPaying when addPayment fails before submit', () => {
    const { component, sandbox } = loadOptions( sampleSource );
    const { pos, nsHooks, getOrder } = makePOS( { total: 100, tendered: 0, change: 0, discount: 0, payments: [] } );
    const originalAddPayment = pos.addPayment.bind( pos );
    let shouldFail = true;
    let lastError = null;
    pos.addPayment = ( payment ) => {
        if ( shouldFail ) {
            throw new Error( 'Payment queue unavailable' );
        }
        return originalAddPayment( payment );
    };
    sandbox.POS = pos;
    sandbox.nsHooks = nsHooks;
    sandbox.nsSnackBar = { error: ( message ) => { lastError = message; }, success: () => {} };

    const instance = createInstance( component, { label: 'Cash', identifier: 'cash-payment' } );
    instance.mounted();

    instance.makeFullPayment();
    assert.equal( instance.isPaying, false );
    assert.equal( instance.emitted.filter( ( e ) => e.event === 'submit' ).length, 0 );
    assert.equal( lastError, 'Payment queue unavailable' );

    shouldFail = false;
    instance.makeFullPayment();
    assert.equal( getOrder().payments.length, 1 );
    assert.equal( getOrder().tendered, 100 );
    assert.equal( instance.emitted.filter( ( e ) => e.event === 'submit' ).length, 1 );
    nsHooks.doAction( 'ns-pos-payment-submit-settled' );
    assert.equal( instance.isPaying, false );
    instance.unmounted();
} );

test( 'payment popup releases the submit guard when POS.submitOrder throws synchronously', () => {
    const { component, sandbox } = loadOptions( popupSource );
    const order = { total: 100, tendered: 100, change: 0, payments: [ { identifier: 'cash-payment', value: 100 } ] };
    const { pos, nsHooks } = makePOS( order );
    pos.submitOrder = () => { throw new Error( 'Synchronous submit failure' ); };
    sandbox.POS = pos;
    sandbox.nsHooks = nsHooks;
    sandbox.Popup = { show: () => ( { close: () => {} } ) };
    sandbox.nsSnackBar = { error: ( message ) => { sandbox.lastError = message; }, success: () => {} };

    let settledError = null;
    nsHooks.addAction( 'ns-pos-payment-submit-settled', 'test-guard-observer', ( error ) => {
        settledError = error;
    } );

    const instance = createInstance( component, {
        popup: { close: () => {} },
        order,
        showPayment: false,
        paymentsType: [ { identifier: 'cash-payment', label: 'Cash' } ],
        activePayment: { identifier: 'cash-payment', label: 'Cash' },
    } );

    instance.submitOrder();
    assert.equal( settledError?.message, 'Synchronous submit failure' );
    assert.equal( sandbox.lastError, 'Synchronous submit failure' );
} );

test( 'unit selector hydrates unit_id and stock quantities into the cart line', () => {
    const unitsSource = readSource( '../../resources/ts/popups/ns-pos-units.vue' );
    const { component } = loadOptions( unitsSource );

    let resolved = null;
    let closed = false;
    const instance = createInstance( component, {
        popup: {
            params: {
                product: { $original: () => ( { name: 'Demo Product' } ) },
                resolve: ( value ) => { resolved = value; },
                reject: () => {},
            },
            close: () => { closed = true; },
        },
    } );

    instance.selectUnit( { id: 70, quantity: 4, unit: { id: 2, name: '无' } } );

    assert.equal( resolved.unit_id, 2 );
    assert.equal( resolved.unit_quantity_id, 70 );
    assert.equal( resolved.unit_name, '无' );
    assert.equal( resolved.$quantities().quantity, 4 );
    assert.equal( closed, true );
} );

function makePaymentPopup( order, { combinedPayment = false, paymentsType = null } = {} ) {
    const { component, sandbox } = loadOptions( popupSource );
    const { pos, nsHooks } = makePOS( order );
    sandbox.POS = pos;
    sandbox.nsHooks = nsHooks;
    sandbox.Popup = { show: () => ( { close: () => {} } ) };
    sandbox.nsSnackBar = { error: ( message ) => { sandbox.lastError = message; }, success: () => {} };
    let submitted = 0;
    const instance = createInstance( component, {
        popup: { close: () => {} },
        order,
        combinedPayment,
        paymentsType: paymentsType || [
            { identifier: 'cash-payment', label: 'Cash' },
            { identifier: 'unionpay-payment', label: 'UnionPay' },
        ],
        activePayment: { identifier: 'cash-payment', label: 'Cash' },
    } );
    instance.submitOrder = () => { submitted++; instance.isPaying = true; };
    return { instance, sandbox, pos, nsHooks, getSubmitted: () => submitted };
}

test( 'remaining due is clamped, paid-in-full is explicit, and zero-value payments never appear', () => {
    const order = { total: 50, tendered: 50, change: 0, payments: [ { identifier: 'cash-payment', value: 50 }, { identifier: 'unionpay-payment', value: 0 } ] };
    const { instance } = makePaymentPopup( order, { combinedPayment: true } );
    instance.mounted();

    assert.equal( instance.remainingAmount, 0 );
    assert.equal( instance.isFullyPaid, true );
    assert.equal( instance.visiblePayments.length, 1 );
    assert.equal( instance.visiblePayments[ 0 ].value, 50 );
    assert.match( popupSource, /v-for="cell of paymentMethodCells"/ );
    assert.match( popupSource, /\{\{ __\( 'Paid In Full' \) \}\}/ );
    assert.match( popupSource, /<ns-pos-amount :value="displayedRemaining" compact \/>/ );
    assert.match( popupSource, /id="payment-list" v-if="combinedPayment"/ );
    instance.unmounted();
} );

test( 'zero amount is rejected in both modes and never submits', () => {
    for ( const combined of [ false, true ] ) {
        const order = { total: 50, tendered: 0, change: -50, payments: [] };
        const { instance, sandbox, getSubmitted } = makePaymentPopup( order, { combinedPayment: combined } );
        instance.mounted();
        instance.backValue = '0';
        instance.confirmAmount();
        assert.equal( order.payments.length, 0 );
        assert.equal( getSubmitted(), 0 );
        assert.equal( sandbox.lastError, 'Invalid amount.' );
        instance.unmounted();
    }
} );

test( 'deleting a combined payment recalculates received, remaining and change', () => {
    const order = { total: 50, tendered: 0, change: -50, payments: [] };
    const { instance, pos } = makePaymentPopup( order, { combinedPayment: true } );
    instance.mounted();

    instance.backValue = '20';
    instance.confirmAmount();
    instance.activePayment = { identifier: 'unionpay-payment', label: 'UnionPay' };
    instance.backValue = '30';
    instance.confirmAmount();
    assert.equal( order.tendered, 50 );
    assert.equal( instance.remainingAmount, 0 );
    assert.equal( order.change, 0 );

    instance.deletePayment( order.payments[ 1 ] );
    assert.equal( order.payments.length, 1 );
    assert.equal( order.tendered, 20 );
    assert.equal( instance.remainingAmount, 30 );
    assert.equal( order.change, -30 );
    assert.equal( instance.isFullyPaid, false );
    instance.unmounted();
} );

test( 'payment method buttons distinguish active selection from already-added methods', () => {
    const order = { total: 50, tendered: 5.8, change: -44.2, payments: [ { identifier: 'unionpay-payment', value: 5.8 } ] };
    const { instance } = makePaymentPopup( order, { combinedPayment: true } );
    const cash = { identifier: 'cash-payment', label: 'Cash' };
    const unionpay = { identifier: 'unionpay-payment', label: 'UnionPay' };

    assert.equal( instance.isPaymentUsed( unionpay ), true );
    assert.equal( instance.isPaymentUsed( cash ), false );
    assert.equal( instance.paymentButtonClass( cash ), 'bg-success-secondary text-white border-success-secondary' );
    assert.equal( instance.paymentButtonClass( unionpay ), 'border-success-secondary bg-success-primary/40 text-success-tertiary ns-payment-used-method' );

    instance.activePayment = unionpay;
    assert.equal( instance.paymentButtonClass( unionpay ), 'bg-success-secondary text-white border-success-secondary' );
    assert.match( popupSource, /ns-payment-used-method/ );
    assert.match( popupSource, /w-2 h-2 rounded-full bg-success-tertiary/ );
} );

test( 'combined confirm adds splits step by step then finishes, single mode submits directly', () => {
    const combinedOrder = { total: 5.8, tendered: 0, change: -5.8, payments: [] };
    const combined = makePaymentPopup( combinedOrder, { combinedPayment: true } );
    combined.instance.mounted();

    assert.equal( combined.instance.confirmActionLabel, 'Add Payment' );
    combined.instance.backValue = '2';
    combined.instance.confirmAmount();
    assert.equal( combinedOrder.payments.length, 1 );
    assert.equal( combined.instance.remainingAmount, 3.8 );
    assert.equal( combined.getSubmitted(), 0 );

    combined.instance.activePayment = { identifier: 'unionpay-payment', label: 'UnionPay' };
    combined.instance.backValue = '3.8';
    combined.instance.confirmAmount();
    assert.equal( combinedOrder.tendered, 5.8 );
    assert.equal( combined.instance.remainingAmount, 0 );
    assert.equal( combined.instance.confirmActionLabel, 'Finish Payment' );
    assert.equal( combined.getSubmitted(), 0 );

    combined.instance.confirmAmount();
    assert.equal( combined.getSubmitted(), 1 );
    combined.instance.unmounted();

    const singleOrder = { total: 50, tendered: 0, change: -50, payments: [] };
    const single = makePaymentPopup( singleOrder );
    single.instance.mounted();
    assert.equal( single.instance.backValue, '50' );
    assert.equal( single.instance.confirmActionLabel, 'Confirm Payment' );
    single.instance.confirmAmount();
    assert.equal( singleOrder.tendered, 50 );
    assert.equal( single.getSubmitted(), 1 );
    single.instance.unmounted();
} );

test( 'every payment method allows overpay with change while the amount bar is hidden outside combined mode', () => {
    assert.match( popupSource, /id="payment-amount-input" v-if="combinedPayment"/ );
    assert.match( popupSource, /id="change-method-selector" v-if="displayedChange > 0"/ );

    for ( const method of [
        { identifier: 'cash-payment', label: 'Cash' },
        { identifier: 'wechat-payment', label: 'WeChat' },
        { identifier: 'alipay-payment', label: 'Alipay' },
        { identifier: 'unionpay-payment', label: 'UnionPay' },
    ] ) {
        const order = { total: 50, tendered: 0, change: -50, payments: [] };
        const { instance, sandbox, getSubmitted } = makePaymentPopup( order );
        instance.mounted();
        instance.activePayment = method;
        instance.backValue = '100';
        assert.equal( instance.displayedChange, 50, `${method.identifier} previews change 50` );
        instance.confirmAmount();
        assert.equal( order.tendered, 100 );
        assert.equal( order.change, 50 );
        assert.equal( getSubmitted(), 1 );
        assert.equal( sandbox.lastError, undefined );
        instance.unmounted();
    }

    const combinedOrder = { total: 50, tendered: 0, change: -50, payments: [] };
    const combined = makePaymentPopup( combinedOrder, { combinedPayment: true } );
    combined.instance.mounted();
    combined.instance.activePayment = { identifier: 'alipay-payment', label: 'Alipay' };
    combined.instance.backValue = '60';
    combined.instance.confirmAmount();
    assert.equal( combinedOrder.payments.length, 1 );
    assert.equal( combinedOrder.change, 10 );
    assert.equal( combined.instance.displayedChange, 10 );
    combined.instance.unmounted();
} );

test( 'change method selector offers cash, WeChat and Alipay and submits the selected type', () => {
    assert.match( popupSource, /\{ id: 1, identifier: 'cash-payment', label: __\( 'Cash' \) \}/ );
    assert.match( popupSource, /\{ id: 5, identifier: 'wechat-payment', label: __\( 'WeChat' \) \}/ );
    assert.match( popupSource, /\{ id: 4, identifier: 'alipay-payment', label: __\( 'Alipay' \) \}/ );
    assert.match( popupSource, /change_payment_type: this\.changeMethodId/ );

    const zh = JSON.parse( readFileSync( 'lang/zh.json', 'utf8' ) );
    assert.equal( zh[ 'Change Method' ], '找零方式' );
    assert.equal( zh[ 'WeChat' ], '微信' );
    assert.equal( zh[ 'Alipay' ], '支付宝' );

    const order = { total: 9.99, tendered: 0, change: -9.99, payments: [] };
    const { instance } = makePaymentPopup( order );
    instance.mounted();
    assert.deepEqual( JSON.parse( JSON.stringify( instance.changeMethods.map( m => m.identifier ) ) ), [ 'cash-payment', 'wechat-payment', 'alipay-payment' ] );
    assert.equal( instance.changeMethodId, 1 );
    instance.changeMethodId = 5;
    assert.equal( instance.selectedChangeMethod.identifier, 'wechat-payment' );
    instance.unmounted();
} );

test( 'amount input keeps normal digits and a clear focus border without inverse highlight', () => {
    assert.doesNotMatch( popupSource, /id="payment-numpad"[\s\S]*?ns-numpad-key/ );
    assert.match( popupSource, /select-none text-fontcolor text-xl border border-pos-button-edge rounded hover:bg-success-primary\/10/ );
} );

test( 'summary removes duplicate rows and shows remaining or change exclusively', () => {
    assert.doesNotMatch( popupSource, /id="payment-received-area"/ );
    assert.match( popupSource, /id="payment-summary-area"/ );
    assert.match( popupSource, /id="payment-status-display"/ );
    assert.match( popupSource, /\{\{ displayedChange > 0 \? __\( 'Change' \) : __\( 'Remaining' \) \}\}/ );
    assert.doesNotMatch( popupSource, /id="payment-list"[\s\S]*?\{\{ __\( 'Remaining' \) \}\}:/ );

    const order = { total: 50, tendered: 0, change: -50, payments: [] };
    const { instance } = makePaymentPopup( order );
    instance.mounted();
    instance.resetAmount();
    assert.equal( instance.displayedRemaining, 50 );
    assert.equal( instance.displayedChange, 0 );
    assert.equal( instance.displayedTendered, 0 );

    instance.activePayment = { identifier: 'unionpay-payment', label: 'UnionPay' };
    instance.backValue = '60';
    assert.equal( instance.displayedTendered, 60 );
    assert.equal( instance.displayedRemaining, 0 );
    assert.equal( instance.displayedChange, 10 );

    instance.backValue = '100';
    instance.activePayment = { identifier: 'cash-payment', label: 'Cash' };
    assert.equal( instance.displayedRemaining, 0 );
    assert.equal( instance.displayedChange, 50 );
    instance.unmounted();
} );

test( 'single payment received line follows every payment method and entered amount', () => {
    const order = { total: 50, tendered: 0, change: -50, payments: [] };
    const { instance } = makePaymentPopup( order );
    instance.mounted();
    assert.match( popupSource, /id="payment-received-display" v-if="! combinedPayment"/ );
    assert.match( popupSource, /\{\{ selectedPaymentLabel \}\}/ );

    for ( const method of [
        { identifier: 'cash-payment', label: 'Cash' },
        { identifier: 'unionpay-payment', label: 'UnionPay' },
        { identifier: 'alipay-payment', label: 'Alipay' },
        { identifier: 'wechat-payment', label: 'WeChat' },
        { identifier: 'account-payment', label: 'Customer Account' },
    ] ) {
        instance.activePayment = method;
        instance.backValue = '5.8';
        assert.equal( instance.selectedPaymentLabel, method.label );
        assert.equal( instance.displayedTendered, 5.8 );
        assert.equal( instance.displayedRemaining, 44.2 );
    }
    instance.unmounted();
} );

test( 'combined payment renders per-method amount cells with edit and delete', () => {
    const order = { total: 5.8, tendered: 0, change: -5.8, payments: [] };
    const { instance } = makePaymentPopup( order, { combinedPayment: true } );
    instance.mounted();

    assert.match( popupSource, /id="payment-method-cells" class="grid grid-cols-2 sm:grid-cols-3 gap-1\.5"/ );
    assert.match( popupSource, /@click="editPaymentMethod\( cell \)"/ );
    assert.match( popupSource, /@click\.stop="deletePaymentMethod\( cell \)"/ );
    assert.equal( instance.paymentMethodCells.length, 0 );

    // Same method twice aggregates into one cell
    instance.backValue = '2';
    instance.confirmAmount();
    instance.backValue = '1';
    instance.confirmAmount();
    assert.equal( instance.paymentMethodCells.length, 1 );
    assert.equal( instance.paymentMethodCells[ 0 ].value, 3 );

    instance.activePayment = { identifier: 'unionpay-payment', label: 'UnionPay' };
    instance.backValue = '2.8';
    instance.confirmAmount();
    assert.equal( instance.paymentMethodCells.length, 2 );
    assert.deepEqual( JSON.parse( JSON.stringify( instance.paymentMethodCells.map( cell => [ cell.label, cell.value ] ) ) ), [ [ 'Cash', 3 ], [ 'UnionPay', 2.8 ] ] );
    assert.equal( instance.displayedRemaining, 0 );

    // Edit removes the old payments and prefills the amount for re-entry
    instance.editPaymentMethod( instance.paymentMethodCells[ 0 ] );
    assert.equal( instance.backValue, '3' );
    assert.equal( instance.activePayment.identifier, 'cash-payment' );
    assert.equal( instance.paymentMethodCells.length, 1 );
    assert.equal( instance.displayedRemaining, 3 );

    // Delete removes all payments of a method
    instance.deletePaymentMethod( instance.paymentMethodCells[ 0 ] );
    assert.equal( instance.paymentMethodCells.length, 0 );
    assert.equal( instance.displayedRemaining, 5.8 );
    instance.unmounted();
} );

test( 'editing or deleting a reactive payment cell removes only that method even without object identity', () => {
    const order = { total: 9.99, tendered: 0, change: -9.99, payments: [] };
    const { instance } = makePaymentPopup( order, { combinedPayment: true } );
    instance.mounted();

    instance.activePayment = { identifier: 'cash-payment', label: 'Cash' };
    instance.backValue = '2';
    instance.confirmAmount();
    instance.activePayment = { identifier: 'unionpay-payment', label: 'UnionPay' };
    instance.backValue = '7.99';
    instance.confirmAmount();
    assert.equal( order.payments.length, 2 );

    // Vue reactive proxies do not share identity with raw POS.order payments
    const reactiveCells = instance.paymentMethodCells.map( cell => ({
        ...cell,
        payments: cell.payments.map( payment => ({ ...payment }) ),
    }));
    instance.deletePaymentMethod( reactiveCells.find( cell => cell.identifier === 'unionpay-payment' ) );
    assert.equal( order.payments.length, 1 );
    assert.equal( order.payments[ 0 ].identifier, 'cash-payment' );
    assert.equal( order.payments[ 0 ].value, 2 );
    assert.equal( instance.displayedRemaining, 7.99 );

    instance.editPaymentMethod( instance.paymentMethodCells[ 0 ] );
    assert.equal( order.payments.length, 0 );
    assert.equal( instance.backValue, '2' );
    assert.equal( instance.activePayment.identifier, 'cash-payment' );
    instance.unmounted();
} );

test( 'persisted payment cells are not editable', () => {
    const order = {
        total: 50,
        tendered: 20,
        change: -30,
        payments: [ { id: 9, identifier: 'cash-payment', value: 20 } ],
    };
    const { instance, sandbox } = makePaymentPopup( order, { combinedPayment: true } );
    instance.mounted();
    assert.equal( instance.paymentMethodCells.length, 1 );
    assert.equal( instance.paymentMethodCells[ 0 ].editable, false );
    instance.deletePaymentMethod( instance.paymentMethodCells[ 0 ] );
    assert.equal( sandbox.lastError, 'Unable to delete a payment attached to the order.' );
    assert.equal( order.payments.length, 1 );
    instance.unmounted();
} );

test( 'payment dialog defaults actual remaining due as selected received amount and numpad replaces it', () => {
    assert.match( popupSource, /<ns-pos-amount :value="remainingAmount" compact \/>/ );
    assert.match( popupSource, /v-if="allSelected" class="text-success-tertiary font-semibold">{{ __\( 'Selected' \) }}/ );

    const order = { total: 50, tendered: 20, change: -30, payments: [ { identifier: 'cash-payment', value: 20 } ] };
    const { instance } = makePaymentPopup( order );
    instance.mounted();
    assert.equal( instance.remainingAmount, 30 );
    assert.equal( instance.backValue, '30' );
    assert.equal( instance.allSelected, true );
    assert.equal( instance.displayedTendered, 30 );
    assert.equal( instance.displayedRemaining, 0 );

    instance.inputValue({ value: 7 });
    assert.equal( instance.backValue, '7' );
    assert.equal( instance.allSelected, false );
    assert.equal( instance.displayedRemaining, 23 );

    instance.allSelected = true;
    instance.decimalMode = false;
    instance.inputValue({ identifier: 'decimal' });
    assert.equal( instance.backValue, '0.' );
    assert.equal( instance.allSelected, false );
    instance.unmounted();
} );

test( 'POS.header keeps conditional nsPosShiftButton in the Menu dropdown group', () => {
    assert.match( posInitSource, /if \(this\.options\.getValue\(\)\.ns_pos_registers_enabled === 'yes'\)[\s\S]*?data\.buttons\['nsPosShiftButton'\] = nsPosShiftButton;[\s\S]*?data\.defaultButtonKeys\.push\('nsPosShiftButton'\);/ );
    assert.doesNotMatch( posInitSource, /data\.buttons\['nsPosCashRegister'\] = nsPosCashRegister;/ );
    assert.match( posInitSource, /data\.defaultButtonKeys = Object\.keys\( data\.buttons \);[\s\S]*?if \(this\.options\.getValue\(\)\.ns_pos_registers_enabled === 'yes'\)/ );
    assert.match( cartSource, /<ns-pos-dropdown ref="groupA" :label="__\( 'Menu' \)"/ );
    assert.match( cartSource, /headerButtons\(\)[\s\S]*?\.filter\( key => defaults\.includes\( key \) \)/ );
    assert.match( posRootSource, /extraButtons\(\)[\s\S]*?\.filter\( key => ! defaults\.includes\( key \) \)/ );
    assert.match( posInitSource, /updateCart\(current, update\)[\s\S]*?return this\.refreshCart\(\);/ );
} );

test( 'payment popup keeps pending decimal point visible in single and combined amount displays', () => {
    assert.match( popupSource, /<ns-pos-amount :value="displayedTendered" :raw="displayedTenderedRaw" compact \/>/ );
    assert.match( popupSource, /<ns-pos-amount :value="enteredAmount" :raw="rawBackValue" compact \/>/ );

    const order = { total: 50, tendered: 0, change: -50, payments: [] };
    const { instance } = makePaymentPopup( order );
    instance.mounted();
    instance.backValue = '12';
    instance.allSelected = false;
    instance.inputValue({ identifier: 'decimal' });
    assert.equal( instance.backValue, '12.' );
    assert.equal( instance.enteredAmount, 12 );
    assert.equal( instance.rawBackValue, '12.' );
    assert.equal( instance.displayedTenderedRaw, '12.' );
    instance.inputValue({ value: 5 });
    assert.equal( instance.backValue, '12.5' );
    assert.equal( instance.displayedTenderedRaw, '12.5' );
    instance.unmounted();

    const combined = makePaymentPopup( { ...order }, { combinedPayment: true } );
    combined.instance.mounted();
    combined.instance.backValue = '12.';
    assert.equal( combined.instance.rawBackValue, '12.' );
    assert.equal( combined.instance.displayedTenderedRaw, null );
    combined.instance.unmounted();
} );
