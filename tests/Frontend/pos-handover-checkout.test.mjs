import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import test from 'node:test';

const readSource = ( relative ) => readFileSync( new URL( relative, import.meta.url ), 'utf8' );

const shiftSource = readSource( '../../resources/ts/pages/dashboard/pos/header-buttons/ns-pos-shift-button.vue' );
const registersPopupSource = readSource( '../../resources/ts/popups/ns-pos-cash-registers-popup.vue' );
const posInitSource = readSource( '../../resources/ts/pos-init.ts' );
const paymentSource = readSource( '../../resources/ts/popups/ns-pos-payment-popup.vue' );
const zhLang = JSON.parse( readSource( '../../lang/zh.json' ) );

function loadOptions( source, sandboxExtra = {} ) {
    const script = source.match( /<script[^>]*>([\s\S]*?)<\/script>/ )[ 1 ];
    const sandbox = {
        __: ( value ) => value,
        nsCurrency: ( value ) => String( value ),
        nsSnackBar: { error: () => {}, success: () => {}, info: () => {} },
        Popup: { show: () => {} },
        nsHttpClient: { get: ( url ) => ( { subscribe: ( { next } ) => next( url === '/api/users' ? [] : null ) } ) },
        nsPosLoadingPopupVue: { name: 'ns-pos-loading-popup' },
        nsPosDiscountPopupVue: { name: 'ns-pos-discount-popup' },
        nsPosCouponsLoadPopupVue: { name: 'ns-pos-coupons-load-popup' },
        nsPosOrderSettingsVue: { name: 'ns-pos-order-settings' },
        nsPosCashRegistersPopupVue: { name: 'ns-pos-cash-registers-popup' },
        nsPosCashRegistersOptionsPopupVue: { name: 'ns-pos-cash-registers-options-popup' },
        nsConfirmPopup: { name: 'ns-confirm-popup' },
        resolveIfQueued: () => {},
        ns: { user: { id: 67, username: 'ssg105' }, currency: { ns_currency_precision: '2' } },
        nsShortcuts: { ns_pos_amount_shortcut: null },
        nsHotPress: { create: () => ( { whenVisible: () => ( { whenPressed: () => {} } ) } ), destroy: () => {} },
        shallowRef: ( value ) => value,
        ref: ( value ) => value,
        POS: {},
        nsHooks: { addAction: () => {}, removeAction: () => {}, doAction: () => {} },
        console,
        Promise,
        ...sandboxExtra,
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

function makePOS( order, extra = {} ) {
    const printed = [];
    const submitted = [];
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
            getValue: () => ( { cart_discount: true, edit_settings: true, register: undefined } ),
            next: () => {},
            subscribe: ( callback ) => {
                callback( { cart_discount: true, edit_settings: true, register: undefined } );
                return { unsubscribe: () => {} };
            },
        },
        options: {
            getValue: () => ( { ns_pos_registers_enabled: 'yes', ns_pos_printing_enabled_for: 'only_paid_orders' } ),
        },
        paymentsType: { subscribe: () => ( { unsubscribe: () => {} } ) },
        selectedPaymentType: { next: () => {}, subscribe: () => ( { unsubscribe: () => {} } ) },
        userCan: () => false,
        set: () => {},
        unset: () => {},
        reset: () => {},
        setPaymentActive: () => {},
        printOrderReceipt: ( value ) => printed.push( value ),
        submitOrder: ( value ) => {
            submitted.push( value );
            return Promise.resolve( { message: 'OK', data: { order } } );
        },
        addPayment( payment ) {
            order.payments.push( payment );
            this.computePaid();
        },
        removePayment( payment ) {
            order.payments.splice( order.payments.indexOf( payment ), 1 );
            this.computePaid();
        },
        computePaid() {
            order.tendered = order.payments.reduce( ( sum, p ) => sum + p.value, 0 );
            order.change = Math.max( 0, order.tendered - order.total );
            order.payment_status = order.tendered >= order.total ? 'paid' : 'partially_paid';
        },
        ...extra,
    };
    return { pos, printed, submitted, getOrder: () => order };
}

test( 'handover button is injected with registers and reuses register options popup', () => {
    assert.match( posInitSource, /nsPosShiftButton[\s\S]*?ns-pos-shift-button\.vue/ );
    assert.match( posInitSource, /ns_pos_registers_enabled === 'yes'[\s\S]*?data\.buttons\['nsPosShiftButton'\] = nsPosShiftButton;[\s\S]*?data\.defaultButtonKeys\.push\('nsPosShiftButton'\);/ );
    assert.doesNotMatch( posInitSource, /data\.buttons\['nsPosCashRegister'\] = nsPosCashRegister;/ );
    assert.match( shiftSource, /nsPosCashRegistersOptionsPopupVue/ );
    assert.match( shiftSource, /nsPosCashRegistersPopupVue/ );
    assert.doesNotMatch( shiftSource, /Please open the cash register before handover\./ );
    assert.match( shiftSource, /session-history\/\$\{register\.id\}/ );
    assert.match( readSource( '../../resources/ts/popups/ns-pos-cash-registers-options-popup.vue' ), /id="shift-account-balances"/ );
    assert.match( readSource( '../../resources/ts/popups/ns-pos-cash-registers-options-popup.vue' ), /register\.account_balances/ );
    assert.equal( zhLang[ 'Shift Handover' ], '交接班' );
    assert.equal( zhLang[ 'Total Balance' ], '总余额' );
    assert.equal( zhLang[ 'Account Balances' ], '各账户余额' );
} );

test( 'handover button opens register selection when no register is opened', async () => {
    const { component, sandbox } = loadOptions( shiftSource );
    const displayed = [];
    const infos = [];
    sandbox.nsSnackBar.info = ( message ) => infos.push( message );
    sandbox.Popup.show = ( popup, params ) => {
        displayed.push( popup.name );
        params?.reject?.( {} );
    };
    const instance = createInstance( component, { settings: { register: undefined } } );

    await instance.openShiftOptions();
    assert.deepEqual( displayed, [ 'ns-pos-cash-registers-popup' ] );
    assert.deepEqual( infos, [], 'no misleading "please open before handover" toast when register is closed' );
} );

test( 'opening a register from the handover button stays on POS without showing options popup', async () => {
    const openedRegister = { id: 8, name: '安卓收银机', status: 'opened', balance: 750 };
    const setRegisters = [];
    const orderUpdates = [];
    const { component, sandbox } = loadOptions( shiftSource, {
        POS: {
            order: { getValue: () => ( {} ), next: ( order ) => orderUpdates.push( order ) },
            settings: { next: () => {}, subscribe: () => ( { unsubscribe: () => {} } ) },
            set: ( key, value ) => setRegisters.push( [ key, value ] ),
            reset: () => {},
        },
    } );
    const displayed = [];
    sandbox.Popup.show = ( popup, params ) => {
        displayed.push( popup.name );
        params?.resolve?.( { data: { register: openedRegister } } );
    };
    const instance = createInstance( component, { settings: { register: undefined } } );

    await instance.openShiftOptions();
    assert.deepEqual( displayed, [ 'ns-pos-cash-registers-popup' ] );
    assert.deepEqual( setRegisters, [ [ 'register', openedRegister ] ] );
    assert.equal( orderUpdates.length, 1 );
    assert.equal( orderUpdates[ 0 ].register_id, 8 );
} );

test( 'handover button shows shift summary then register options popup', async () => {
    const { component, sandbox } = loadOptions( shiftSource, {
        POS: {
            order: { getValue: () => ( {} ), next: () => {} },
            settings: { next: () => {}, subscribe: () => ( { unsubscribe: () => {} } ) },
            set: () => {},
            reset: () => {},
        },
    } );
    const displayed = [];
    const paths = [];
    sandbox.nsHttpClient.get = ( url ) => {
        paths.push( url );
        return {
            subscribe: ( { next } ) => next(
                url.includes( 'session-history' )
                    ? { summary: [ { label: 'Sales', value: 50 }, { label: 'Balance', value: 50 } ] }
                    : { id: 1, name: '前台收银机 01', status: 'opened', balance: 50 }
            ),
        };
    };
    sandbox.Popup.show = ( popup, params ) => {
        displayed.push( popup.name );
        params?.resolve?.( { status: 'success' } );
        return Promise.resolve( { status: 'success' } );
    };
    const instance = createInstance( component, { settings: { register: { id: 1 } } } );

    await instance.openShiftOptions();
    assert.deepEqual( displayed, [ 'ns-pos-cash-registers-options-popup' ] );
    assert.match( paths[ 0 ], /^\/api\/cash-registers\/1$/ );
    assert.match( paths[ 1 ], /^\/api\/cash-registers\/session-history\/1$/ );
} );

test( 'checkout popup renders image layout with dynamic gateways and combined checkbox', () => {
    assert.match( paymentSource, /id="payment-header"/ );
    assert.match( paymentSource, /id="payment-amount-area"/ );
    assert.match( paymentSource, /id="payment-received-display"/ );
    assert.match( paymentSource, /id="payment-methods"/ );
    assert.match( paymentSource, /id="payment-numpad"/ );
    assert.match( paymentSource, /id="payment-footer"/ );
    assert.match( paymentSource, /v-for="payment of paymentsType"/ );
    assert.match( paymentSource, /v-model="combinedPayment"/ );
    assert.match( paymentSource, /v-model="printReceipt"/ );
    assert.match( paymentSource, /@change="selectSalesperson\( \$event \)"/ );
    assert.match( paymentSource, /@click="openCoupons\(\)"/ );
    assert.match( paymentSource, /@click="toggleDiscount\(\)"/ );
    assert.match( paymentSource, /@click="openSettings\(\)"/ );
    assert.match( paymentSource, /@click="inputValue\( key \)"/ );
    assert.match( paymentSource, /identifier: 'double-zero', value: '00'/ );
    assert.match( paymentSource, /identifier: 'backspace', icon: 'la-backspace'/ );
    assert.match( paymentSource, /identifier: 'next', icon: 'la-check'/ );
    assert.doesNotMatch( paymentSource, /cash-payment[\s\S]{0,80}微信/ );
    assert.equal( zhLang[ 'Checkout Payment' ], '收款' );
    assert.equal( zhLang[ 'Salesperson' ], '导购' );
    assert.equal( zhLang[ 'Combined Payment' ], '组合支付' );
    assert.equal( zhLang[ 'Received' ], '实收' );
} );

test( 'salesperson defaults to current user and switching writes author_id', async () => {
    const order = { total: 50, tendered: 0, change: 0, payments: [], author_id: undefined, note: '' };
    const { component, sandbox } = loadOptions( paymentSource );
    const { pos } = makePOS( order );
    sandbox.POS = pos;
    const instance = createInstance( component, { popup: { close: () => {} }, order } );

    instance.mounted();
    assert.equal( instance.selectedSalespersonId, 67 );
    assert.equal( order.author_id, 67 );
    assert.equal( instance.salespersons.length, 1 );
    assert.equal( instance.salespersons[ 0 ].id, 67 );
    assert.equal( instance.salespersons[ 0 ].username, 'ssg105' );

    instance.selectSalesperson( { target: { value: 72 } } );
    assert.equal( instance.selectedSalespersonId, 72 );
    assert.equal( order.author_id, 72 );
    instance.unmounted();
} );

test( 'salesperson list expands when userCan read.users is true', async () => {
    const order = { total: 50, tendered: 0, change: 0, payments: [], author_id: 67 };
    const { component, sandbox } = loadOptions( paymentSource );
    sandbox.nsHttpClient.get = () => ( {
        subscribe: ( { next } ) => next( [ { id: 67, username: 'ssg105' }, { id: 72, username: 'admin' } ] ),
    } );
    const { pos } = makePOS( order, { userCan: () => true } );
    sandbox.POS = pos;
    const instance = createInstance( component, { popup: { close: () => {} }, order } );

    instance.mounted();
    const initialSalespersons = instance.salespersons;
    await new Promise( ( resolve ) => setImmediate( resolve ) );
    assert.notEqual( instance.salespersons, initialSalespersons );
    assert.equal( instance.salespersons.length, 2 );
    assert.equal( instance.salespersons[ 0 ].id, 67 );
    assert.equal( instance.salespersons[ 1 ].id, 72 );
    assert.equal( instance.salespersons[ 1 ].username, 'admin' );
    instance.unmounted();
} );

test( 'salesperson falls back to /api/user when ns.user lacks id', async () => {
    const order = { total: 50, tendered: 0, change: 0, payments: [], author_id: undefined };
    const { component, sandbox } = loadOptions( paymentSource, {
        ns: { user: { username: 'admin' }, currency: { ns_currency_precision: '2' } },
    } );
    sandbox.nsHttpClient.get = ( url ) => ( {
        subscribe: ( { next } ) => next(
            url === '/api/user'
                ? { id: 72, username: 'admin' }
                : ( url === '/api/users' ? [ { id: 72, username: 'admin' }, { id: 79, username: 'ssg105-1001' } ] : null )
        ),
    } );
    const { pos } = makePOS( order );
    sandbox.POS = pos;
    const instance = createInstance( component, { popup: { close: () => {} }, order } );

    instance.mounted();
    await new Promise( ( resolve ) => setImmediate( resolve ) );
    assert.equal( order.author_id, 72 );
    assert.equal( instance.selectedSalespersonId, 72 );
    assert.equal( instance.salespersons.length, 2 );
    instance.unmounted();
} );

test( 'keypad supports decimal input, shortcuts, note writing and submit guard', () => {
    const order = { total: 50, tendered: 0, change: 0, payments: [], note: '' };
    const { component, sandbox } = loadOptions( paymentSource );
    const { pos, submitted } = makePOS( order );
    sandbox.POS = pos;
    const instance = createInstance( component, {
        popup: { close: () => {} },
        order,
        activePayment: { identifier: 'cash-payment', label: '现金' },
    } );

    instance.inputValue( { identifier: 'decimal' } );
    instance.inputValue( { value: 5 } );
    assert.equal( instance.enteredAmount, 0.5 );
    instance.inputValue( { identifier: 'backspace' } );
    assert.equal( instance.enteredAmount, 0 );

    instance.increaseBy( { value: 50 } );
    assert.equal( instance.enteredAmount, 50 );
    assert.equal( instance.amountShortcuts.join( '|' ), '50|100|200' );

    instance.inputValue( { identifier: 'note' } );
    assert.equal( instance.noteEditor, true );
    instance.orderNote = '门口自提';
    instance.saveOrderNote();
    assert.equal( order.note, '门口自提' );

    instance.combinedPayment = true;
    instance.backValue = '50';
    instance.inputValue( { identifier: 'next' } );
    assert.equal( order.payments.length, 1 );
    assert.equal( order.tendered, 50 );

    instance.isPaying = true;
    instance.confirmAmount();
    instance.makeFullPayment();
    assert.equal( order.payments.length, 1 );
    assert.equal( submitted.length, 0 );
} );

test( 'unchecked combined payment submits on full amount and only adds partial otherwise', async () => {
    const order = { total: 50, tendered: 0, change: 0, payments: [] };
    const { component, sandbox } = loadOptions( paymentSource );
    const { pos, submitted, printed } = makePOS( order );
    sandbox.POS = pos;
    sandbox.Popup.show = () => ( { close: () => {} } );
    const instance = createInstance( component, {
        popup: { close: () => {} },
        order,
        combinedPayment: false,
        activePayment: { identifier: 'cash-payment', label: '现金' },
    } );

    instance.mounted();
    instance.backValue = '20';
    instance.confirmAmount();
    assert.equal( order.payments.length, 1 );
    assert.equal( submitted.length, 0 );

    instance.backValue = '30';
    instance.confirmAmount();
    assert.equal( order.payments.length, 2 );
    assert.equal( submitted.length, 1 );
    await new Promise( ( resolve ) => setImmediate( resolve ) );
    assert.equal( printed.length, 1 );

    instance.printReceipt = false;
    instance.submitOrder();
    await new Promise( ( resolve ) => setImmediate( resolve ) );
    assert.equal( printed.length, 1 );
    instance.unmounted();
} );

function createRegistersPopup( extra = {} ) {
    const messages = { error: [], info: [] };
    const sandboxExtra = {
        FormValidation: class {},
        nsNumpad: { name: 'ns-numpad' },
        popupResolver: () => {},
        nsSnackBar: {
            error: ( value ) => messages.error.push( value ),
            info: ( value ) => messages.info.push( value ),
            success: () => {},
        },
        POS: { userCan: () => true, settings: { subscribe: () => ( { unsubscribe: () => {} } ) } },
        ...extra,
    };
    const { component, sandbox } = loadOptions( registersPopupSource, sandboxExtra );
    sandbox.nsHttpClient.get = ( url ) => ( {
        subscribe: ( { next, error } ) => {
            if ( url === '/api/cash-registers/used' ) {
                return error( { status: 403, message: 'No register has been opened by the logged user.' } );
            }
            if ( url === '/api/users/72' ) {
                return next( { id: 72, username: 'admin' } );
            }
            next( null );
        },
    } );
    const instance = createInstance( component, {
        popup: { params: { resolve: () => {} }, close: () => {}, reject: () => {} },
        priorVerification: false,
        settings: { urls: { registers_url: '/dashboard/cash-registers/create' } },
    } );
    return { instance, sandbox, messages };
}

test( 'register selection distinguishes permission, occupancy, disabled and empty states', async () => {
    assert.match( registersPopupSource, /No cash register has been created yet\./ );
    assert.match( shiftSource, /nexopos\.use\.registers/ );
    assert.equal( zhLang[ 'Current account has no permission to use cash registers. Please contact an administrator.' ], '当前账号无使用收银台权限，请联系管理员' );
    assert.equal( zhLang[ 'Cash register is being used by %s. Please close the session first.' ], '收银台已被 %s 使用，请先关班' );
    assert.equal( zhLang[ 'This cash register is disabled.' ], '收银台已禁用' );
    assert.equal( zhLang[ 'No cash register has been created yet.' ], '尚未创建收银台' );
    assert.equal( zhLang[ 'No register is currently opened by you. Please choose a register.' ], '当前没有已开班的收银台，请选择收银机开班' );

    const { instance, sandbox, messages } = createRegistersPopup();
    instance.mounted();

    // /api/cash-registers/used failure no longer leaks the raw 403 text.
    assert.equal( messages.error.length, 0 );
    assert.equal( messages.info[ 0 ], 'No register is currently opened by you. Please choose a register.' );

    await instance.selectRegister( { status: 'disabled', name: 'R1' } );
    assert.equal( messages.error.at( -1 ), 'This cash register is disabled.' );

    sandbox.POS.userCan = () => false;
    await instance.selectRegister( { status: 'closed', name: 'R1' } );
    assert.equal( messages.error.at( -1 ), 'Current account has no permission to use cash registers. Please contact an administrator.' );

    sandbox.POS.userCan = () => true;
    instance.currentUserId = 67;
    sandbox.nsHttpClient.get = ( url ) => ( {
        subscribe: ( { next, error } ) => {
            if ( url === '/api/users/72' ) {
                return next( { id: 72, username: 'admin' } );
            }
            error( { status: 403 } );
        },
    } );
    await instance.selectRegister( { status: 'opened', used_by: 72, name: 'R1' } );
    assert.equal( messages.error.at( -1 ), 'Cash register is being used by admin. Please close the session first.' );

    sandbox.nsHttpClient.get = () => ( { subscribe: ( { error } ) => error( { status: 403, message: 'Unauthorized' } ) } );
    instance.loadRegisters();
    assert.equal( messages.error.at( -1 ), 'Current account has no permission to use cash registers. Please contact an administrator.' );
} );

test( 'change method sits inside the change amount block and Full Payment closes the popup', async () => {
    const statusBlock = paymentSource.match( /<div id="payment-status-display"[\s\S]*?<\/div>\s*<\/div>\s*<\/div>/ );
    assert.ok( statusBlock, 'payment status display block exists' );
    assert.match( statusBlock[ 0 ], /id="change-method-selector"/ );
    assert.ok( statusBlock[ 0 ].indexOf( 'displayedChange' ) < statusBlock[ 0 ].indexOf( 'id="change-method-selector"' ), 'change method appears after the change amount' );

    const order = { total: 50, tendered: 0, change: 0, payments: [] };
    const { component, sandbox } = loadOptions( paymentSource );
    const { pos, submitted } = makePOS( order );
    sandbox.POS = pos;
    sandbox.Popup.show = () => ( { close: () => {} } );

    let closed = 0;
    const instance = createInstance( component, {
        popup: { close: () => { closed++; } },
        order,
        activePayment: { identifier: 'cash-payment', label: '现金' },
        printReceipt: false,
    } );

    instance.mounted();
    instance.makeFullPayment();
    assert.equal( instance.isPaying, true );
    assert.equal( submitted.length, 1 );
    assert.equal( order.payments.length, 1 );
    assert.equal( order.payments[ 0 ].value, 50 );
    await new Promise( ( resolve ) => setImmediate( resolve ) );
    assert.equal( closed, 1 );
    instance.unmounted();
} );

test( 'Full Payment preserves typed overpayment and selected change method', () => {
    const order = { total: 23, tendered: 0, change: 0, payments: [] };
    const { component, sandbox } = loadOptions( paymentSource );
    const { pos, submitted } = makePOS( order );
    sandbox.POS = pos;
    sandbox.Popup.show = () => ( { close: () => {} } );

    const instance = createInstance( component, {
        popup: { close: () => {} },
        order,
        activePayment: { identifier: 'cash-payment', label: '现金' },
        printReceipt: false,
    } );

    instance.mounted();
    instance.changeMethodId = 5;
    instance.backValue = '25';
    instance.allSelected = false;
    assert.equal( instance.displayedChange, 2 );

    instance.makeFullPayment();
    assert.equal( order.payments.length, 1 );
    assert.equal( order.payments[ 0 ].identifier, 'cash-payment' );
    assert.equal( order.payments[ 0 ].value, 25 );
    assert.equal( order.tendered, 25 );
    assert.equal( order.change, 2 );
    assert.equal( submitted.length, 1 );
    assert.equal( submitted[ 0 ].change_payment_type, 5 );
    instance.unmounted();
} );

test( 'register action popup amount keypad starts at units and accepts decimals', () => {
    const actionSource = readSource( '../../resources/ts/popups/ns-pos-cash-registers-action-popup.vue' );
    assert.match( actionSource, /id="register-amount-numpad"/ );
    assert.match( actionSource, /\{ identifier: 'decimal', label: '\.' \}/ );
    assert.match( actionSource, /<ns-pos-amount :value="displayedAmount" :raw="amount" \/>/ );
    assert.doesNotMatch( actionSource, /<ns-numpad :floating="true"/ );

    const { component } = loadOptions( actionSource, {
        FormValidation: class {},
        popupCloser: () => {},
        nsHttpClient: { get: () => ( { subscribe: ( next ) => next( [] ) } ) },
        POS: { settings: { subscribe: () => ( { unsubscribe: () => {} } ) } },
        Popup: { show: () => {} },
    } );
    const instance = createInstance( component, {
        popup: { params: { title: 'Open Register' }, close: () => {} },
    } );
    instance.mounted();

    assert.equal( instance.displayedAmount, 0 );
    const digit = ( value ) => instance.inputValue({ identifier: value, value });

    digit( 1 );
    digit( 0 );
    digit( 0 );
    assert.equal( instance.amount, '100' );
    assert.equal( instance.displayedAmount, 100 );

    instance.inputValue({ identifier: 'decimal' });
    assert.equal( instance.amount, '100.' );
    assert.equal( instance.displayedAmount, 100 );
    digit( 5 );
    digit( 9 );
    digit( 1 );
    assert.equal( instance.amount, '100.59' );
    assert.equal( instance.displayedAmount, 100.59 );

    instance.inputValue({ identifier: 'decimal' });
    assert.equal( instance.amount, '100.59' );

    instance.inputValue({ identifier: 'backspace' });
    assert.equal( instance.amount, '100.5' );
    instance.unmounted();
} );

test( 'opening register collects per-account balances and submits account_balances', () => {
    const actionSource = readSource( '../../resources/ts/popups/ns-pos-cash-registers-action-popup.vue' );
    assert.match( actionSource, /id="opening-account-balances"/ );
    assert.match( actionSource, /id="opening-total-display"/ );
    assert.match( actionSource, /<div v-if="! isMultiAccount" id="register-amount-input"/ );
    assert.match( actionSource, /\/api\/cash-registers\/opening-accounts/ );
    assert.match( actionSource, /fields\.account_balances\s*=\s*balances/ );
    assert.equal( zhLang[ 'Total Opening Balance' ], '期初总余额' );

    const accounts = [
        { id: 4, name: '现金', system_identifier: 'cash' },
        { id: 25, name: '微信', system_identifier: 'wechat' },
        { id: 26, name: '支付宝', system_identifier: 'alipay' },
    ];
    let submitted = null;
    const { component, sandbox } = loadOptions( actionSource, {
        FormValidation: class {
            validateFields() { return true; }
            extractFields() { return { description: '' }; }
        },
        popupCloser: () => {},
        nsHttpClient: {
            get: ( url ) => ( {
                subscribe: ( next ) => ( typeof next === 'function' ? next : next.next )(
                    url === '/api/cash-registers/opening-accounts' ? accounts : []
                ),
            } ),
            post: ( url, fields ) => {
                submitted = { url, fields };
                return { subscribe: ( { next } ) => next( { message: 'Opened' } ) };
            },
        },
        POS: { settings: { subscribe: () => ( { unsubscribe: () => {} } ) } },
        nsPosConfirmPopupVue: { name: 'ns-pos-confirm-popup' },
        Popup: { show: ( popup, params ) => params.onAction( true ) },
    } );
    const instance = createInstance( component, {
        popup: {
            params: {
                title: 'Open Register',
                action: 'open',
                identifier: 'ns.cash-registers-opening',
                register_id: 8,
                resolve: () => {},
                close: () => {},
            },
            close: () => {},
        },
        register_id: 8,
    } );

    instance.mounted();
    assert.equal( instance.isOpening, true );
    assert.equal( instance.openingAccounts.length, 3 );
    assert.equal( instance.selectedOpeningAccountId, 4 );
    assert.equal( instance.openingLoaded, true );

    const digit = ( value ) => instance.inputValue({ identifier: value, value });
    digit( 1 );
    digit( 0 );
    digit( 0 );
    assert.equal( instance.openingBalances[ 4 ], '100' );
    assert.equal( instance.openingTotal, 100 );

    instance.selectOpeningAccount( 25 );
    assert.equal( instance.amount, '0' );
    digit( 1 );
    digit( 2 );
    instance.inputValue({ identifier: 'decimal' });
    assert.equal( instance.openingBalances[ 25 ], '12.' );
    assert.equal( instance.displayedAmount, 12 );
    assert.equal( instance.openingTotal, 112 );

    instance.selectOpeningAccount( 26 );
    digit( 5 );
    instance.inputValue({ identifier: 'decimal' });
    digit( 5 );
    assert.equal( instance.openingTotal, 117.5 );

    instance.submit();
    assert.equal( submitted.url, '/api/cash-registers/open/8' );
    assert.equal( submitted.fields.amount, 117.5 );
    assert.deepEqual( { ...submitted.fields.account_balances }, { 4: 100, 25: 12, 26: 5.5 } );
    instance.unmounted();
} );

test( 'closing register prefills account balances and submits per-account counted amounts', () => {
    const actionSource = readSource( '../../resources/ts/popups/ns-pos-cash-registers-action-popup.vue' );
    const historySource = readSource( '../../resources/ts/popups/ns-pos-cash-registers-history-popup.vue' );
    assert.match( actionSource, /isClosing\(\)/ );
    assert.match( historySource, /id="handover-account-history"/ );
    assert.match( historySource, /\/api\/cash-registers\/account-handovers\// );
    assert.match( historySource, /'register-close'[\s\S]{0,60}'register-closing'/ );
    assert.equal( zhLang[ 'Handover Account Balances' ], '交接班账户明细' );

    let submitted = null;
    const { component, sandbox } = loadOptions( actionSource, {
        FormValidation: class {
            validateFields() { return true; }
            extractFields() { return { description: '' }; }
        },
        popupCloser: () => {},
        nsHttpClient: {
            get: () => ( { subscribe: ( next ) => next( [] ) } ),
            post: ( url, fields ) => {
                submitted = { url, fields };
                return { subscribe: ( { next } ) => next( { message: 'Closed' } ) };
            },
        },
        POS: { settings: { subscribe: ( cb ) => {
            cb( { register: { id: 8 } } );
            return { unsubscribe: () => {} };
        } } },
        nsPosConfirmPopupVue: { name: 'ns-pos-confirm-popup' },
        Popup: { show: ( popup, params ) => params.onAction( true ) },
    } );
    const instance = createInstance( component, {
        popup: {
            params: {
                title: 'Close Register',
                action: 'close',
                identifier: 'ns.cash-registers-closing',
                register: {
                    id: 8,
                    balance: 100,
                    account_balances: [
                        { id: 4, name: '现金', balance: 60 },
                        { id: 25, name: '微信', balance: 40 },
                    ],
                },
                resolve: () => {},
                close: () => {},
            },
            close: () => {},
        },
    } );

    instance.mounted();
    assert.equal( instance.isClosing, true );
    assert.equal( instance.isMultiAccount, true );
    assert.equal( instance.openingAccounts.length, 2 );
    assert.equal( instance.openingTotal, 100 );
    assert.equal( instance.amount, '60' );

    instance.inputValue({ identifier: 'backspace' });
    instance.inputValue({ identifier: 5, value: 5 });
    assert.equal( instance.openingBalances[ 4 ], '5' );
    assert.equal( instance.openingTotal, 45 );

    instance.submit();
    assert.equal( submitted.url, '/api/cash-registers/close/8' );
    assert.equal( submitted.fields.amount, 45 );
    assert.deepEqual( { ...submitted.fields.account_balances }, { 4: 5, 25: 40 } );
    instance.unmounted();
} );

test( 'register history popup shows per-account balances, summaries, labelled totals and handover metadata', () => {
    const historySource = readSource( '../../resources/ts/popups/ns-pos-cash-registers-history-popup.vue' );
    assert.match( historySource, /id="current-account-balances"/ );
    assert.match( historySource, /id="account-summary"/ );
    assert.match( historySource, /id="history-details"/ );
    assert.match( historySource, /id="session-metrics"/ );
    assert.match( historySource, /Session Income/ );
    assert.match( historySource, /Session Account Total Balance/ );
    assert.match( historySource, /Session Expense/ );
    assert.match( historySource, /:value="salesAmount"/ );
    assert.match( historySource, /:value="totalOnHand" compact \/>/ );
    assert.match( historySource, /Total On Hand/ );
    assert.match( historySource, /Read Only/ );
    assert.match( historySource, /history\.action_label/ );
    assert.match( historySource, /history\.account_name/ );
    assert.match( historySource, /history\.order_code/ );
    assert.match( historySource, /formatTime\( history\.created_at \)/ );
    assert.match( historySource, /'register-order-overpayment'/ );
    assert.match( historySource, /handover\.author_name/ );
    assert.match( historySource, /handover\.description/ );
    assert.match( historySource, /@click="toggleHandover\( handover\.id \)"/ );
    assert.match( historySource, /handover-details-/ );
    assert.match( historySource, /handover\.accounts/ );
    assert.match( historySource, /handover\.opening\?\.accounts/ );
    assert.match( historySource, /handover\.closing\?\.accounts/ );
    assert.match( historySource, /handover\.account_summary/ );
    assert.match( historySource, /handover\.order_count/ );
    assert.match( historySource, /handover\.sales_amount/ );
    assert.match( historySource, /handover\.expected_total/ );
    assert.match( historySource, /handover\.difference_total/ );
    for ( const key of [ 'Shift', 'Opened At', 'Opened By', 'Opening Total', 'Closed At', 'Closed By', 'Closing Total', 'Expected Total', 'Counted Total', 'Difference Total', 'Expected', 'Counted', 'Difference', 'Orders Count', 'Sales Amount', 'Per Account Details', 'Balanced', 'Surplus' ] ) {
        assert.match( historySource, new RegExp( key.replace( ' ', '\\s' ) ) );
        assert.equal( zhLang[ key ], {
            'Shift': '班次', 'Opened At': '开班时间', 'Opened By': '开班人', 'Opening Total': '开班组总金额',
            'Closed At': '关班时间', 'Closed By': '关班人', 'Closing Total': '关班组总金额',
            'Expected Total': '应有金额合计', 'Counted Total': '实点金额合计', 'Difference Total': '差异合计',
            'Expected': '应有金额', 'Counted': '实点金额', 'Difference': '差异',
            'Orders Count': '订单数', 'Sales Amount': '销售额', 'Per Account Details': '按账户明细',
            'Balanced': '正常', 'Surplus': '盈余',
        }[ key ] );
    }
    const summaryIndex = historySource.indexOf( 'id="account-summary"' );
    const handoverIndex = historySource.indexOf( 'id="handover-account-history"' );
    assert.ok( summaryIndex > 0 && handoverIndex > summaryIndex, 'handover account history appears below account summary' );
    assert.equal( zhLang[ 'Current Account Balances' ], '当前各账户余额' );
    assert.equal( zhLang[ 'Final Account Balances' ], '关班账户余额' );
    assert.equal( zhLang[ 'Account Summary' ], '账户汇总' );
    assert.equal( zhLang[ 'Overpayment Adjustment' ], '超收补记' );
    assert.equal( zhLang[ 'Total On Hand' ], '在手合计' );
    assert.equal( zhLang[ 'Session Income' ], '本班次销售额' );
    assert.equal( zhLang[ 'Session Account Total Balance' ], '本班次账户总余额' );
    assert.equal( zhLang[ 'Session Expense' ], '本班次支出' );

    const report = {
        total_in: 812,
        total_out: 15.5,
        sales_amount: 7.5,
        order_count: 1,
        is_read_only: false,
        current_account_balances: [
            { id: 4, name: '现金', balance: 252 },
            { id: 25, name: '微信', balance: 251 },
            { id: 26, name: '支付宝', balance: 293.5 },
        ],
        account_summary: [
            { id: 4, name: '现金', opening_balance: 200, received: 52, change: 0, cash_in: 0, cash_out: 0, refund: 0, on_hand: 252 },
            { id: 25, name: '微信', opening_balance: 250, received: 10, change: 9, cash_in: 0, cash_out: 0, refund: 0, on_hand: 251 },
            { id: 26, name: '支付宝', opening_balance: 300, received: 0, change: 6.5, cash_in: 0, cash_out: 0, refund: 0, on_hand: 293.5 },
        ],
        history: [
            {
                id: 148, action: 'register-opening', action_label: 'Opening', label: 'Opening',
                account_name: null, value: 750, order_code: null, created_at: '2026-12-27T06:00:00.000000Z',
                account_balances: [ { id: 4, name: '现金', balance: 200 } ],
            },
            {
                id: 149, action: 'register-order-payment', action_label: 'Payment', label: '261227-009 的付款 现金',
                account_name: '现金', value: 25, order_code: '261227-009', created_at: '2026-12-27T06:01:00.000000Z',
                account_balances: [],
            },
            {
                id: 'overpayment-563', action: 'register-order-overpayment', action_label: 'Overpayment Adjustment',
                label: '超收: 现金', account_name: '现金', value: 1.5, order_code: '261227-009',
                created_at: '2026-12-27T06:01:01.000000Z', account_balances: [],
            },
        ],
    };
    const handovers = [
        {
            id: 147, created_at: '2026-12-27T06:50:16.000000Z', author_id: 67,
            author_name: 'ssg105', description: 'end of shift', value: 600,
            accounts: [ { id: 4, name: '现金', balance: 200 } ],
        },
    ];
    const { component, sandbox } = loadOptions( historySource, {
        popupResolver: () => {},
        POS: {
            settings: { subscribe: () => ( { unsubscribe: () => {} } ) },
            print: { process: () => {} },
        },
        nsHttpClient: { get: ( url ) => ( {
            subscribe: ( { next } ) => next( url.includes( 'account-handovers' ) ? handovers : report ),
        } ) },
    } );
    sandbox.POS = {
        settings: { subscribe: () => ( { unsubscribe: () => {} } ) },
        print: { process: () => {} },
    };
    const instance = createInstance( component, {
        popup: { close: () => {} },
        register: { status: 'opened' },
        settings: { register: { id: 8 } },
    } );

    instance.mounted();
    assert.equal( instance.totalIn, 812 );
    assert.equal( instance.totalOut, 15.5 );
    assert.equal( instance.salesAmount, 7.5 );
    assert.equal( instance.sessionOrderCount, 1 );
    assert.equal( instance.totalOnHand, 796.5 );
    assert.equal( instance.currentAccountBalances.length, 3 );
    assert.equal( instance.isReadOnly, false );
    assert.equal( instance.historyRows.length, 3 );
    assert.equal( instance.historyRows[ 2 ].account_name, '现金' );
    assert.equal( instance.historyClass( { action: 'register-order-overpayment' } ), 'info' );
    assert.equal( instance.formatTime( '2026-12-27T06:01:01.000000Z' ), '2026-12-27 06:01:01' );
    assert.equal( instance.handovers[ 0 ].author_name, 'ssg105' );
    assert.equal( instance.handovers[ 0 ].description, 'end of shift' );
    assert.equal( instance.expandedHandoverId, null );
    instance.toggleHandover( 147 );
    assert.equal( instance.expandedHandoverId, 147 );
    assert.match( instance.differenceClass( 0 ), /text-success-secondary/ );
    assert.match( instance.differenceClass( -5 ), /text-error-secondary/ );
    assert.match( instance.differenceClass( 5 ), /text-warning-tertiary/ );
    assert.equal( instance.differenceLabel( 0 ), 'Balanced' );
    assert.equal( instance.differenceLabel( -5 ), 'Shortage' );
    assert.equal( instance.differenceLabel( 5 ), 'Surplus' );
    instance.toggleHandover( 147 );
    assert.equal( instance.expandedHandoverId, null );
    instance.unmounted();

    instance.cashRegisterReport = { is_read_only: true, history: [] };
    assert.equal( instance.isReadOnly, true );
} );
