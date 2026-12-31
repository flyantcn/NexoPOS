import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import test from 'node:test';

const read = ( path ) => readFileSync( new URL( '../../' + path, import.meta.url ), 'utf8' );

const paymentPopup = read( 'resources/ts/popups/ns-pos-payment-popup.vue' );
const cartSource = read( 'resources/ts/pages/dashboard/pos/ns-pos-cart.vue' );
const clearCartButton = read( 'resources/ts/pages/dashboard/pos/cart-buttons/ns-pos-void-button.vue' );
const zhLang = JSON.parse( read( 'lang/zh.json' ) );

test( 'payment popup renders as a compact centered card instead of full screen', () => {
    assert.match( paymentPopup, /id="ns-payment-popup" class="w-full h-full md:w-auto md:h-auto md:p-2 flex items-center justify-center overflow-hidden"/ );
    assert.match( paymentPopup, /md:w-\[860px\] md:h-\[640px\]/ );
    assert.match( paymentPopup, /class="select-none text-fontcolor text-xl border border-pos-button-edge rounded hover:bg-success-primary\/10 hover:border-success-secondary h-11 flex items-center justify-center cursor-pointer"/ );
    assert.match( paymentPopup, /class="text-3xl font-bold text-success-secondary"/ );
    assert.doesNotMatch( paymentPopup, /w-screen h-screen p-4/ );
    assert.doesNotMatch( paymentPopup, /ns-numpad-key text-2xl border h-14/ );
    assert.match( paymentPopup, /id="payment-methods" class="flex flex-wrap items-center gap-2"/ );
    assert.match( paymentPopup, /<label class="flex items-center gap-2 text-lg cursor-pointer border border-pos-button-edge rounded px-3 h-12">/ );
    assert.match( paymentPopup, /class="w-4 h-4"/ );
    assert.match( paymentPopup, /class="border border-pos-button-edge rounded px-3 h-12 text-lg outline-hidden flex items-center justify-center gap-1\.5"/ );
} );

test( 'cart delete icon decrements quantity without confirmation and removes last unit', async () => {
    assert.match( cartSource, /@click="decrementProduct\( product, index \)"/ );
    assert.doesNotMatch( cartSource, /@click="removeUsingIndex\( index \)"/ );
    assert.doesNotMatch( cartSource, /Would you like to delete this product \?/ );

    const changes = [];
    const removals = [];
    const pos = {
        updateProduct( product, data, index ) {
            changes.push( { quantity: data.quantity, index } );
        },
        removeProductUsingIndex: async ( index ) => {
            removals.push( index );
        },
    };

    const methodMatch = cartSource.match( /(async decrementProduct\( product, index \) \{[\s\S]*?\n        \},)/ );
    assert.ok( methodMatch );

    const sandbox = {
        ActionPermissions: { canProceed: async () => true },
        POS: pos,
        console,
        Promise,
        Number,
    };
    vm.runInNewContext( `globalThis.__instance = { decrementingIndex: null, ${methodMatch[ 1 ]} };`, sandbox );

    const instance = sandbox.__instance;

    const product = { quantity: 3 };
    await instance.decrementProduct( product, 2 );
    assert.deepEqual( changes, [ { quantity: 2, index: 2 } ] );
    assert.deepEqual( removals, [] );

    await instance.decrementProduct( { quantity: 1 }, 0 );
    assert.equal( changes.length, 1 );
    assert.deepEqual( removals, [ 0 ] );
    assert.equal( instance.decrementingIndex, null );
} );

test( 'clear cart button disables when empty and asks lightweight confirmation before POS.resetCurrentCart', () => {
    assert.match( clearCartButton, /POS\.resetCurrentCart\(\)/ );
    assert.match( clearCartButton, /__\( 'Clear Cart' \)/ );
    assert.match( clearCartButton, /isEmpty\(\) \? 'opacity-50 cursor-not-allowed' : ''/ );
    assert.match( clearCartButton, /Popup\.show\( nsPosConfirmPopupVue/ );
    assert.doesNotMatch( clearCartButton, /POS\.voidOrder/ );
    assert.equal( zhLang[ 'Clear Cart' ], '清空购物车' );
    assert.equal( zhLang[ 'Would you like to clear the current cart?' ], '确定清空当前购物车吗？' );
    assert.match( clearCartButton, /POS\.products\.subscribe/ );
    assert.match( clearCartButton, /this\.cartCount = \( products \|\| \[\] \)\.length/ );

    const shown = [];
    let resets = 0;
    let cartProducts = [];
    const script = clearCartButton.match( /<script[^>]*>([\s\S]*?)<\/script>/ )[ 1 ];
    const sandbox = {
        __: ( value ) => value,
        Popup: { show: ( popup, params ) => shown.push( { popup, params } ) },
        nsPosConfirmPopupVue: { name: 'ns-pos-confirm-popup' },
        POS: {
            reset: () => { throw new Error( 'POS.reset should not be called' ); },
            resetCurrentCart: () => resets++,
            products: { getValue: () => cartProducts },
        },
    };
    const code = script
        .replace( /^\s*import .*?;\s*$/gm, '' )
        .replace( /export default\s*/, 'globalThis.__component = ' );
    vm.runInNewContext( code, sandbox );

    const options = sandbox.__component;
    const instance = ( order ) => ( {
        order,
        isEmpty: options.methods.isEmpty,
        clearCart: options.methods.clearCart,
    } );

    const empty = instance( {} );
    assert.equal( empty.isEmpty(), true );
    empty.clearCart();
    assert.equal( shown.length, 0 );

    cartProducts = [ { id: 1 } ];
    const filled = instance( {} );
    assert.equal( filled.isEmpty(), false );
    filled.clearCart();
    assert.equal( shown.length, 1 );
    assert.equal( resets, 0 );

    shown[ 0 ].params.onAction( false );
    assert.equal( resets, 0 );
    shown[ 0 ].params.onAction( true );
    assert.equal( resets, 1 );
} );
