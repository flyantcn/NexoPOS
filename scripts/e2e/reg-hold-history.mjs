import { config, launch, shot } from './lib/common.mjs';

const base = config.baseUrl;
const log = ( ...a ) => console.log( ...a );
const assert = ( c, m ) => { if ( !c ) throw new Error( 'ASSERT FAILED: ' + m ); log( 'PASS:', m ); };
const norm = ( s ) => String( s || '' ).replace( /\s+/g, ' ' ).trim();

const browser = await launch();
const page = await browser.newPage( { viewport: { width: 1366, height: 768 } } );
page.setDefaultTimeout( 60000 );
const pageErrors = [];
page.on( 'pageerror', e => { pageErrors.push( e.message ); log( 'PAGEERR', e.message.slice( 0, 200 ) ); } );

const api = async ( url ) => page.evaluate( async ( url ) => {
    const res = await fetch( url, { headers: { Accept: 'application/json' } } );
    const text = await res.text();
    let body = {};
    try { body = JSON.parse( text ); } catch { body = { raw: text.slice( 0, 200 ) }; }
    return { status: res.status, body };
}, url );

try {
    await page.goto( base + '/sign-in', { waitUntil: 'domcontentloaded' } );
    await page.waitForSelector( '#username' );
    await page.fill( '#username', config.user );
    await page.fill( '#password', config.pass );
    await page.click( 'button:has-text("登录")' );
    for ( let i = 0; i < 60 && ! page.url().includes( '/dashboard' ); i++ ) await page.waitForTimeout( 500 );
    await page.goto( base + '/dashboard/pos', { waitUntil: 'domcontentloaded' } );
    await page.waitForFunction( () => typeof POS !== 'undefined' && POS.cartTabs, null, { timeout: 120000 } );
    await page.waitForFunction( () => POS.get( 'register' )?.id === 8, null, { timeout: 120000 } );
    await page.evaluate( () => {
        document.querySelectorAll( '.is-popup' ).forEach( el => el.remove() );
        nsState.setState( { popups: [] } );
    } );

    // 1. Create a held order directly from POS Hold button with default title
    await page.evaluate( async () => {
        const data = await new Promise( ( resolve, reject ) => nsHttpClient.post( '/api/products/search', { search: '好趣味' } )
            .subscribe( { next: resolve, error: reject } ) );
        const product = Array.isArray( data ) ? data[ 0 ] : data?.data?.[ 0 ];
        await POS.addToCart( product, true );
        await POS.refreshCart();
    } );
    const [ holdResp ] = await Promise.all( [
        page.waitForResponse( r => r.url().endsWith( '/api/orders' ) && r.request().method() === 'POST', { timeout: 60000 } ),
        page.click( '#hold-button' ),
    ] );
    const holdBody = await holdResp.json();
    const holdOrder = holdBody?.data?.order;
    assert( holdBody.status === 'success' && holdOrder?.id, 'hold button submits directly without popup' );
    const holdId = holdOrder.id;
    assert( /^挂起 \d{4}-\d{2}-\d{2} \d{2}:\d{2}$/.test( holdOrder.title || '' ), 'hold order gets default title: ' + holdOrder.title );
    assert( holdOrder.payment_status === 'hold', 'hold order payment_status is hold' );
    await page.waitForFunction( () => POS.products.getValue().length === 0 && Number( POS.order.getValue().total ) === 0, null, { timeout: 60000 } );
    await shot( page, '270-hold-direct-submit.png' );
    log( 'HOLD ORDER CREATED:', holdId, holdOrder.title );

    // 2. Open orders popup: split layout + 4 tabs
    await page.click( '#orders-button' );
    const popup = page.locator( '.is-popup:has(.tab)' ).last();
    await popup.waitFor( { timeout: 30000 } );
    await popup.locator( '.tab' ).first().waitFor( { timeout: 30000 } );
    const tabCount = await popup.locator( '.tab' ).count();
    assert( tabCount === 4, 'orders popup has 4 tabs: ' + tabCount );
    const popupText = norm( await popup.innerText() );
    assert( popupText.includes( '挂起中' ) && popupText.includes( '未付款' ) && popupText.includes( '部分付款' ) && popupText.includes( '历史订单' ), 'four tabs render expected labels' );
    const split = await popup.evaluate( el => {
        const left = el.querySelector( '.w-1\\/2.flex-col.border-r' );
        const right = el.querySelector( '.w-1\\/2.flex-col.ns-box-body' );
        if ( ! left || ! right ) return null;
        const l = left.getBoundingClientRect(), r = right.getBoundingClientRect();
        return { left: { x: l.x, w: l.width }, right: { x: r.x, w: r.width } };
    } );
    assert( !!split && split.right.x >= split.left.x + split.left.w - 2, 'split layout: detail panel sits right of list panel' );

    const row = popup.locator( `[data-order-id="${holdId}"]` );
    await row.waitFor( { timeout: 30000 } );
    assert( norm( await row.locator( 'h3' ).first().innerText() ).includes( holdOrder.title ), 'new hold order listed with default title' );
    await row.click();
    await page.waitForTimeout( 800 );
    const detailText = norm( await popup.locator( '#pending-order-totals' ).innerText() );
    assert( detailText.includes( '合计' ) && detailText.includes( '小计' ), 'detail pane shows order totals' );
    assert( ( await popup.locator( '#pending-order-discount' ).count() ) === 1 && ( await popup.locator( '#pending-order-add-product' ).count() ) === 1, 'On Hold detail shows discount and add product editors' );
    await shot( page, '271-pending-split-detail.png' );

    // 3. Rename + note via list inline editors (PATCH /api/orders/{id})
    await row.getByRole( 'button', { name: 'Rename' } ).click();
    const titleInput = row.locator( 'input[placeholder="Order title"]' );
    await titleInput.waitFor();
    await titleInput.fill( 'E2E 挂单改名' );
    const renameRespPromise = page.waitForResponse( r => r.url().endsWith( `/api/orders/${holdId}` ) && r.request().method() === 'PATCH' );
    await row.getByRole( 'button', { name: '保存' } ).click();
    const renameResp = await renameRespPromise;
    assert( renameResp.status() === 200, 'rename PATCH succeeded' );
    await page.waitForTimeout( 800 );
    assert( ( await api( `/api/orders/${holdId}/pos` ) ).body.title === 'E2E 挂单改名', 'rename persisted on order' );

    await popup.locator( `[data-order-id="${holdId}"]` ).getByRole( 'button', { name: '备注' } ).click();
    const noteArea = popup.locator( `[data-order-id="${holdId}"]` ).locator( 'textarea' );
    await noteArea.waitFor();
    await noteArea.fill( '请尽快处理' );
    const noteRespPromise = page.waitForResponse( r => r.url().endsWith( `/api/orders/${holdId}` ) && r.request().method() === 'PATCH' );
    await popup.locator( `[data-order-id="${holdId}"]` ).getByRole( 'button', { name: '保存' } ).click();
    await noteRespPromise;
    await page.waitForTimeout( 800 );
    assert( ( await api( `/api/orders/${holdId}/pos` ) ).body.note === '请尽快处理', 'note persisted on order' );

    // 4. Edit discount on On Hold detail
    await popup.locator( `[data-order-id="${holdId}"]` ).click();
    await page.waitForTimeout( 500 );
    const original = ( await api( `/api/orders/${holdId}/pos` ) ).body;
    await popup.locator( '#pending-order-discount' ).getByRole( 'button', { name: 'Edit Discount' } ).click();
    await popup.locator( '#pending-order-discount select' ).selectOption( 'flat' );
    await popup.locator( '#pending-order-discount input' ).fill( '0.5' );
    const discRespPromise = page.waitForResponse( r => r.url().endsWith( `/api/orders/${holdId}/discount` ) && r.request().method() === 'PATCH' );
    await popup.locator( '#pending-order-discount' ).getByRole( 'button', { name: '保存' } ).click();
    await discRespPromise;
    await page.waitForTimeout( 1000 );
    const afterDisc = ( await api( `/api/orders/${holdId}/pos` ) ).body;
    assert( afterDisc.discount_type === 'flat' && Number( afterDisc.discount ) === 0.5, 'flat discount 0.5 saved: ' + afterDisc.discount_type + ' ' + afterDisc.discount );
    assert( Math.abs( Number( afterDisc.total ) - ( Number( original.total ) - 0.5 ) ) < 0.01, 'order total recalculated after discount (' + original.total + ' -> ' + afterDisc.total + ')' );

    // 5. Add product on On Hold detail
    await popup.locator( '#pending-order-add-product' ).getByRole( 'button', { name: '添加商品' } ).click();
    const searchInput = popup.locator( '#pending-order-add-product input' );
    await searchInput.fill( '白象' );
    await searchInput.press( 'Enter' );
    const resultLi = popup.locator( '#pending-order-add-product li' ).first();
    await resultLi.waitFor( { timeout: 30000 } );
    await resultLi.click();
    const addRespPromise = page.waitForResponse( r => r.url().endsWith( `/api/orders/${holdId}/products` ) && r.request().method() === 'POST' );
    await popup.locator( '#pending-order-add-product' ).getByRole( 'button', { name: 'Add to Order' } ).click();
    const addResp = await addRespPromise;
    assert( addResp.status() === 200, 'add product POST succeeded' );
    await page.waitForTimeout( 1000 );
    const afterAdd = ( await api( `/api/orders/${holdId}/pos` ) ).body;
    assert( ( afterAdd.products || [] ).length === ( original.products || [] ).length + 1, 'product added to hold order: ' + ( afterAdd.products || [] ).length );
    await shot( page, '272-hold-detail-edited.png' );

    // 6. Unpaid and Partially Paid tabs hide edit entries
    for ( const label of [ '未付款', '部分付款' ] ) {
        await popup.locator( '.tab', { hasText: label } ).first().click();
        await page.waitForTimeout( 1200 );
        const rows = popup.locator( '.ns-order-line' );
        if ( await rows.count() > 0 ) {
            await rows.first().click();
            await page.waitForTimeout( 600 );
        }
        assert( ( await popup.locator( '#pending-order-discount' ).count() ) === 0 && ( await popup.locator( '#pending-order-add-product' ).count() ) === 0, label + ' tab has no discount/add-product editors' );
    }
    await shot( page, '273-unpaid-no-edit.png' );

    // 7. Reopen hold order -> pay it, order id preserved (PUT)
    await popup.locator( '.tab', { hasText: '挂起中' } ).first().click();
    await page.waitForTimeout( 1000 );
    await popup.locator( `[data-order-id="${holdId}"]` ).click();
    await page.waitForTimeout( 500 );
    await popup.getByRole( 'button', { name: '打开' } ).last().click();
    await page.waitForFunction( ( id ) => POS.order.getValue()?.id === id && POS.products.getValue().length > 0, holdId, { timeout: 60000 } );
    await page.waitForTimeout( 800 );

    await page.click( '#pay-button' );
    await page.locator( '#ns-payment-popup' ).waitFor( { timeout: 30000 } );
    await page.waitForTimeout( 600 );
    await page.locator( '#payment-methods button', { hasText: '现金' } ).first().click();
    const [ putResp ] = await Promise.all( [
        page.waitForResponse( r => r.url().endsWith( `/api/orders/${holdId}` ) && r.request().method() === 'PUT', { timeout: 60000 } ),
        page.locator( '#payment-numpad' ).getByText( '全额付款', { exact: true } ).click(),
    ] );
    const putBody = await putResp.json();
    assert( putResp.status() === 200 && putBody.status === 'success' && Number( putBody.data?.order?.id ) === Number( holdId ), 'reopened hold order paid via PUT preserving order id ' + holdId );
    await page.waitForTimeout( 1500 );
    const paid = ( await api( `/api/orders/${holdId}/pos` ) ).body;
    assert( paid.payment_status === 'paid', 'reopened order is paid after settlement' );
    await shot( page, '274-hold-reopened-paid.png' );
    assert( pageErrors.length === 0, 'no page errors: ' + pageErrors.join( ' | ' ) );
    log( 'HOLD + HISTORY POPUP E2E PASSED', JSON.stringify( { holdId, discount: afterDisc.discount, products: ( afterAdd.products || [] ).length } ) );
} catch ( e ) {
    await shot( page, '279-hold-fail.png' ).catch( () => {} );
    throw e;
} finally {
    await browser.close();
}
