import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const cart = readFileSync( new URL( '../../resources/ts/pages/dashboard/pos/ns-pos-cart.vue', import.meta.url ), 'utf8' );
const pos = readFileSync( new URL( '../../resources/ts/pages/dashboard/pos/ns-pos.vue', import.meta.url ), 'utf8' );
const grid = readFileSync( new URL( '../../resources/ts/pages/dashboard/pos/ns-pos-grid.vue', import.meta.url ), 'utf8' );
const toolbar = readFileSync( new URL( '../../resources/ts/pages/dashboard/pos/ns-pos-product-entry-toolbar.vue', import.meta.url ), 'utf8' );
const ordersButton = readFileSync( new URL( '../../resources/ts/pages/dashboard/pos/header-buttons/ns-pos-pending-orders-button.vue', import.meta.url ), 'utf8' );
const holdButton = readFileSync( new URL( '../../resources/ts/pages/dashboard/pos/cart-buttons/ns-pos-hold-button.vue', import.meta.url ), 'utf8' );
const voidButton = readFileSync( new URL( '../../resources/ts/pages/dashboard/pos/cart-buttons/ns-pos-void-button.vue', import.meta.url ), 'utf8' );

test( 'unified mode hides the cart and product tab strip', () => {
    assert.match( cart, /visibleSection === 'cart' && ! isUnified/ );
} );

test( 'cart toolbox keeps default buttons on row one and exposes search and barcode on row two', () => {
    const toolboxStart = cart.indexOf( 'id="cart-toolbox"' );
    const injectedControls = cart.indexOf( 'v-for="component of cartHeaderButtons"', toolboxStart );
    const entryRow = cart.indexOf( 'id="cart-entry-row"', toolboxStart );
    const entryToolbar = cart.indexOf( '<ns-pos-product-entry-toolbar embedded mode="entry"', entryRow );

    assert.notEqual( toolboxStart, -1 );
    assert.ok( injectedControls > toolboxStart );
    assert.ok( entryRow > injectedControls );
    assert.ok( entryToolbar > entryRow );
} );

test( 'Grid Tools dropdown gathers sort, refresh, merge toggle and scanner status', () => {
    const groupB = cart.slice( cart.indexOf( 'ref="groupB"' ), cart.indexOf( 'id="cart-entry-row"' ) );
    assert.match( groupB, /ns-pos-grid-sort-control/ );
    assert.match( groupB, /ns-pos-grid-refresh-button/ );
    assert.match( groupB, /<ns-pos-product-entry-toolbar mode="grid-tools">/ );
} );

test( 'toolbar splits entry and grid-tools modes without duplicating global barcode capture', () => {
    assert.match( toolbar, /mode:\s*\{ type: String, default: 'full' \}/ );
    assert.match( toolbar, /v-if="mode === 'entry'"/ );
    assert.match( toolbar, /v-else-if="mode === 'grid-tools'"/ );
    assert.match( toolbar, /if \(this\.mode !== 'grid-tools'\)[\s\S]*document\.addEventListener\('keydown', this\.onGlobalKeydown, true\)/ );
    assert.match( toolbar, /if \(this\.mode !== 'grid-tools'\)[\s\S]*document\.removeEventListener\('keydown', this\.onGlobalKeydown, true\)/ );
    assert.match( toolbar, /isEditableTarget\(target: any\): boolean \{/ );
    assert.match( toolbar, /onGlobalKeydown\(event: KeyboardEvent\) \{/ );
    assert.doesNotMatch( grid, /id="grid-header"/ );
    assert.doesNotMatch( grid, /ns-pos-product-entry-toolbar/ );
} );

test( 'Orders button matches Hold and Void bottom button layout classes', () => {
    for ( const source of [ holdButton, voidButton, ordersButton ] ) {
        assert.match( source, /flex-shrink-0 w-1\/4 flex items-center font-bold cursor-pointer justify-center [^"]*text-white/ );
        assert.match( source, /flex-auto/ );
        assert.match( source, /mr-2 text-2xl lg:text-xl las la-/ );
        assert.match( source, /text-lg hidden md:inline lg:text-2xl/ );
    }
    assert.match( ordersButton, /id="orders-button"/ );
    assert.doesNotMatch( ordersButton, /class="ns-button default"/ );
    assert.doesNotMatch( ordersButton, /h-12/ );
} );

test( 'the POS shell no longer renders a toolbar above the cart', () => {
    assert.doesNotMatch( pos, /<ns-pos-product-entry-toolbar/ );
} );
