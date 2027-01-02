import { config, launch, shot } from './lib/common.mjs';

const base = config.baseUrl;
const log = ( ...a ) => console.log( ...a );
const assert = ( cond, msg ) => {
    if ( ! cond ) throw new Error( 'ASSERT FAILED: ' + msg );
    log( 'PASS:', msg );
};

const browser = await launch();
const page = await browser.newPage( { viewport: { width: 1366, height: 768 } } );
page.setDefaultTimeout( 25000 );

const searchProduct = async ( keyword ) => page.evaluate( async ( keyword ) => {
    const data = await new Promise( ( resolve, reject ) => nsHttpClient.post( '/api/products/search', { search: keyword } )
        .subscribe( { next: resolve, error: reject } ) );
    const product = Array.isArray( data ) ? data[ 0 ] : data?.data?.[ 0 ];
    if ( ! product ) throw new Error( 'no product for ' + keyword );
    await POS.addToCart( product, true );
    const line = POS.products.getValue().at( -1 );
    return { name: line.name, id: line.product_id };
}, keyword );

const clearPopups = () => page.evaluate( () => {
    document.querySelectorAll( '.is-popup' ).forEach( el => el.remove() );
    nsState.setState( { popups: [] } );
} );

const tabState = () => page.evaluate( () => ( {
    tabs: POS.cartTabs.tabs.map( t => ( {
        id: t.id, name: t.name, count: POS.cartTabs.tabItemCount( t ),
        customer: t.snapshot.order?.customer?.name || t.snapshot.order?.customer_id || null,
        discount: t.snapshot.order?.discount,
        note: t.snapshot.order?.note,
        products: t.snapshot.products.map( p => p.product_id ),
        payments: t.snapshot.order?.payments?.length || 0,
    } ) ),
    active: POS.cartTabs.activeTabId,
    products: POS.products.getValue().map( p => p.product_id ),
    order: {
        customer: POS.order.getValue()?.customer?.name || null,
        discount: POS.order.getValue()?.discount,
        note: POS.order.getValue()?.note,
        payments: POS.order.getValue()?.payments?.length || 0,
        selectedPaymentType: POS.selectedPaymentType?.getValue()?.identifier || null,
        total: POS.order.getValue()?.total,
    },
} ) );

let apiCalls = 0;
await page.route( '**/api/orders', async route => {
    if ( route.request().method() === 'POST' ) {
        apiCalls++;
        await route.fulfill( {
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify( { status: 'success', message: 'E2E stub order', data: { order: { id: 999999 } } } ),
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
    await clearPopups();

    // 1. Tab strip position and styling
    await page.evaluate( () => POS.visibleSection.next( 'cart' ) );
    await page.waitForTimeout( 300 );
    assert( await page.locator( '#tools ~ div #pos-cart-tabs' ).count() === 1, 'vertical tab rail sits below #tools in cart-only mode' );
    assert( await page.locator( '#pos-cart-tabs.w-14.h-full.flex-col' ).count() === 1, 'tab rail is vertical column' );
    await page.evaluate( () => POS.visibleSection.next( 'both' ) );
    await page.waitForTimeout( 300 );
    assert( await page.locator( '#pos-cart-tabs' ).isVisible(), 'tab strip also visible in split mode' );
    await shot( page, '248-cart-tabs-initial.png' );

    // 2. Tab 1: products A/B + customer/discount/note/coupon/payment snapshot
    const prodA = await searchProduct( '好趣味' );
    const prodB = await searchProduct( '白象' );
    await page.evaluate( () => {
        const order = POS.order.getValue();
        order.customer = { id: 7001, name: '客户A' };
        order.customer_id = 7001;
        order.discount_type = 'flat';
        order.discount = 2;
        order.note = '客户A先挑货';
        order.coupons = [ { code: 'COUPON-A', type: 'percentage_discount', discount_value: 5, value: 0 } ];
        order.register_id = 1;
        POS.order.next( order );
        POS.addPayment( { identifier: 'cash-payment', label: '现金', value: 5, readonly: false, selected: true } );
        POS.selectedPaymentType.next( { identifier: 'wechat-payment', label: '微信' } );
        return POS.refreshCart();
    } );
    await shot( page, '249-cart-tabs-tab1.png' );

    // 3. New tab via + button
    await page.click( '#pos-cart-tab-add' );
    await page.waitForTimeout( 400 );
    let s = await tabState();
    assert( s.tabs.length === 2 && s.tabs[ 1 ].name === '订单 2', 'clicking + creates 订单 2' );
    assert( s.products.length === 0 && s.order.selectedPaymentType === null, 'new tab starts empty and resets selectedPaymentType' );
    assert( s.tabs[ 0 ].products.length === 2 && s.tabs[ 0 ].customer === '客户A' && s.tabs[ 0 ].note === '客户A先挑货', 'tab 1 snapshots products, customer and note' );
    assert( s.tabs[ 0 ].payments === 1, 'unsubmitted payment retained in tab 1 order.payments snapshot' );

    // 4. Tab 2: product C + customer B + discount
    const prodC = await searchProduct( '奥利奥' );
    await page.evaluate( () => {
        const order = POS.order.getValue();
        order.customer = { id: 7002, name: '客户B' };
        order.customer_id = 7002;
        order.discount = 1;
        order.note = '客户B结账';
        POS.order.next( order );
        return POS.refreshCart();
    } );
    await shot( page, '250-cart-tabs-tab2.png' );

    // 5. Switch back and forth
    await page.click( '#pos-cart-tab-1' );
    await page.waitForTimeout( 400 );
    s = await tabState();
    assert( s.products.length === 2 && s.products.includes( prodA.id ) && s.products.includes( prodB.id ), 'switch to tab 1 restores products A/B' );
    assert( s.order.customer === '客户A' && s.order.discount === 2 && s.order.note === '客户A先挑货', 'switch to tab 1 restores customer/discount/note' );
    assert( s.order.payments === 1 && s.order.selectedPaymentType === null, 'switch to tab 1 restores payments and resets payment type' );
    assert( await page.evaluate( () => POS.cartTabs.tabDisplayName( POS.cartTabs.activeTab ) ).then( t => t.includes( '客户A' ) ), 'active tab display name includes customer name' );

    await page.click( '#pos-cart-tab-2' );
    await page.waitForTimeout( 400 );
    s = await tabState();
    assert( s.products.length === 1 && s.products[ 0 ] === prodC.id && s.order.customer === '客户B', 'switch to tab 2 restores C and 客户B' );

    // 6. Alt+1 / Alt+2 shortcuts
    await page.keyboard.press( 'Alt+1' );
    await page.waitForTimeout( 400 );
    assert( ( await tabState() ).order.customer === '客户A', 'Alt+1 switches to tab 1' );
    await page.keyboard.press( 'Alt+2' );
    await page.waitForTimeout( 400 );
    assert( ( await tabState() ).order.customer === '客户B', 'Alt+2 switches to tab 2' );

    // 7. Inline rename
    await page.click( '#pos-cart-tab-2 span[title]' );
    await page.fill( '#pos-cart-tab-2 input', '客户B急单' );
    await page.keyboard.press( 'Enter' );
    await page.waitForTimeout( 200 );
    assert( ( await page.locator( '#pos-cart-tab-2 .pos-cart-tab-label' ).textContent() ) === '客户B急单', 'inline rename works on active tab label' );
    assert( await page.evaluate( () => POS.cartTabs.tabDisplayName( POS.cartTabs.activeTab ) ).then( t => t.includes( '客户B' ) ), 'customer suffix kept in display name' );

    // 8. Popup guard
    await page.evaluate( () => {
        Popup.show( { name: 'e2e-guard-popup', template: '<div class="is-popup" id="e2e-guard-popup">guard</div>' }, {} );
    } );
    await page.waitForTimeout( 200 );
    await page.keyboard.press( 'Alt+1' );
    await page.waitForTimeout( 300 );
    assert( ( await tabState() ).order.customer === '客户B', 'Alt+1 blocked while popup is open' );
    await clearPopups();

    // 9. Cap at 9
    for ( let i = 0; i < 7; i++ ) {
        await page.click( '#pos-cart-tab-add' );
        await page.waitForTimeout( 120 );
    }
    s = await tabState();
    assert( s.tabs.length === 9, 'tab count capped at 9' );
    assert( await page.locator( '#pos-cart-tab-add' ).isDisabled(), '+ button disabled at 9 tabs' );
    await shot( page, '251-cart-tabs-nine.png' );

    // 10. Close non-empty tab with confirmation
    await page.click( '#pos-cart-tab-1 button' );
    await page.waitForTimeout( 300 );
    const confirm = page.locator( '.is-popup:has-text("关闭购物车标签")' ).last();
    assert( await confirm.count() === 1, 'closing non-empty tab asks confirmation' );
    await confirm.getByRole( 'button', { name: '否' } ).first().click();
    await page.waitForTimeout( 300 );
    assert( ( await tabState() ).tabs.length === 9, 'cancelling confirmation keeps the tab' );
    await page.click( '#pos-cart-tab-1 button' );
    await page.waitForTimeout( 300 );
    const confirm2 = page.locator( '.is-popup:has-text("关闭购物车标签")' ).last();
    await confirm2.getByRole( 'button', { name: '是' } ).first().click();
    await page.waitForTimeout( 400 );
    assert( ( await tabState() ).tabs.length === 8, 'confirming closes the tab' );

    // 11. Refresh persistence: memory only
    await page.reload( { waitUntil: 'domcontentloaded' } );
    await page.waitForFunction( () => typeof POS !== 'undefined' && POS.cartTabs && document.querySelector( '#pos-cart-tabs' ), null, { timeout: 120000 } );
    assert( ( await tabState() ).tabs.length === 1, 'refresh resets tabs to a single empty cart (memory only)' );
    await clearPopups();

    // 12. Checkout success: clear current tab and switch to next non-empty tab
    await searchProduct( '好趣味' );
    await page.evaluate( () => {
        const order = POS.order.getValue();
        order.register_id = 1;
        order.customer = { id: 7001, name: '客户A', group: { minimal_credit_payment: 0 } };
        order.customer_id = 7001;
        POS.order.next( order );
        POS.cartTabs.renameTab( POS.cartTabs.activeTabId, '结账A' );
    } );
    await page.click( '#pos-cart-tab-add' );
    await page.waitForTimeout( 300 );
    await searchProduct( '白象' );
    await page.evaluate( () => {
        const order = POS.order.getValue();
        order.register_id = 1;
        order.customer = { id: 7002, name: '客户B', group: { minimal_credit_payment: 0 } };
        order.customer_id = 7002;
        POS.order.next( order );
        POS.cartTabs.renameTab( POS.cartTabs.activeTabId, '结账B' );
        return POS.refreshCart();
    } );
    await page.click( '#pos-cart-tab-1' );
    await page.waitForTimeout( 300 );
    const callsBefore = apiCalls;
    const checkoutResult = await page.evaluate( async () => {
        const order = POS.order.getValue();
        order.payments = [ { identifier: 'cash-payment', label: '现金', value: Math.max( 100, order.total || 100 ), readonly: false, selected: true } ];
        POS.order.next( order );
        return await POS.submitOrder( order ).catch( e => 'REJECT:' + JSON.stringify( e ) );
    } );
    console.log( 'CHECKOUT RESULT:', JSON.stringify( checkoutResult ), 'apiCalls', callsBefore, '->', apiCalls );
    await page.waitForTimeout( 1200 );
    s = await tabState();
    assert( apiCalls === callsBefore + 1, 'checkout submitted through real submitOrder path' );
    assert( s.tabs.length === 1 && s.tabs[ 0 ].name === '结账B' && s.tabs[ 0 ].count === 1, 'checkout removed settled tab 结账A and activated 结账B' );
    assert( s.order.customer === '客户B', 'active cart after checkout is tab 2 with 客户B' );

    // Checkout last non-empty tab -> stays empty
    await page.evaluate( () => {
        const order = POS.order.getValue();
        order.register_id = 1;
        order.payments = [ { identifier: 'cash-payment', label: '现金', value: Math.max( 100, order.total || 100 ), readonly: false, selected: true } ];
        POS.order.next( order );
        return POS.submitOrder( order ).catch( e => 'REJECT:' + JSON.stringify( e ) );
    } );
    await page.waitForTimeout( 700 );
    s = await tabState();
    console.log( 'AFTER LAST CHECKOUT STATE:', JSON.stringify( s.tabs.map( t => ( { name: t.name, count: t.count } ) ) ) );
    assert( s.tabs.length === 1 && s.tabs.every( t => t.count === 0 ), 'checkout with no next tab resets the last tab to empty cart' );
    await shot( page, '252-cart-tabs-after-checkout.png' );
    await clearPopups();
    log( 'STEP 13: hold scenario' );

    // 13. Hold clears current tab and switches to next non-empty
    await searchProduct( '好趣味' );
    await page.evaluate( async () => {
        const order = POS.order.getValue();
        order.register_id = 1;
        order.customer = { id: 7001, name: '客户A', group: { minimal_credit_payment: 0 } };
        order.customer_id = 7001;
        POS.order.next( order );
        POS.cartTabs.renameTab( POS.cartTabs.activeTabId, '挂单A' );
    } );
    await page.click( '#pos-cart-tab-add' );
    await page.waitForTimeout( 200 );
    await searchProduct( '白象' );
    await page.evaluate( () => {
        const order = POS.order.getValue();
        order.register_id = 1;
        order.customer = { id: 7002, name: '客户B', group: { minimal_credit_payment: 0 } };
        order.customer_id = 7002;
        POS.order.next( order );
        POS.cartTabs.renameTab( POS.cartTabs.activeTabId, '挂单B' );
        return POS.refreshCart();
    } );
    await page.click( '#pos-cart-tab-1' );
    await page.waitForTimeout( 200 );
    await page.evaluate( () => POS.submitOrder( { payment_status: 'hold', title: 'E2E HOLD TAB' } ) );
    await page.waitForTimeout( 700 );
    s = await tabState();
    assert( ! s.tabs.find( t => t.name === '挂单A' ) && s.order.customer === '客户B', 'hold removed settled tab 挂单A and switched to 客户B tab' );

    log( 'ALL CART TABS E2E CHECKS PASSED' );
} finally {
    await browser.close();
}
