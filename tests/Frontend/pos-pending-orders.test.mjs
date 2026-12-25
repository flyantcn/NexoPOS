import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import test from 'node:test';

const readSource = ( relative ) => readFileSync( new URL( relative, import.meta.url ), 'utf8' );

const popupSource = readSource( '../../resources/ts/popups/ns-pos-pending-orders-popup.vue' );
const listSource = readSource( '../../resources/ts/popups/ns-pos-pending-orders.vue' );
const httpClientSource = readSource( '../../resources/ts/libraries/http-client.ts' );
const serviceSource = readSource( '../../app/Services/OrdersService.php' );
const controllerSource = readSource( '../../app/Http/Controllers/Dashboard/OrdersController.php' );
const routesSource = readSource( '../../routes/api/orders.php' );

function loadOptions( source, sandboxExtra = {} ) {
    const script = source.match( /<script[^>]*>([\s\S]*?)<\/script>/ )[ 1 ];
    const sandbox = {
        __: ( value ) => value,
        nsCurrency: ( value ) => String( value ),
        nsSnackBar: { error: () => {}, success: () => {}, info: () => {} },
        Popup: { show: () => {} },
        nsPosConfirmPopupVue: { name: 'ns-pos-confirm-popup' },
        nsPosPendingOrders: { name: 'ns-pos-pending-orders' },
        popupResolver: () => {},
        popupCloser: () => {},
        popup: { close: () => {} },
        POS: {
            products: { getValue: () => [] },
            loadOrder: () => {},
            print: { process: () => {} },
        },
        nsHttpClient: {
            get: () => ( { subscribe: () => {} } ),
            post: () => ( { subscribe: () => {} } ),
            patch: () => ( { subscribe: () => {} } ),
        },
        nsHooks: {
            applyFilters: ( _name, value ) => value,
            doAction: () => {},
        },
        console,
        Promise,
        ...sandboxExtra,
    };
    const code = script
        .replace( /^\s*import .*?;\s*$/gm, '' )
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

test( 'list exposes rename, note and selection while removing products popup button', () => {
    assert.match( listSource, /@click="startEdit\( order, 'title' \)"/ );
    assert.match( listSource, /@click="startEdit\( order, 'note' \)"/ );
    assert.match( listSource, /@click="selectOrder\( order \)"/ );
    assert.match( listSource, /v-else-if="order\.note" class="text-xs text-font truncate"/ );
    assert.doesNotMatch( listSource, /@click="previewOrder\( order \)"/ );
    assert.match( listSource, /await this\.saveDetail\( order, field, this\.editValue \)/ );
} );

test( 'list starts inline editing and emits selection', () => {
    const { component } = loadOptions( listSource );
    const order = { id: 7, title: 'Table 7', note: 'No onions' };
    const instance = createInstance( component, {
        saveDetail: async () => true,
    } );

    instance.startEdit( order, 'title' );
    assert.equal( instance.editingId, 7 );
    assert.equal( instance.editingField, 'title' );
    assert.equal( instance.editValue, 'Table 7' );

    instance.selectOrder( order );
    assert.equal( instance.emitted[ 0 ].event, 'selectOrder' );
    assert.equal( instance.emitted[ 0 ].args[ 0 ].id, 7 );
} );

test( 'popup renders a split list and detail layout with three tabs', () => {
    assert.match( popupSource, /w-\[95vw\] md:w-\[85vw\] lg:w-\[70vw\] h-\[80vh\]/ );
    assert.match( popupSource, /<div class="w-1\/2 flex flex-col overflow-hidden border-r">/ );
    assert.match( popupSource, /<div class="w-1\/2 flex flex-col overflow-hidden ns-box-body">/ );
    assert.match( popupSource, /Select an order to view its details\./ );
    assert.equal( ( popupSource.match( /ns-tabs-item identifier=/g ) || [] ).length, 4 );
    assert.match( popupSource, /identifier="ns\.orders" :label="__\( 'History Orders' \)"/ );
    assert.match( popupSource, /:readonly="true"/ );
    assert.match( popupSource, /id="history-order-payments" v-if="isHistoryTab"/ );
    assert.match( popupSource, /id="pending-order-totals"/ );
} );

test( 'history orders tab uses paid CRUD filter with 30-day default and read-only detail actions', () => {
    assert.match( popupSource, /isHistoryTab\(\) \{\s*return this\.active === 'ns\.orders';/ );
    assert.match( popupSource, /canRefund\(\)[\s\S]*?POS\.userCan\( 'nexopos\.refund\.orders' \)/ );
    assert.match( popupSource, /v-if="isHistoryTab && canRefund" type="info" @click="openRefundPopup\( selectedOrder \)"/ );
    assert.match( popupSource, /<ns-button v-if="! isHistoryTab" type="success" @click="proceedOpenOrder\( selectedOrder \)"/ );
    assert.match( listSource, /v-if="! readonly"/ );
    assert.match( listSource, /if \( this\.readonly \|\| this\.savingDetail \)/ );
    assert.match( popupSource, /historyRange: 30/ );

    const calls = [];
    const { component } = loadOptions( popupSource, {
        POS: {
            printOrderReceipt: ( order ) => calls.push( [ 'receipt', order.id ] ),
            print: { process: ( id ) => calls.push( [ 'process', id ] ) },
            userCan: () => true,
        },
    } );
    const instance = createInstance( component, { active: 'ns.orders', historyRange: 30 } );
    assert.equal( instance.canRefund, true );
    assert.equal( instance.extractOrders( { data: [ { id: 1 }, { id: 2 } ] } ).length, 2 );
    assert.equal( instance.extractOrders( [ { id: 3 } ] ).length, 1 );
    const url = instance.buildListUrl( 'ns.orders' );
    assert.match( url, /^\/api\/crud\/ns\.orders\?/ );
    assert.match( decodeURIComponent( url ), /per_page=100/ );
    assert.match( decodeURIComponent( url ), /"payment_status":"paid"/ );
    assert.match( decodeURIComponent( url ), /"nexopos_orders\.created_at"/ );

    const allUrl = ( () => {
        instance.historyRange = 0;
        return decodeURIComponent( instance.buildListUrl( 'ns.orders' ) );
    } )();
    assert.match( allUrl, /"payment_status":"paid"/ );
    assert.doesNotMatch( allUrl, /nexopos_orders\.created_at/ );

    instance.printOrder( { id: 7, payment_status: 'paid' } );
    assert.deepEqual( calls[ 0 ], [ 'receipt', 7 ] );

    instance.active = 'ns.hold-orders';
    instance.printOrder( { id: 8, payment_status: 'hold' } );
    assert.deepEqual( calls[ 1 ], [ 'process', 8 ] );
} );

test( 'discount editor and add product are limited to On Hold tab', () => {
    assert.match( popupSource, /isHoldTab\(\) \{\s*return this\.active === 'ns\.hold-orders';/ );
    assert.match( popupSource, /id="pending-order-discount" v-if="isHoldTab"/ );
    assert.match( popupSource, /id="pending-order-add-product" v-if="isHoldTab"/ );
    assert.match( popupSource, /@click="saveDiscount\(\)"/ );
    assert.match( popupSource, /@click="addSelectedProduct\(\)"/ );
} );

test( 'popup uses safe PATCH endpoints and loads details on selection', () => {
    assert.match( popupSource, /nsHttpClient\.patch\( `\/api\/orders\/\$\{order\.id\}`, \{ \[ field \]: value \} \)/ );
    assert.match( popupSource, /nsHttpClient\.patch\( `\/api\/orders\/\$\{this\.selectedOrder\.id\}\/discount`, payload \)/ );
    assert.match( popupSource, /nsHttpClient\.post\( `\/api\/orders\/\$\{this\.selectedOrder\.id\}\/products`/ );
    assert.match( popupSource, /nsHttpClient\.get\( `\/api\/orders\/\$\{orderId\}\/pos` \)/ );
    assert.match( popupSource, /this\.selectedOrder\s*=\s*\{ \.\.\.this\.selectedOrder, \.\.\.order \};/ );
    assert.doesNotMatch( popupSource, /nsHttpClient\.put\(/ );
    assert.match( httpClientSource, /patch\( url, data , config = \{\} \) \{\s*return this\._request\( 'patch', url, data, config \);/ );
} );

test( 'popup rejects invalid discount before calling server', () => {
    const messages = [];
    const sandboxExtra = {
        nsSnackBar: { error: ( message ) => messages.push( message ), success: () => {}, info: () => {} },
    };
    const { component } = loadOptions( popupSource, sandboxExtra );
    const instance = createInstance( component, {
        selectedOrder: { id: 3, discount_type: 'flat', discount: 5, discount_percentage: 0, products: [], total: 20, tendered: 0, subtotal: 20 },
    } );

    instance.discountType = 'percentage';
    instance.discountValue = 150;
    instance.saveDiscount();
    assert.ok( messages.length > 0 );
    assert.equal( instance.savingDiscount, false );
} );

test( 'backend safe partial update methods and routes are wired', () => {
    assert.match( serviceSource, /public function updateOrderDetails\( Order \$order, array \$fields \): array/ );
    assert.match( serviceSource, /public function updateOrderDiscount\( Order \$order, array \$fields \): array/ );
    assert.match( serviceSource, /public function addOrderProduct\( Order \$order, array \$products \): array/ );
    assert.match( serviceSource, /return \$this->__buildOrderProduct\( \$product, \$productUnitQuantity, \$productModel, \$order->toArray\(\) \);/ );
    assert.match( controllerSource, /return \$this->ordersService->updateOrderDetails\( \$id, \$request->all\(\) \);/ );
    assert.match( controllerSource, /return \$this->ordersService->updateOrderDiscount\( \$id, \$request->all\(\) \);/ );
    assert.match( routesSource, /Route::patch\( 'orders\/\{id\}', \[ OrdersController::class, 'updateOrderDetails' \] \)->middleware\( NsRestrictMiddleware::arguments\( 'nexopos\.update\.orders' \) \);/ );
    assert.match( routesSource, /Route::patch\( 'orders\/\{id\}\/discount', \[ OrdersController::class, 'updateOrderDiscount' \] \)->middleware\( NsRestrictMiddleware::arguments\( 'nexopos\.update\.orders' \) \);/ );
} );
