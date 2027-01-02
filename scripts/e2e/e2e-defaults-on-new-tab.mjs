import { config, launch, shot } from './lib/common.mjs';

const base = config.baseUrl;
const assert = ( cond, msg ) => {
    if ( ! cond ) throw new Error( 'ASSERT FAILED: ' + msg );
    console.log( 'PASS:', msg );
};

const browser = await launch();
const page = await browser.newPage( { viewport: { width: 1366, height: 768 } } );
page.setDefaultTimeout( 90000 );

await page.route( '**/api/orders', async route => {
    if ( route.request().method() === 'POST' ) {
        await route.fulfill( {
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify( { status: 'success', message: 'E2E stub order', data: { order: { id: 999999 } } } ),
        } );
        return;
    }
    await route.continue();
} );

const state = () => page.evaluate( () => ( {
    defaultCustomerOption: POS.options.getValue().ns_customers_default,
    live: {
        customer_id: POS.order.getValue().customer_id,
        customer: POS.order.getValue().customer?.first_name + ' ' + POS.order.getValue().customer?.last_name,
        type: POS.order.getValue().type?.label,
        identifier: POS.order.getValue().type?.identifier,
    },
    tabs: POS.cartTabs.tabs.map( t => ( {
        name: t.name,
        customer_id: t.snapshot.order.customer_id,
        customer: t.snapshot.order.customer?.first_name + ' ' + t.snapshot.order.customer?.last_name,
        type: t.snapshot.order.type?.label,
        count: POS.cartTabs.tabItemCount( t ),
    } ) ),
    active: POS.cartTabs.activeTabId,
    uiCustomer: document.querySelector( '#pos-cart-tabs' )?.textContent,
} ) );

const clearPopups = () => page.evaluate( () => {
    document.querySelectorAll( '.is-popup' ).forEach( el => el.remove() );
    nsState.setState( { popups: [] } );
} );

const addProduct = async ( keyword ) => page.evaluate( async ( keyword ) => {
    const data = await new Promise( ( resolve, reject ) => nsHttpClient.post( '/api/products/search', { search: keyword } )
        .subscribe( { next: resolve, error: reject } ) );
    const product = Array.isArray( data ) ? data[ 0 ] : data?.data?.[ 0 ];
    return POS.addToCart( product, true );
}, keyword );

const autoConfirm = () => page.evaluate( () => {
    window.__originalPopupShow = Popup.show;
    Popup.show = ( component, options ) => {
        if ( options && typeof options.onAction === 'function' ) {
            options.onAction( true );
        }
    };
} );
const restoreConfirm = () => page.evaluate( () => {
    if ( window.__originalPopupShow ) Popup.show = window.__originalPopupShow;
} );

try {
    await page.goto( base + '/sign-in', { waitUntil: 'domcontentloaded' } );
    await page.fill( '#username', config.user );
    await page.fill( '#password', config.pass );
    await page.click( 'button:has-text("登录")' );
    await page.waitForURL( '**/dashboard**', { waitUntil: 'domcontentloaded' } );
    await page.goto( base + '/dashboard/pos', { waitUntil: 'domcontentloaded' } );
    await page.waitForFunction( () => typeof POS !== 'undefined' && POS.cartTabs && document.querySelector( '#pos-cart-tabs' ), null, { timeout: 120000 } );
    await page.waitForFunction( () => {
        const o = POS.order.getValue();
        return o.customer && o.customer_id && o.type;
    }, null, { timeout: 60000 } );
    await clearPopups();

    let s = await state();
    console.log( 'BOOT:', JSON.stringify( s ) );
    assert( s.live.customer_id === s.defaultCustomerOption && s.live.type === '自取', 'boot order has default customer and default order type' );
    assert( s.tabs.length === 1 && s.tabs[ 0 ].name === '订单 1', 'boot starts with single Order 1 tab' );
    assert( s.tabs[ 0 ].customer_id === s.defaultCustomerOption && s.tabs[ 0 ].type === '自取', 'first tab snapshot has defaults' );

    console.log( '=== SCENARIO 1: new tab auto-selects defaults ===' );
    await page.click( '#pos-cart-tab-add' );
    await page.waitForTimeout( 500 );
    s = await state();
    console.log( 'AFTER NEW TAB:', JSON.stringify( s ) );
    assert( s.tabs.length === 2 && s.tabs[ 1 ].name === '订单 2', 'new tab 订单 2 created' );
    assert( s.tabs[ 1 ].customer_id === s.defaultCustomerOption && s.tabs[ 1 ].customer.includes( 'Walk-in' ), 'new tab snapshot has default customer' );
    assert( s.tabs[ 1 ].type === '自取', 'new tab snapshot has default order type' );
    assert( s.live.customer_id === s.defaultCustomerOption && s.live.type === '自取', 'live order shows default customer and type' );
    await shot( page, '263-new-tab-defaults.png' );

    console.log( '=== SCENARIO 2: tab isolation and restore ===' );
    await page.evaluate( () => {
        const order = POS.order.getValue();
        order.register_id = 1;
        order.customer = { id: 7001, first_name: '测试', last_name: '客户A', name: '客户A', group: { minimal_credit_payment: 0 } };
        order.customer_id = 7001;
        order.type = { identifier: 'delivery', label: '配送', selected: true };
        POS.order.next( order );
    } );
    await page.waitForTimeout( 300 );
    await page.click( '#pos-cart-tab-add' );
    await page.waitForTimeout( 500 );
    s = await state();
    console.log( 'AFTER TAB 3:', JSON.stringify( s ) );
    assert( s.tabs.length === 3, 'three tabs created' );
    assert( s.tabs[ 1 ].customer_id === 7001 && s.tabs[ 1 ].type === '配送', 'tab 2 keeps custom customer/delivery' );
    assert( s.tabs[ 2 ].customer_id === s.defaultCustomerOption && s.tabs[ 2 ].type === '自取', 'tab 3 has defaults, not tab 2 customer/type' );
    assert( s.live.customer_id === s.defaultCustomerOption && s.live.type === '自取', 'live order matches tab 3 defaults' );

    await page.click( '#pos-cart-tab-2' );
    await page.waitForTimeout( 400 );
    s = await state();
    assert( s.live.customer_id === 7001 && s.live.type === '配送', 'switching back restores tab 2 custom customer/delivery' );
    await page.click( '#pos-cart-tab-3' );
    await page.waitForTimeout( 400 );
    s = await state();
    assert( s.live.customer_id === s.defaultCustomerOption && s.live.type === '自取', 'switching to tab 3 restores defaults' );
    await shot( page, '264-tab-isolation-defaults.png' );

    console.log( '=== SCENARIO 3: checkout transitions and single-tab reset ===' );
    await addProduct( '好趣味' );
    const checkoutResult1 = await page.evaluate( () => {
        const order = POS.order.getValue();
        order.register_id = 1;
        order.payments = [ { identifier: 'cash-payment', label: '现金', value: Math.max( 100, order.total || 100 ), readonly: false, selected: true } ];
        POS.order.next( order );
        return POS.submitOrder( order ).then( r => 'OK:' + JSON.stringify( r ), e => 'REJECT:' + JSON.stringify( e ) );
    } );
    await page.waitForTimeout( 1200 );
    console.log( 'CHECKOUT RESULT 1:', checkoutResult1 );
    await clearPopups();
    s = await state();
    console.log( 'AFTER CHECKOUT TAB 3:', JSON.stringify( s ) );
    assert( s.tabs.length === 2, 'checkout deleted active tab 3, 2 tabs remain' );
    assert( s.live.customer_id === 7001 && s.live.type === '配送', 'active neighbor keeps its own snapshot (no default override)' );

    await addProduct( '白象' );
    await page.evaluate( () => {
        const order = POS.order.getValue();
        order.register_id = 1;
        order.payments = [ { identifier: 'cash-payment', label: '现金', value: Math.max( 100, order.total || 100 ), readonly: false, selected: true } ];
        POS.order.next( order );
        return POS.submitOrder( order ).catch( e => 'REJECT:' + JSON.stringify( e ) );
    } );
    await page.waitForTimeout( 900 );
    await clearPopups();
    s = await state();
    console.log( 'AFTER CHECKOUT TAB 2:', JSON.stringify( s ) );
    assert( s.tabs.length === 1 && s.tabs[ 0 ].name === '订单 1', 'checkout deleted tab 2, only default tab 1 remains' );
    assert( s.live.customer_id === s.defaultCustomerOption && s.live.type === '自取', 'active tab 1 has defaults' );

    await addProduct( '好趣味' );
    const checkoutResult3 = await page.evaluate( () => {
        const order = POS.order.getValue();
        order.register_id = 1;
        order.customer = { id: 7001, first_name: '测试', last_name: '客户A', name: '客户A', group: { minimal_credit_payment: 0 } };
        order.customer_id = 7001;
        order.type = { identifier: 'delivery', label: '配送' };
        order.payments = [ { identifier: 'cash-payment', label: '现金', value: Math.max( 100, order.total || 100 ), readonly: false, selected: true } ];
        POS.order.next( order );
        return POS.submitOrder( order ).then( r => 'OK:' + JSON.stringify( r ), e => 'REJECT:' + JSON.stringify( e ) );
    } );
    await page.waitForTimeout( 1200 );
    console.log( 'CHECKOUT RESULT 3:', checkoutResult3 );
    await clearPopups();
    s = await state();
    console.log( 'AFTER LAST CHECKOUT:', JSON.stringify( s ) );
    assert( s.tabs.length === 1 && s.tabs[ 0 ].count === 0, 'last tab kept and reset to empty cart' );
    assert( s.live.customer_id === s.defaultCustomerOption && s.live.type === '自取', 'last tab reset has default customer and type' );
    await shot( page, '265-checkout-single-defaults.png' );

    console.log( '=== SCENARIO 4: Clear Cart button ===' );
    await addProduct( '好趣味' );
    await page.evaluate( () => {
        const order = POS.order.getValue();
        order.customer = { id: 7002, first_name: '测试', last_name: '客户B', name: '客户B', group: { minimal_credit_payment: 0 } };
        order.customer_id = 7002;
        order.type = { identifier: 'delivery', label: '配送' };
        POS.order.next( order );
    } );
    await autoConfirm();
    await page.click( '#void-button' );
    await page.waitForTimeout( 1000 );
    await restoreConfirm();
    await clearPopups();
    s = await state();
    console.log( 'AFTER CLEAR CART:', JSON.stringify( s ) );
    assert( s.live.customer_id === s.defaultCustomerOption && s.live.type === '自取', 'clear cart restores default customer and order type' );
    await shot( page, '266-clear-cart-defaults.png' );

    console.log( '=== SCENARIO 5: Reset button ===' );
    await addProduct( '白象' );
    await page.evaluate( () => {
        const order = POS.order.getValue();
        order.customer = { id: 7003, first_name: '测试', last_name: '客户C', name: '客户C', group: { minimal_credit_payment: 0 } };
        order.customer_id = 7003;
        order.type = { identifier: 'delivery', label: '配送' };
        POS.order.next( order );
    } );
    await page.click( 'button:has-text("菜单")' );
    await page.waitForTimeout( 300 );
    await autoConfirm();
    await page.click( 'button:has(.la-eraser)' );
    await page.waitForTimeout( 1000 );
    await restoreConfirm();
    await clearPopups();
    s = await state();
    console.log( 'AFTER RESET:', JSON.stringify( s ) );
    assert( s.live.customer_id === s.defaultCustomerOption && s.live.type === '自取', 'Reset button restores default customer and order type' );
    assert( s.tabs.length === 1 && s.tabs[ 0 ].customer_id === s.defaultCustomerOption && s.tabs[ 0 ].type === '自取', 'tab snapshot after Reset has defaults' );
    await shot( page, '267-reset-button-defaults.png' );

    console.log( 'ALL DEFAULT FILL SCENARIOS PASSED' );
} finally {
    await browser.close();
}
