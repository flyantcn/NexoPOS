import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const read = ( path ) => readFileSync( new URL( '../../' + path, import.meta.url ), 'utf8' );

const cart = read( 'resources/ts/pages/dashboard/pos/ns-pos-cart.vue' );
const dropdown = read( 'resources/ts/pages/dashboard/pos/ns-pos-dropdown.vue' );
const toolbar = read( 'resources/ts/pages/dashboard/pos/ns-pos-product-entry-toolbar.vue' );
const lightPosCss = read( 'resources/css/light/_pos.css' );
const darkPosCss = read( 'resources/css/dark/_pos.css' );
const phosphorPosCss = read( 'resources/css/phosphor/_pos.css' );
const snackbar = read( 'resources/ts/libraries/snackbar.ts' );
const holdButton = read( 'resources/ts/pages/dashboard/pos/cart-buttons/ns-pos-hold-button.vue' );
const holdPopup = read( 'resources/ts/popups/ns-pos-hold-orders-popup.vue' );
const paymentPopup = read( 'resources/ts/popups/ns-pos-payment-popup.vue' );

const headerButtons = [
    'ns-pos-cart-comment-button.vue',
    'ns-pos-cart-taxes-button.vue',
    'ns-pos-cart-coupons-button.vue',
    'ns-pos-cart-settings-button.vue',
    'ns-pos-cart-quick-product-button.vue',
];

test('toolbox beautification keeps zero extra width and aligns buttons, arrow and hover feedback', () => {
    assert.match( cart, /id="cart-toolbox" class="w-full p-2 border-b">\s*<div class="border rounded overflow-hidden">\s*<div class="flex flex-nowrap">/ );

    for ( const file of headerButtons ) {
        const source = read( 'resources/ts/pages/dashboard/pos/cart-header-buttons/' + file );
        assert.match( source, /h-10 px-1 outline-hidden flex items-center transition-colors/ );
        assert.doesNotMatch( source, /px-[23]/ );
    }

    assert.match( lightPosCss, /rounded-none cursor-pointer transition-colors;[\s\S]*?&:hover \{\s*@apply bg-input-button-active\/50;/ );
    assert.match( darkPosCss, /rounded-none border-r transition-colors;/ );
    assert.match( phosphorPosCss, /rounded-none border-r transition-colors;/ );

    assert.match( dropdown, /flex items-center justify-center py-2 px-1 font-semibold outline-hidden transition-colors/ );
    assert.match( dropdown, /<i class="las la-angle-down ml-1 text-xs"><\/i>/ );

    assert.match( toolbar, /w-\[160px\] shrink-0 flex items-center overflow-hidden bg-input-background border border-pos-button-edge/ );
    assert.match( toolbar, /border-l border-pos-button-edge outline-hidden transition-colors hover:bg-input-button-active\/50/ );
});

test('only success snackbar is compact while error and info keep original size', () => {
    assert.match( snackbar, /const snackClass = type === 'success'\s*\? 'md:rounded py-1\.5 px-2\.5 md:w-1\/3 md:max-w-sm w-full text-sm z-10 md:my-2 shadow-lg flex justify-between items-center zoom-in-entrance anim-duration-300 ns-notice success'/ );
    assert.match( snackbar, /: `md:rounded py-2 px-3 md:w-2\/5 w-full z-10 md:my-2 shadow-lg flex justify-between items-center zoom-in-entrance anim-duration-300 ns-notice \$\{snackThemeClass\}`/ );
    assert.match( snackbar, /success\( message, label = null, options: SnackBarOptions = \{ duration: 3000, type : 'success' \}\)/ );
});

test('hold button submits directly with generated title and no reference popup', () => {
    assert.doesNotMatch( holdButton, /nsPosHoldOrdersPopupVue/ );
    assert.doesNotMatch( holdButton, /Popup\.show\( nsPosHoldOrdersPopupVue/ );
    assert.match( holdButton, /nsHooks\.applyFilters\( 'ns-override-hold-popup', \(\) => \{/ );
    assert.match( holdButton, /this\.order\.title\s*=\s*this\.order\.title \|\| defaultTitle/ );
    assert.match( holdButton, /\$\{ __\( 'Hold' \) \}/ );
    assert.match( holdButton, /this\.order\.payment_status\s*=\s*'hold'/ );
    assert.match( holdButton, /POS\.order\.next\( this\.order \)/ );
    assert.match( holdButton, /POS\.submitOrder\(\)\.then/ );
    assert.match( holdButton, /ns_pos_keyboard_hold_order/ );
    assert.match( holdPopup, /if \( ! this\.show \) \{[\s\S]*?this\.popup\.params\.resolve\(\{ title: this\.title \}\);\s*return;/ );
    assert.match( holdPopup, /this\.\$nextTick\( \(\) => \{[\s\S]*?this\.\$refs\[ 'reference' \]\?\.focus\(\);/ );
});

test('combined payment checkbox and dynamic gateways remain available in payment popup', () => {
    assert.match( paymentPopup, /v-model="combinedPayment" @change="toggleCombinedPayment\(\)"/ );
    assert.match( paymentPopup, /v-for="payment of paymentsType"/ );
    assert.match( paymentPopup, /id="payment-list" v-if="combinedPayment"/ );
    assert.match( paymentPopup, /confirmAmount\(\)/ );
    assert.match( paymentPopup, /POS\.addPayment\(\{/ );
    assert.match( paymentPopup, /nsHooks\.addAction\( 'ns-pos-payment-submit-settled', 'ns-pos-payment-submit-guard'/ );
});
