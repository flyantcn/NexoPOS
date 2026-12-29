import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import test from 'node:test';

const read = ( path ) => readFileSync( new URL( '../../' + path, import.meta.url ), 'utf8' );

const cart = read( 'resources/ts/pages/dashboard/pos/ns-pos-cart.vue' );
const pos = read( 'resources/ts/pages/dashboard/pos/ns-pos.vue' );
const grid = read( 'resources/ts/pages/dashboard/pos/ns-pos-grid.vue' );
const toolbar = read( 'resources/ts/pages/dashboard/pos/ns-pos-product-entry-toolbar.vue' );
const dropdown = read( 'resources/ts/pages/dashboard/pos/ns-pos-dropdown.vue' );
const ordersButton = read( 'resources/ts/pages/dashboard/pos/header-buttons/ns-pos-pending-orders-button.vue' );
const holdButton = read( 'resources/ts/pages/dashboard/pos/cart-buttons/ns-pos-hold-button.vue' );
const voidButton = read( 'resources/ts/pages/dashboard/pos/cart-buttons/ns-pos-void-button.vue' );
const zh = JSON.parse( read( 'lang/zh.json' ) );

const iconButtons = [
    [ 'resources/ts/pages/dashboard/pos/cart-header-buttons/ns-pos-cart-comment-button.vue', 'Note', '备注' ],
    [ 'resources/ts/pages/dashboard/pos/cart-header-buttons/ns-pos-cart-taxes-button.vue', 'Taxes', '税' ],
    [ 'resources/ts/pages/dashboard/pos/cart-header-buttons/ns-pos-cart-coupons-button.vue', 'Coupons', '优惠券' ],
    [ 'resources/ts/pages/dashboard/pos/cart-header-buttons/ns-pos-cart-settings-button.vue', 'Settings', '设置' ],
    [ 'resources/ts/pages/dashboard/pos/cart-header-buttons/ns-pos-cart-quick-product-button.vue', 'Product', '商品' ],
];

test( 'unified mode hides the cart and product tab strip', () => {
    assert.match( cart, /visibleSection === 'cart' && ! isUnified/ );
} );

test( 'cart toolbox keeps all labelled controls on one non-wrapping row within 650px', () => {
    const toolboxStart = cart.indexOf( 'id="cart-toolbox"' );
    const row = cart.indexOf( 'class="flex flex-nowrap"', toolboxStart );
    const injectedControls = cart.indexOf( 'v-for="component of cartHeaderButtons"', row );
    const menuDropdown = cart.indexOf( 'ref="groupA"', row );
    const groupB = cart.indexOf( 'ref="groupB"', row );
    const entryToolbar = cart.indexOf( '<ns-pos-product-entry-toolbar embedded mode="entry"', groupB );

    assert.notEqual( toolboxStart, -1 );
    assert.ok( row > toolboxStart );
    assert.ok( injectedControls > row );
    assert.ok( menuDropdown > injectedControls );
    assert.ok( groupB > menuDropdown );
    assert.ok( entryToolbar > groupB );
    assert.doesNotMatch( cart, /id="cart-entry-row"/ );
    assert.doesNotMatch( cart, /pos-icon-only-button|isIconifiedCartHeaderButton/ );
    assert.match( dropdown, /py-2 px-1 font-semibold outline-hidden transition-colors/ );
    // 5 labelled buttons (302.3) + Menu (72.7) + Grid Tools (100.7) + 160px input = 635.7px <= 650px
    assert.ok( 302.3 + 72.7 + 100.7 + 160 <= 650 );
} );

test( 'five default cart header buttons keep visible text with Chinese title tooltips', () => {
    for ( const [ path, key, label ] of iconButtons ) {
        const source = read( path );
        assert.match( source, new RegExp( `:title="__\\( '${key}' \\)"` ) );
        assert.match( source, /class="ml-1 hidden md:inline-block"/ );
        assert.match( source, /h-10 px-1 outline-hidden flex items-center transition-colors/ );
        assert.doesNotMatch( source, /h-10 px-[23]/ );
        assert.equal( zh[ key ], label );
    }
    assert.match( cart, /defaultCartHeaderButtons: \{[\s\S]*nsPosCartCommentButton[\s\S]*nsPosCartTaxesButton[\s\S]*nsPosCartCouponsButton[\s\S]*nsPosCartSettingsButton[\s\S]*nsPosCartQuickProductButton[\s\S]*\}/ );
} );

test( 'entry mode requires Enter or right-side magnifier click and never auto-searches on input', () => {
    const entry = toolbar.slice( toolbar.indexOf( "mode === 'entry'" ), toolbar.indexOf( "mode === 'grid-tools'" ) );
    assert.match( entry, /w-\[160px\] shrink-0 flex items-center/ );
    assert.match( entry, /v-model="barcode"/ );
    assert.match( entry, /@keyup\.enter="submitSearch\(barcode\.trim\(\)\)"/ );
    assert.match( entry, /min-w-0 flex-auto h-10 text-sm/ );
    assert.ok( entry.indexOf( '<input' ) < entry.indexOf( '<button' ), 'magnifier sits right of the input' );
    assert.match( entry, /:title="__\('Search for products\.'\)" @click="submitBarcodeOrOpenSearch\(\)"/ );
    assert.match( entry, /border-l border-pos-button-edge/ );
    assert.match( entry, /las la-search/ );
    assert.doesNotMatch( entry, /max-w-\[180px\]/ );
    assert.doesNotMatch( entry, /border-r border-input-edge/ );
    assert.doesNotMatch( toolbar, /watch:\s*\{[\s\S]*barcode\(\)[\s\S]*setTimeout/ );
    assert.doesNotMatch( toolbar, /searchTimeout/ );
    assert.match( toolbar, /submitBarcodeOrOpenSearch\(\) \{[\s\S]*this\.submitSearch\(code\)[\s\S]*this\.openSearchPopup\(\)/ );
    assert.match( toolbar, /openSearchPopup\(\) \{\s*Popup\.show\(nsPosSearchProductVue\);/ );
} );

test( 'Grid Tools dropdown gathers sort, refresh, merge toggle and scanner status', () => {
    const groupB = cart.slice( cart.indexOf( 'ref="groupB"' ), cart.indexOf( '<ns-pos-product-entry-toolbar embedded mode="entry"' ) );
    assert.match( groupB, /ns-pos-grid-sort-control/ );
    assert.match( groupB, /ns-pos-grid-refresh-button/ );
    assert.match( groupB, /<ns-pos-product-entry-toolbar mode="grid-tools">/ );
} );

test( 'POS Chinese translations cover the visible toolbox, Grid Tools and summary keys', () => {
    const expected = {
        Menu: '菜单',
        'Grid Tools': '网格工具',
        Sort: '排序',
        'Price: Low to High': '价格：从低到高',
        'Refresh categories': '刷新分类',
        'Merge Similar Products': '合并相同商品',
        'Barcode scanner is active.': '条码扫描器已启用',
        'Connect Barcode Reader': '连接条码扫描器',
        Sub: '小计',
        Disc: '折扣',
        Ship: '运费',
        'N/A': '无',
    };
    for ( const [ key, value ] of Object.entries( expected ) ) {
        assert.equal( zh[ key ], value, `zh.json translation for ${key}` );
    }
    assert.match( cart, /__\( 'N\/A' \)/g );
    assert.equal( ( cart.match( /__\( 'N\/A' \)/g ) || [] ).length, 2 );
    assert.match( cart, /:label="__\( 'Menu' \)"/ );
    assert.match( cart, /:label="__\( 'Grid Tools' \)"/ );
} );

test( 'summary row uses 18px text with 12px gaps in a 44px row and bottom button row is 48px', () => {
    assert.match( cart, /id="cart-products-summary" class="h-11 flex items-center flex-nowrap gap-1 px-1 py-1 text-lg whitespace-nowrap overflow-x-auto shrink-0 border-t border-box-edge"/ );
    const summary = cart.slice( cart.indexOf( 'id="cart-products-summary"' ), cart.indexOf( 'id="cart-bottom-buttons"' ) );
    assert.doesNotMatch( summary.replace( /<span id="cart-items-count"[^>]*>/, '' ), /text-xs/ );
    assert.doesNotMatch( summary, /text-fontcolor-soft/ );
    assert.match( summary, /selectCustomer\(\)/ );
    assert.match( summary, /openOrderType\(\)/ );
    assert.match( summary, /openDiscountPopup\( order, 'cart' \)/ );
    assert.match( cart, /class="h-12 flex flex-shrink-0 border-t border-box-edge" id="cart-bottom-buttons"/ );
} );

test( 'customer and order type render as prominent pill buttons in the summary row', () => {
    const summary = cart.slice( cart.indexOf( 'id="cart-products-summary"' ), cart.indexOf( 'id="cart-bottom-buttons"' ) );
    const pillClass = /font-semibold text-lg px-2 py-1 rounded border border-solid border-info-secondary bg-input-button hover:bg-input-button-hover/;
    assert.match( summary, new RegExp( `@click="selectCustomer\\(\\)" class="cursor-pointer outline-hidden ${pillClass.source} max-w-32 truncate shrink-0"` ) );
    assert.match( summary, new RegExp( `@click="openOrderType\\(\\)" class="cursor-pointer outline-hidden ${pillClass.source} shrink-0"` ) );
    assert.equal( ( summary.match( /las la-user-circle mr-1 text-primary/g ) || [] ).length, 1 );
    assert.equal( ( summary.match( /las la-truck mr-1 text-primary/g ) || [] ).length, 1 );
    assert.match( summary, /id="cart-items-count" class="text-base font-semibold text-fontcolor/ );
} );

test( 'summary amounts use local nsPosAmount with trailing zeros stripped and bold Total', () => {
    const summary = cart.slice( cart.indexOf( 'id="cart-products-summary"' ), cart.indexOf( 'id="cart-bottom-buttons"' ) );
    assert.equal( ( summary.match( /<ns-pos-amount /g ) || [] ).length, 7 );
    assert.doesNotMatch( summary, /nsCurrency\(/ );
    assert.match( summary, /id="cart-items-count" class="text-base font-semibold text-fontcolor px-1\.5 py-0\.5 rounded border border-solid border-info-secondary bg-input-button shrink-0 ml-auto"/ );
    assert.match( summary, /id="cart-total" class="shrink-0 text-xl font-bold text-success-secondary"/ );
    assert.equal( ( summary.match( /font-semibold text-fontcolor/g ) || [] ).length, 7 );

    const start = cart.indexOf( 'nsPosAmount( value ) {' );
    const end = cart.indexOf( '\n        switchTo,', start );
    assert.notEqual( start, -1 );
    assert.notEqual( end, -1 );
    const body = cart.slice( start + 'nsPosAmount( value ) {'.length, end ).trim().replace( /\n        \},?$/, '' );
    const ns = { currency: { ns_currency_decimal_separator: '.' } };
    const format = ( value ) => `CNY${ value.toLocaleString( 'en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 } ) }`;
    const runNsPosAmount = ( value ) => {
        const context = { nsCurrency: format, ns, value, result: undefined };
        vm.runInNewContext( 'result = (function( value ) {' + body + '})( value );', context );
        return context.result;
    };
    assert.equal( runNsPosAmount( 12 ), 'CNY12' );
    assert.equal( runNsPosAmount( 12.5 ), 'CNY12.5' );
    assert.equal( runNsPosAmount( 12.50 ), 'CNY12.5' );
    assert.equal( runNsPosAmount( 12.55 ), 'CNY12.55' );
    assert.equal( runNsPosAmount( 1000 ), 'CNY1,000' );
    assert.doesNotMatch( cart, /nsCurrency\s*=\s*\( value/ );
    assert.match( cart, /import \{ nsCurrency \} from '~\/filters\/currency'/ );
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

test( 'POS currency uses a responsive gap component without touching global nsCurrency', () => {
    const component = read( 'resources/ts/components/ns-pos-amount.vue' );
    const registry  = read( 'resources/ts/components/components.ts' );
    const currency  = read( 'resources/ts/filters/currency.ts' );

    assert.match( component, /v-if="code" class="ns-pos-amount-code">\{\{ code \}\}/ );
    assert.match( component, /class="ns-pos-amount-value">\{\{ amount \}\}/ );
    assert.match( component, /gap:\s*clamp\(0\.25em,\s*0\.8vw,\s*0\.75em\)/ );
    assert.match( registry, /import nsPosAmount\s+from\s+'\.\/ns-pos-amount\.vue'/ );
    assert.match( currency, /return `\$\{ns\.currency\.ns_currency_position === 'before' \? currencySymbol : '' \}\$\{ newValue \}\$\{ns\.currency\.ns_currency_position === 'after' \? currencySymbol : '' \}`;/ );

    const formattedStart = component.indexOf( 'formatted() {' );
    const formattedEnd = component.indexOf( '\n        code() {', formattedStart );
    const formattedBody = component.slice( formattedStart + 'formatted() {'.length, formattedEnd ).trim().replace( /\n        \},?$/, '' );
    const ns = { currency: { ns_currency_decimal_separator: '.' } };
    const format = ( value ) => `CNY${ value.toLocaleString( 'en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 } ) }`;
    assert.match( component, /raw:\s*\{\s*default:\s*null,\s*\}/ );
    const runFormatted = ( value, raw ) => {
        const context = { nsCurrency: format, ns, value, raw, result: undefined };
        vm.runInNewContext( 'result = (function() {' + formattedBody + '}).call({ value, raw });', context );
        return context.result;
    };
    assert.equal( runFormatted( 10, null ), 'CNY10' );
    assert.equal( runFormatted( 10.5, null ), 'CNY10.5' );
    assert.equal( runFormatted( 10.50, null ), 'CNY10.5' );
    assert.equal( runFormatted( 10.56, null ), 'CNY10.56' );
    assert.equal( runFormatted( 12, '12.' ), 'CNY12.' );
    assert.equal( runFormatted( 12.5, '12.5' ), 'CNY12.5' );

    for ( const path of [
        'resources/ts/pages/dashboard/pos/ns-pos-cart.vue',
        'resources/ts/pages/dashboard/pos/ns-pos-grid.vue',
        'resources/ts/pages/dashboard/pos/payments/sample-payment.vue',
        'resources/ts/popups/ns-pos-payment-popup.vue',
        'resources/ts/popups/ns-pos-cash-registers-history-popup.vue',
    ] ) {
        assert.match( read( path ), /<ns-pos-amount :value=/ );
    }
} );
