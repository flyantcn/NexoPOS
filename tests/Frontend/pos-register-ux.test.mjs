import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import test from 'node:test';

const read = ( path ) => readFileSync( new URL( '../../' + path, import.meta.url ), 'utf8' );

const crudForm = read( 'resources/ts/components/ns-crud-form.vue' );
const crudTable = read( 'resources/ts/components/ns-crud.vue' );
const crudFormBlade = read( 'resources/views/pages/dashboard/crud/form.blade.php' );
const posInit = read( 'resources/ts/pos-init.ts' );
const posView = read( 'resources/ts/pages/dashboard/pos/ns-pos.vue' );
const selectPopup = read( 'resources/ts/popups/ns-pos-cash-registers-popup.vue' );
const optionsPopup = read( 'resources/ts/popups/ns-pos-cash-registers-options-popup.vue' );
const shiftButton = read( 'resources/ts/pages/dashboard/pos/header-buttons/ns-pos-shift-button.vue' );
const zhLang = JSON.parse( read( 'lang/zh.json' ) );

test( 'creating a cash register redirects to the list and shows the success notice', () => {
    assert.match( crudForm, /'redirectToListOnCreate'/ );
    assert.match( crudForm, /if \( this\.redirectToListOnCreate && this\.submitMethod/ );
    assert.match( crudForm, /sessionStorage\.setItem\( 'ns_crud_success_message', result\.message \)/ );
    assert.match( crudForm, /return document\.location\s*=\s*this\.links\.list;/ );
    assert.match( crudFormBlade, /:redirect-to-list-on-create="\{\{ \$instance instanceof \\App\\Crud\\RegisterCrud \? 'true' : 'false' \}\}"/ );
    assert.match( crudTable, /sessionStorage\.getItem\( 'ns_crud_success_message' \)/ );
    assert.match( crudTable, /nsSnackBar\.success\( pendingMessage \)/ );
} );

test( 'POS restores an opened register and guides opening before payment or hold', () => {
    assert.match( posInit, /async initRegisterSession\(\)/ );
    assert.match( posInit, /_userPermissions\.getValue\(\)\.length === 0/ );
    assert.match( posInit, /_options\.subscribe\( options =>[\s\S]*?ns_pos_registers_enabled !== undefined/ );
    assert.match( posInit, /nsHttpClient\.get\( '\/api\/cash-registers\/used' \)/ );
    assert.match( posInit, /order\.register_id = register\.id;/ );
    assert.match( posInit, /Popup\.show\( nsPosCashRegistersPopupVue, \{ resolve, reject \}, \{/ );
    assert.match( posInit, /closeOnOverlayClick: false/ );
    assert.match( posInit, /ns_pos_registers_enabled !== 'yes'/ );
    assert.match( posInit, /hasSelectedRegister\(\)/ );
    assert.match( posInit, /async runPaymentQueue\(\) \{\s*if \( ! this\.hasSelectedRegister\(\) \)/ );
    assert.match( posInit, /submitOrder\(orderFields = \{\}\) \{[\s\S]*?if \( ! this\.hasSelectedRegister\(\) \)/ );
    assert.match( posInit, /Unable to process payment/ );
    assert.match( posInit, /this\.initRegisterSession\(\);/ );
    assert.match( posView, /POS\.initRegisterSession\(\)\.catch/ );
    assert.doesNotMatch( posInit, /allowSkip/ );
    assert.doesNotMatch( selectPopup, /allowSkip|skipPopup/ );
    assert.equal( zhLang[ 'No cash register selected. Unable to process payment.' ], '未选择收银台，无法收款，请先开班' );
} );

test( 'shift options popup shows the register name, status and opening balance', () => {
    assert.match( optionsPopup, /id="shift-register-summary"/ );
    assert.match( optionsPopup, /\{\{ register\.name \|\| __\( 'Cash Register' \) \}\}/ );
    assert.match( optionsPopup, /\{\{ shiftStatusLabel \}\}/ );
    assert.match( optionsPopup, /register\.cashier\?\.username \|\| '#' \+ register\.used_by/ );
    assert.match( optionsPopup, /register\.opening_balance/ );
    assert.match( optionsPopup, /__\( 'Session not opened\. Click to open a register\.' \)/ );
    assert.match( optionsPopup, /@click="switchRegister\(\)">\{\{ __\( 'Session not opened\. Click to open a register\.' \) \}\}/ );
    assert.equal( zhLang[ 'Shift Opened' ], '已开班' );
    assert.equal( zhLang[ 'Not Opened' ], '未开班' );
    assert.equal( zhLang[ 'Session not opened. Click to open a register.' ], '未开班，点击开班' );
} );

test( 'shift options expose handover, switch register and exit cashier safely', () => {
    assert.match( optionsPopup, /__\( 'Shift Handover \(Close Register\)' \)/ );
    assert.match( optionsPopup, /__\( 'Switch Register' \)/ );
    assert.match( optionsPopup, /__\( 'Exit Cashier' \)/ );
    assert.match( optionsPopup, /switchRegister\(\)/ );
    assert.match( optionsPopup, /logoutCashier\(\)/ );
    assert.match( optionsPopup, /if \( this\.hasUnsavedCart\(\) \)/ );
    assert.match( optionsPopup, /Please close the register before switching\./ );
    assert.match( optionsPopup, /document\.location = '\/sign-out';/ );
    assert.match( shiftButton, /response\.button === 'switch_register'/ );
    assert.match( shiftButton, /Popup\.show\( nsPosCashRegistersPopupVue/ );
    assert.match( shiftButton, /delete order\.register_id;/ );
    assert.match( shiftButton, /POS\.initRegisterSession\(\)\.catch/ );
    assert.equal( zhLang[ 'Shift Handover (Close Register)' ], '交接班（关班）' );
    assert.equal( zhLang[ 'Switch Register' ], '切换收银台' );
    assert.equal( zhLang[ 'Exit Cashier' ], '退出收银员' );
    assert.equal( zhLang[ 'Please close the register before switching.' ], '请先关班，再切换收银台' );
    assert.equal( zhLang[ 'Please clear the cart before exiting the cashier.' ], '请先清空购物车，再退出收银员' );
    assert.equal( zhLang[ 'Please close the register before exiting the cashier.' ], '请先关班，再退出收银员' );

    const script = optionsPopup.match( /<script[^>]*>([\s\S]*?)<\/script>/ )[ 1 ];
    const errors = [];
    const resolved = [];
    let location = '';
    let cartProducts = [ { id: 1 } ];
    let opened = true;
    const sandbox = {
        __: ( value ) => value,
        nsHttpClient: { get: () => ({ subscribe: () => {} }) },
        nsSnackBar: { error: ( message ) => errors.push( message ) },
        nsCurrency: ( value ) => String( value ),
        popupCloser: () => {},
        popupResolver: ( state ) => resolved.push( state ),
        POS: { products: { getValue: () => cartProducts } },
        document: { get location() { return location; }, set location( value ) { location = value; } },
    };
    const code = script
        .replace( /^\s*import .*?;\s*$/gm, '' )
        .replace( /export default\s*/, 'globalThis.__component = ' );
    vm.runInNewContext( code, sandbox );

    const options = sandbox.__component;
    const ctx = () => ( {
        register: { status: opened ? 'opened' : 'closed', name: 'Front Register 01', used_by: 67, opening_balance: 100 },
        get isRegisterOpened() { return options.computed.isRegisterOpened.call( this ); },
        get shiftStatusLabel() { return options.computed.shiftStatusLabel.call( this ); },
        hasUnsavedCart: options.methods.hasUnsavedCart,
        popupResolver: options.methods.popupResolver,
        switchRegister: options.methods.switchRegister,
        logoutCashier: options.methods.logoutCashier,
    } );

    const active = ctx();
    assert.equal( active.isRegisterOpened, true );
    assert.equal( active.shiftStatusLabel, 'Shift Opened' );
    assert.equal( active.hasUnsavedCart(), true );
    active.switchRegister();
    assert.equal( errors.at( -1 ), 'Please close the register before switching.' );
    active.logoutCashier();
    assert.equal( errors.at( -1 ), 'Please clear the cart before exiting the cashier.' );
    assert.equal( location, '' );

    cartProducts = [];
    assert.equal( active.hasUnsavedCart(), false );
    active.logoutCashier();
    assert.equal( errors.at( -1 ), 'Please close the register before exiting the cashier.' );
    assert.equal( location, '' );

    opened = false;
    const closed = ctx();
    assert.equal( closed.shiftStatusLabel, 'Not Opened' );
    closed.switchRegister();
    assert.equal( resolved.at( -1 ).button, 'switch_register' );
    closed.logoutCashier();
    assert.equal( location, '/sign-out' );
} );
