import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import test from 'node:test';
import { createRequire } from 'node:module';
import { transformSync } from 'esbuild';

const require = createRequire( import.meta.url );
const { BehaviorSubject } = require( 'rxjs' );
const read = ( path ) => readFileSync( new URL( '../../' + path, import.meta.url ), 'utf8' );
const zh = JSON.parse( read( 'lang/zh.json' ) );

const source = transformSync( read( 'resources/ts/libraries/pos-cart-tabs.ts' ), {
    loader: 'ts',
    format: 'cjs',
    target: 'es2022',
} ).code;

const createHost = ( overrides = {} ) => {
    const order = {
        discount_type: null,
        discount: 0,
        discount_percentage: 0,
        total: 0,
        products: [],
        payments: [],
        coupons: [],
        taxes: [],
        addresses: {},
        customer: undefined,
        customer_id: undefined,
        note: '',
        type: undefined,
        ...( overrides.order || {} ),
    };
    const host = {
        order: new BehaviorSubject( order ),
        products: new BehaviorSubject( overrides.products || [] ),
        selectedPaymentType: new BehaviorSubject( { identifier: 'cash-payment' } ),
        isSubmitting: false,
        processingAddQueue: false,
        defaultOrder: () => ( {
            discount_type: null, discount: 0, discount_percentage: 0, total: 0,
            products: [], payments: [], coupons: [], taxes: [], addresses: {},
            customer: undefined, customer_id: undefined, note: '', type: undefined,
        } ),
        defaultCartOrder: () => {
            const base = host.defaultOrder();
            const customer = overrides.defaultCustomer;

            if ( customer ) {
                base.customer = { ...customer };
                base.customer_id = customer.id;
                base.addresses.billing = { ...( customer.billing || {} ) };
            }

            if ( overrides.defaultType ) {
                base.type = overrides.defaultType;
            }

            return base;
        },
        refreshCart: () => {
            const current = host.order.getValue();
            current.products = host.products.getValue();
            host.order.next( current );
        },
    };
    host.order.next( host.defaultCartOrder() );
    return host;
};

const createManager = ( host = createHost(), options = {} ) => {
    const errors = [];
    const confirmations = [];
    const popups = options.popups ?? [];
    const sandbox = {
        module: { exports: {} },
        exports: {},
        require: ( id ) => {
            if ( id === 'rxjs' ) return { BehaviorSubject };
            if ( id === './popup' ) return {
                Popup: {
                    show: ( component, params ) => {
                        confirmations.push( params );
                        params.onAction?.( options.confirmAction !== undefined ? options.confirmAction : true );
                    },
                },
            };
            if ( id.includes( 'ns-pos-confirm-popup' ) ) return {};
            throw new Error( 'Unexpected require: ' + id );
        },
        document: { querySelectorAll: () => popups },
        nsSnackBar: { error: ( message ) => errors.push( message ) },
        __: ( key ) => zh[ key ] || key,
        console,
        Date,
        Math,
        Array,
        Number,
        String,
        Object,
        Promise,
    };
    sandbox.exports = sandbox.module.exports;
    vm.runInNewContext( source, sandbox );
    const { PosCartTabs } = sandbox.module.exports;
    return { manager: new PosCartTabs( host ), errors, confirmations, host };
};

const makeLine = ( id, quantity = 1 ) => {
    const original = () => ( { id, stock_management: 'enabled', type: 'materialized' } );
    const quantities = () => ( { id, quantity: 10, sale_price_edit: 5 } );
    return {
        product_id: id,
        name: `Product ${ id }`,
        quantity,
        unit_price: 5,
        total_price: 5 * quantity,
        $original: original,
        $quantities: quantities,
        product: { id, unit_quantities: [ { id, quantity: 10 } ] },
    };
};

test( 'starts with one empty tab and reserves built-in Chinese labels', () => {
    const { manager } = createManager();
    assert.equal( manager.tabs.length, 1 );
    assert.equal( manager.activeTabId, manager.tabs[ 0 ].id );
    assert.equal( manager.tabs[ 0 ].name, '订单 1' );
    assert.equal( manager.tabItemCount( manager.tabs[ 0 ] ), 0 );
    assert.equal( zh[ 'Close Cart Tab' ], '关闭购物车标签' );
    assert.equal( zh[ 'New Cart Tab' ], '新建购物车标签' );
    assert.equal( zh[ 'Maximum number of cart tabs reached.' ], '已达到购物车标签数量上限（9 个）。' );
} );

test( 'active tab count and total update live on product add, edit and delete', async () => {
    const { manager, host } = createManager();
    const tab = manager.activeTab;

    host.products.next( [ makeLine( 101, 2 ) ] );
    host.order.next( { ...host.order.getValue(), total: 12.5 } );
    assert.equal( manager.tabItemCount( tab ), 2 );
    assert.equal( manager.tabTotal( tab ), 12.5 );

    host.products.next( [ makeLine( 101, 1 ), makeLine( 202, 3 ) ] );
    host.order.next( { ...host.order.getValue(), total: 25 } );
    assert.equal( manager.tabKinds( tab ), 2 );
    assert.equal( manager.tabItemCount( tab ), 4 );
    assert.equal( manager.tabTotal( tab ), 25 );

    host.products.next( [ makeLine( 202, 1 ) ] );
    host.order.next( { ...host.order.getValue(), total: 5 } );
    assert.equal( manager.tabItemCount( tab ), 1 );
    assert.equal( manager.tabTotal( tab ), 5 );

    host.products.next( [] );
    host.order.next( { ...host.order.getValue(), total: 0 } );
    assert.equal( manager.tabItemCount( tab ), 0 );
    assert.equal( manager.tabTotal( tab ), 0 );

    const tab2 = await manager.createTab();
    host.products.next( [ makeLine( 303, 3 ) ] );
    host.order.next( { ...host.order.getValue(), total: 15 } );
    assert.equal( manager.tabItemCount( tab2 ), 3 );
    assert.equal( manager.tabTotal( tab2 ), 15 );
    assert.equal( manager.tabItemCount( tab ), 0 );
    assert.equal( manager.tabTotal( tab ), 0 );
} );

test( 'createTab and switchTo preserve customer, products, quantity, discount, coupons, note, type and payments', async () => {
    const { manager, host } = createManager();
    const tab1 = manager.activeTab;
    const lineA = makeLine( 101, 2 );

    host.products.next( [ lineA ] );
    host.order.next( {
        ...host.order.getValue(),
        customer: { id: 7, name: '客户A' },
        customer_id: 7,
        discount_type: 'flat',
        discount: 3,
        coupons: [ { name: 'COUPON1', value: 2 } ],
        note: '先挑货',
        type: { identifier: 'takeaway', label: '外带' },
        payments: [ { identifier: 'cash-payment', value: 10 } ],
        total: 7,
    } );
    await manager.switchTo( tab1.id ); // snapshot current state

    const tab2 = await manager.createTab();
    assert.equal( manager.tabs.length, 2 );
    assert.equal( manager.activeTabId, tab2.id );
    assert.equal( manager.tabItemCount( tab2 ), 0 );
    assert.equal( host.products.getValue().length, 0 );

    host.products.next( [ makeLine( 202, 3 ) ] );
    await manager.switchTo( tab2.id );

    assert.equal( await manager.switchTo( tab1.id ), true );
    assert.equal( host.products.getValue().length, 1 );
    assert.equal( host.products.getValue()[ 0 ].product_id, 101 );
    assert.equal( host.products.getValue()[ 0 ].quantity, 2 );
    assert.equal( host.products.getValue()[ 0 ].$original().id, 101 );
    assert.equal( host.products.getValue()[ 0 ].$quantities().quantity, 10 );
    const order = host.order.getValue();
    assert.equal( order.customer.name, '客户A' );
    assert.equal( order.discount, 3 );
    assert.equal( order.coupons[ 0 ].name, 'COUPON1' );
    assert.equal( order.note, '先挑货' );
    assert.equal( order.type.identifier, 'takeaway' );
    assert.equal( order.payments[ 0 ].value, 10 );
    assert.equal( host.selectedPaymentType.getValue(), null );

    assert.equal( await manager.switchTo( tab2.id ), true );
    assert.equal( host.products.getValue()[ 0 ].product_id, 202 );
    assert.equal( host.order.getValue().customer, undefined );
} );

test( 'resetCurrentTab clears only the active tab and keeps neighbours', async () => {
    const { manager, host } = createManager();
    const tab1 = manager.activeTab;
    host.products.next( [ makeLine( 101, 2 ) ] );
    await manager.switchTo( tab1.id );

    const tab2 = await manager.createTab();
    host.products.next( [ makeLine( 202, 5 ) ] );
    await manager.switchTo( tab2.id );

    await manager.resetCurrentTab();
    assert.equal( manager.tabs.length, 2 );
    assert.equal( manager.activeTabId, tab2.id );
    assert.equal( manager.tabItemCount( manager.activeTab ), 0 );
    assert.equal( manager.tabItemCount( tab1 ), 2 );

    await manager.switchTo( tab1.id );
    assert.equal( host.products.getValue()[ 0 ].product_id, 101 );
} );

test( 'resetCurrentTab(true) switches to next non-empty tab after checkout, or stays empty when none', async () => {
    const { manager, host } = createManager();
    const tab1 = manager.activeTab;
    host.products.next( [ makeLine( 101, 1 ) ] );
    await manager.switchTo( tab1.id );

    const tab2 = await manager.createTab();
    host.products.next( [ makeLine( 202, 4 ) ] );
    await manager.switchTo( tab2.id );

    await manager.switchTo( tab1.id );
    const target = await manager.resetCurrentTab( true );
    assert.equal( target.id, tab2.id );
    assert.equal( manager.activeTabId, tab2.id );
    assert.equal( manager.tabItemCount( tab1 ), 0 );
    assert.equal( manager.tabItemCount( tab2 ), 4 );
    assert.equal( host.products.getValue()[ 0 ].product_id, 202 );

    await manager.resetCurrentTab( true );
    assert.equal( manager.tabs.length, 2 );
    assert.equal( manager.activeTabId, tab2.id );
    assert.equal( manager.tabItemCount( manager.activeTab ), 0 );
} );

test( 'closeTab refuses the last tab and asks confirmation for non-empty tabs', async () => {
    const { manager, host, errors, confirmations } = createManager();
    assert.equal( await manager.closeTab( manager.activeTabId ), false );
    assert.equal( errors[ 0 ], zh[ 'The last cart tab cannot be closed.' ] );

    const tab1 = manager.activeTab;
    host.products.next( [ makeLine( 101 ) ] );
    await manager.switchTo( tab1.id );
    const tab2 = await manager.createTab();

    assert.equal( await manager.closeTab( tab1.id ), true );
    assert.equal( confirmations.length, 1 );
    assert.equal( confirmations[ 0 ].title, '关闭购物车标签' );
    assert.equal( manager.tabs.length, 1 );
    assert.equal( manager.activeTabId, tab2.id );
} );

test( 'closeTab does not warn after clearing a cart even when default customer is applied', async () => {
    const { manager, host, confirmations } = createManager();
    const tab1 = manager.activeTab;
    host.products.next( [ makeLine( 101, 2 ) ] );
    host.order.next( { ...host.order.getValue(), customer_id: 1, customer: { id: 1, name: 'Walk-in 客户' }, total: 10 } );
    await manager.switchTo( tab1.id );

    await manager.resetCurrentTab();
    host.order.next( { ...host.order.getValue(), customer_id: 1, customer: { id: 1, name: 'Walk-in 客户' }, total: 0 } );
    const tab2 = await manager.createTab();

    assert.equal( await manager.closeTab( tab1.id ), true );
    assert.equal( confirmations.length, 0 );
    assert.equal( manager.tabs.length, 1 );
    assert.equal( manager.activeTabId, tab2.id );
} );

test( 'closeCurrentAfterSubmit deletes settled tab and activates adjacent neighbour without confirmation', async () => {
    const { manager, host, confirmations, errors } = createManager();
    const tab1 = manager.activeTab;
    host.products.next( [ makeLine( 101, 2 ) ] );
    await manager.switchTo( tab1.id );
    const tab2 = await manager.createTab();
    host.products.next( [ makeLine( 202, 3 ) ] );
    await manager.switchTo( tab2.id );
    const tab3 = await manager.createTab();

    await manager.switchTo( tab1.id );
    const neighbor = await manager.closeCurrentAfterSubmit();
    assert.equal( neighbor.id, tab2.id );
    assert.equal( manager.tabs.length, 2 );
    assert.equal( manager.activeTabId, tab2.id );
    assert.equal( manager.tabItemCount( tab2 ), 3 );
    assert.equal( confirmations.length, 0 );
    assert.equal( errors.length, 0 );

    // Active last tab: activates previous neighbour
    await manager.switchTo( tab3.id );
    const prevNeighbor = await manager.closeCurrentAfterSubmit();
    assert.equal( prevNeighbor.id, tab2.id );
    assert.equal( manager.tabs.length, 1 );
    assert.equal( manager.activeTabId, tab2.id );
    assert.equal( await manager.closeCurrentAfterSubmit(), null );
    assert.equal( manager.tabs.length, 1 );
} );

test( 'tab names are not renumbered after deletion and new tab avoids duplicate names', async () => {
    const { manager } = createManager();
    const tab1 = manager.activeTab;
    const tab2 = await manager.createTab();
    const tab3 = await manager.createTab();
    assert.equal( tab3.name, '订单 3' );

    await manager.closeCurrentAfterSubmit();
    assert.equal( manager.tabs.map( t => t.name ).join( ',' ), '订单 1,订单 2' );
    assert.equal( manager.renameTab( tab2.id, '订单 4' ), true );
    const tab4 = await manager.createTab();
    assert.equal( tab4.name, '订单 5' );
    assert.equal( manager.tabs.length, 3 );
    assert.equal( manager.tabs[ 0 ].id, tab1.id );
} );

test( 'closeTab respects cancellation', async () => {
    const { manager, host } = createManager( createHost(), { confirmAction: false } );
    const tab1 = manager.activeTab;
    host.products.next( [ makeLine( 101 ) ] );
    await manager.switchTo( tab1.id );
    await manager.createTab();

    assert.equal( await manager.closeTab( tab1.id ), false );
    assert.equal( manager.tabs.length, 2 );
} );

test( 'caps tabs at 9 with snackbar warning', async () => {
    const { manager, errors } = createManager();
    for ( let i = 0; i < 8; i++ ) {
        assert.ok( await manager.createTab() );
    }
    assert.equal( manager.tabs.length, 9 );
    assert.equal( manager.canCreateTab, false );
    assert.equal( await manager.createTab(), null );
    assert.equal( errors[ 0 ], zh[ 'Maximum number of cart tabs reached.' ] );
    assert.equal( manager.tabs[ 8 ].name, '订单 9' );
} );

test( 'renameTab updates the name and displays customer name when present', async () => {
    const { manager, host } = createManager();
    const tab = manager.activeTab;
    assert.equal( manager.renameTab( tab.id, '客户A购物车' ), true );
    assert.equal( manager.tabDisplayName( manager.activeTab ), '客户A购物车' );

    host.order.next( { ...host.order.getValue(), customer: { id: 1, name: '张三' } } );
    assert.equal( manager.tabDisplayName( manager.activeTab ), '客户A购物车 · 张三' );
    assert.equal( manager.renameTab( tab.id, '  ' ), false );
} );

test( 'blocks switching while a popup, submit, add queue or payment is active', async () => {
    const { manager, host, errors } = createManager( createHost(), { popups: [ {} ] } );
    const first = manager.activeTabId;
    const second = await ( async () => {
        const created = await manager.createTab();
        return created;
    } )();
    assert.equal( second, null );
    assert.equal( errors.at( -1 ), zh[ 'Please close the popup or wait until submission completes before switching carts.' ] );

    manager.state.next( { tabs: manager.tabs, activeTabId: first } );
    host.isSubmitting = true;
    assert.equal( await manager.switchTo( manager.tabs[ 0 ].id ), false );
    host.isSubmitting = false;
    host.processingAddQueue = true;
    assert.equal( await manager.switchTo( manager.tabs[ 0 ].id ), false );
    host.processingAddQueue = false;
    manager.setPaying( true );
    assert.equal( await manager.switchTo( manager.tabs[ 0 ].id ), false );
} );

test( 'UI positions vertical tab rail left of cart, registers Alt+1..9 and uses Chinese keys', () => {
    const cart = read( 'resources/ts/pages/dashboard/pos/ns-pos-cart.vue' );
    const tabs = read( 'resources/ts/pages/dashboard/pos/ns-pos-cart-tabs.vue' );
    const init = read( 'resources/ts/pos-init.ts' );
    const voidButton = read( 'resources/ts/pages/dashboard/pos/cart-buttons/ns-pos-void-button.vue' );
    const resetButton = read( 'resources/ts/pages/dashboard/pos/header-buttons/ns-pos-reset-button.vue' );
    const paymentPopup = read( 'resources/ts/popups/ns-pos-payment-popup.vue' );

    assert.match( cart, /<div class="flex flex-auto overflow-hidden">\s*<ns-pos-cart-tabs><\/ns-pos-cart-tabs>/ );
    assert.match( tabs, /id="pos-cart-tabs"/ );
    assert.match( cart, /<div id="cart-toolbox"[\s\S]*?<\/div>\s*<div class="flex flex-auto overflow-hidden">\s*<ns-pos-cart-tabs>/ );
    assert.match( tabs, /w-14 h-full flex flex-col items-center gap-1\.5/ );
    assert.match( tabs, /pos-cart-tab-count[\s\S]*?\{\{ tabKinds\( tab \) \}\}-\{\{ tabItemCount\( tab \) \}\}/ );
    assert.match( tabs, /pos-cart-tab-amount[\s\S]*?\{\{ formatAmount\( tabTotal\( tab \) \) \}\}/ );
    assert.match( tabs, /return `\$\{ grouped \}\$\{ cleanFraction \? decimal \+ cleanFraction : '' \}元`;/ );
    assert.match( tabs, /writing-mode: vertical-rl/ );
    assert.match( tabs, /nsHotPress\s*\.create\( `ns_pos_cart_tab_\$\{ index \}` \)/ );
    assert.match( tabs, /\.whenNotVisible\( \[ '\.is-popup' \] \)/ );
    assert.match( tabs, /\.whenPressed\( `alt\+\$\{ index \}`/ );
    assert.match( init, /public cartTabs: PosCartTabs;/ );
    assert.match( init, /get isSubmitting\(\): boolean/ );
    assert.match( init, /async resetCurrentCart\(/ );
    assert.match( init, /this\.finalizeCartAfterSubmit\(\);/ );
    assert.match( init, /this\.cartTabs\?\.resetToSingleEmpty\(\);/ );
    assert.match( voidButton, /POS\.resetCurrentCart\(\)/ );
    assert.match( resetButton, /POS\.resetCurrentCart\(\)/ );
    assert.match( paymentPopup, /POS\.cartTabs\?\.setPaying\( true \);/ );
    assert.match( tabs, /const tab = POS\.cartTabs\.tabs\[ index - 1 \];/ );
} );

test( 'POS checkout, hold and void all finalize the settled tab instead of leaving an empty tab', () => {
    const init = read( 'resources/ts/pos-init.ts' );
    assert.match( init, /async finalizeCartAfterSubmit\(\)/ );
    assert.match( init, /const neighbor = await this\.cartTabs\?\.closeCurrentAfterSubmit\(\);/ );
    assert.match( init, /if \( ! neighbor \) \{\s*await this\.resetCurrentCart\(\);\s*\}/ );
    assert.equal( ( init.match( /this\.finalizeCartAfterSubmit\(\);/g ) || [] ).length, 3 );
    assert.doesNotMatch( init, /this\.resetCurrentCart\( true \);/ );
} );

test( 'UI startRename activates an inactive tab instead of opening rename input', () => {
    const source = read( 'resources/ts/pages/dashboard/pos/ns-pos-cart-tabs.vue' );
    const script = source.match( /<script[^>]*>([\s\S]*?)<\/script>/ )[ 1 ];
    const switched = [];
    const sandbox = {
        __: ( key ) => zh[ key ] || key,
        POS: {
            cartTabs: {
                switchTo: ( id ) => { switched.push( id ); return Promise.resolve( true ); },
                state: { subscribe: () => ( { unsubscribe: () => {} } ) },
            },
        },
        nsHotPress: { create: () => ( { whenNotVisible: () => ( { whenPressed: () => {} } ) } ), destroy: () => {} },
        console,
    };
    vm.runInNewContext(
        script.replace( /^\s*import .*?;\s*$/gm, '' ).replace( /declare const .*?;/g, '' ).replace( /export default\s*/, 'globalThis.__component = ' ),
        sandbox
    );
    const component = sandbox.__component;
    const ctx = { state: { activeTabId: 'tab-1' }, editingId: null, editName: '', ...component.methods };
    ctx.startRename( { id: 'tab-2', name: '订单 2' } );
    assert.deepEqual( switched, [ 'tab-2' ] );
    assert.equal( ctx.editingId, null );
    ctx.startRename( { id: 'tab-1', name: '订单 1' } );
    assert.equal( ctx.editingId, 'tab-1' );
    assert.equal( ctx.editName, '订单 1' );
} );

test( 'new tab starts with default customer and default order type without crossing from other tabs', async () => {
    const defaultCustomer = { id: 80, first_name: 'Walk-in', last_name: '客户', group: { id: 1 } };
    const defaultType = { identifier: 'takeaway', label: '自取', selected: true };
    const { manager, host } = createManager( createHost( { defaultCustomer, defaultType } ) );

    assert.equal( manager.tabs[ 0 ].snapshot.order.customer_id, 80 );
    assert.equal( manager.tabs[ 0 ].snapshot.order.type.identifier, 'takeaway' );
    assert.equal( host.order.getValue().customer_id, 80 );
    assert.equal( host.order.getValue().type.identifier, 'takeaway' );

    const tab1 = manager.activeTab;
    host.order.next( {
        ...host.order.getValue(),
        customer: { id: 7001, name: '客户A' },
        customer_id: 7001,
        type: { identifier: 'delivery', label: '配送' },
    } );
    await manager.switchTo( tab1.id );

    const tab2 = await manager.createTab();
    assert.equal( manager.tabs.length, 2 );
    assert.equal( tab2.snapshot.order.customer_id, 80 );
    assert.equal( tab2.snapshot.order.customer.first_name, 'Walk-in' );
    assert.equal( tab2.snapshot.order.type.identifier, 'takeaway' );
    assert.equal( host.order.getValue().customer_id, 80 );
    assert.equal( host.order.getValue().type.identifier, 'takeaway' );

    await manager.switchTo( tab1.id );
    assert.equal( host.order.getValue().customer_id, 7001 );
    assert.equal( host.order.getValue().customer.name, '客户A' );
    assert.equal( host.order.getValue().type.identifier, 'delivery' );

    await manager.switchTo( tab2.id );
    assert.equal( host.order.getValue().customer_id, 80 );
    assert.equal( host.order.getValue().type.identifier, 'takeaway' );
} );

test( 'resetCurrentTab reapplies default customer and order type to the active tab only', async () => {
    const defaultCustomer = { id: 80, first_name: 'Walk-in', last_name: '客户' };
    const defaultType = { identifier: 'takeaway', label: '自取', selected: true };
    const { manager, host } = createManager( createHost( { defaultCustomer, defaultType } ) );
    const tab1 = manager.activeTab;

    host.order.next( {
        ...host.order.getValue(),
        customer: { id: 7001, name: '客户A' },
        customer_id: 7001,
        type: { identifier: 'delivery', label: '配送' },
    } );
    await manager.switchTo( tab1.id );
    const tab2 = await manager.createTab();
    host.order.next( {
        ...host.order.getValue(),
        customer: { id: 7002, name: '客户B' },
        customer_id: 7002,
        type: { identifier: 'delivery', label: '配送' },
    } );
    await manager.switchTo( tab2.id );

    await manager.resetCurrentTab();
    assert.equal( host.order.getValue().customer_id, 80 );
    assert.equal( host.order.getValue().type.identifier, 'takeaway' );
    assert.equal( manager.tabs[ 1 ].snapshot.order.customer_id, 80 );
    assert.equal( manager.tabs[ 0 ].snapshot.order.customer_id, 7001 );
    assert.equal( manager.tabs[ 0 ].snapshot.order.type.identifier, 'delivery' );

    await manager.switchTo( tab1.id );
    assert.equal( host.order.getValue().customer_id, 7001 );
    assert.equal( host.order.getValue().type.identifier, 'delivery' );
} );

test( 'resetToSingleEmpty starts at Order 1 with default customer and type', () => {
    const defaultCustomer = { id: 80, first_name: 'Walk-in', last_name: '客户' };
    const defaultType = { identifier: 'takeaway', label: '自取', selected: true };
    const { manager } = createManager( createHost( { defaultCustomer, defaultType } ) );
    manager.createTab();
    manager.renameTab( manager.activeTabId, '结账A' );

    manager.resetToSingleEmpty();
    assert.equal( manager.tabs.length, 1 );
    assert.equal( manager.tabs[ 0 ].name, '订单 1' );
    assert.equal( manager.tabs[ 0 ].snapshot.order.customer_id, 80 );
    assert.equal( manager.tabs[ 0 ].snapshot.order.type.identifier, 'takeaway' );
} );

test( 'POS reuses shared default fill helper for boot queue, cart tabs and cart reset', () => {
    const init = read( 'resources/ts/pos-init.ts' );
    const tabs = read( 'resources/ts/libraries/pos-cart-tabs.ts' );
    assert.match( init, /async loadDefaultCustomer\( force = false \)/ );
    assert.match( init, /applyDefaultOrderValues\( order: any \): any/ );
    assert.match( init, /defaultCartOrder\(\): any \{\s*return this\.applyDefaultOrderValues\( this\.defaultOrder\(\) \);/ );
    assert.match( init, /this\.loadDefaultCustomer\( true \)/ );
    assert.match( init, /this\.order\.next\(this\.defaultCartOrder\(\)\);/ );
    assert.match( init, /await this\.processInitialQueue\(\);/ );
    assert.match( tabs, /defaultCartOrder\?\(\): any;/ );
    assert.match( tabs, /private freshOrder\(\): any/ );
    assert.equal( ( tabs.match( /this\.freshOrder\(\)/g ) || [] ).length, 2 );
} );
