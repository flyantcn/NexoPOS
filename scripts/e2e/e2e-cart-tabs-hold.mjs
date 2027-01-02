import { config, launch, shot } from './lib/common.mjs';

const base = config.baseUrl;
const assert = ( cond, msg ) => {
    if ( ! cond ) throw new Error( 'ASSERT FAILED: ' + msg );
    console.log( 'PASS:', msg );
};

const browser = await launch();
const page = await browser.newPage( { viewport: { width: 1366, height: 768 } } );
page.setDefaultTimeout( 25000 );

await page.route( '**/api/orders', async route => {
    if ( route.request().method() === 'POST' ) {
        await route.fulfill( {
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify( { status: 'success', message: 'E2E stub hold', data: { order: { id: 999998, payment_status: 'hold' } } } ),
        } );
        return;
    }
    await route.continue();
} );

try {
    await page.goto( base + '/sign-in', { waitUntil: 'domcontentloaded' } );
    await page.fill( '#username', config.user );
    await page.fill( '#password', config.pass );
    await page.click( 'button:has-text("登录")' );
    await page.waitForURL( '**/dashboard**', { waitUntil: 'domcontentloaded' } );
    await page.goto( base + '/dashboard/pos', { waitUntil: 'domcontentloaded' } );
    await page.waitForFunction( () => typeof POS !== 'undefined' && POS.cartTabs && document.querySelector( '#pos-cart-tabs' ), null, { timeout: 120000 } );
    await page.waitForFunction( () => typeof POS !== 'undefined' && POS.get( 'register' )?.id, null, { timeout: 120000 } );
    await page.evaluate( () => {
        document.querySelectorAll( '.is-popup' ).forEach( el => el.remove() );
        nsState.setState( { popups: [] } );
    } );

    const add = async ( keyword, name, customerName, customerId ) => page.evaluate( async ( { keyword, name, customerName, customerId } ) => {
        const data = await new Promise( ( resolve, reject ) => nsHttpClient.post( '/api/products/search', { search: keyword } )
            .subscribe( { next: resolve, error: reject } ) );
        const product = Array.isArray( data ) ? data[ 0 ] : data?.data?.[ 0 ];
        await POS.addToCart( product, true );
        const order = POS.order.getValue();
        order.register_id = 1;
        order.customer = { id: customerId, name: customerName, group: { minimal_credit_payment: 0 } };
        order.customer_id = customerId;
        POS.order.next( order );
        POS.cartTabs.renameTab( POS.cartTabs.activeTabId, name );
        await POS.refreshCart();
    }, { keyword, name, customerName, customerId } );

    await add( '好趣味', '挂单A', '客户A', 7001 );
    await page.click( '#pos-cart-tab-add' );
    await page.waitForTimeout( 300 );
    await add( '白象', '挂单B', '客户B', 7002 );
    await page.click( '#pos-cart-tab-1' );
    await page.waitForTimeout( 300 );

    const before = await page.evaluate( () => ( {
        tab1: POS.cartTabs.tabItemCount( POS.cartTabs.tabs[ 0 ] ),
        tab2: POS.cartTabs.tabItemCount( POS.cartTabs.tabs[ 1 ] ),
    } ) );
    assert( before.tab1 === 1 && before.tab2 === 1, 'two populated tabs before hold' );

    await page.evaluate( () => POS.submitOrder( { payment_status: 'hold', title: 'E2E HOLD TAB' } ) );
    await page.waitForTimeout( 1800 );
    const after = await page.evaluate( () => ( {
        tabs: POS.cartTabs.tabs.map( t => ( { name: t.name, count: POS.cartTabs.tabItemCount( t ), customer: t.snapshot.order?.customer?.name } ) ),
        active: POS.cartTabs.activeTabId,
        customer: POS.order.getValue()?.customer?.name,
        products: POS.products.getValue().length,
    } ) );
    console.log( 'AFTER:', JSON.stringify( after ) );
    assert( ! after.tabs.find( t => t.name === '挂单A' ), 'hold removed settled active tab 挂单A' );
    assert( after.tabs.find( t => t.name === '挂单B' ).count === 1, 'hold preserved next tab' );
    assert( after.customer === '客户B' && after.products === 1, 'hold switched to next non-empty tab with 客户B' );
    await shot( page, '253-cart-tabs-after-hold.png' );
    console.log( 'HOLD SCENARIO PASSED' );
} finally {
    await browser.close();
}
