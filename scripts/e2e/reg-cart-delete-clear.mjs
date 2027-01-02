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

const addProduct = async ( keyword ) => page.evaluate( async ( keyword ) => {
    const data = await new Promise( ( resolve, reject ) => nsHttpClient.post( '/api/products/search', { search: keyword } )
        .subscribe( { next: resolve, error: reject } ) );
    const product = Array.isArray( data ) ? data[ 0 ] : data?.data?.[ 0 ];
    await POS.addToCart( product, true );
    await POS.refreshCart();
    return { id: product.id, name: product.name, price: Number( product.unit_price ?? product.price_gross ?? 1 ) };
}, keyword );

try {
    await page.goto( base + '/sign-in', { waitUntil: 'domcontentloaded' } );
    await page.fill( '#username', config.user );
    await page.fill( '#password', config.pass );
    await page.click( 'button:has-text("登录")' );
    for ( let i = 0; i < 60 && ! page.url().includes( '/dashboard' ); i++ ) await page.waitForTimeout( 500 );
    await page.goto( base + '/dashboard/pos', { waitUntil: 'domcontentloaded' } );
    await page.waitForFunction( () => typeof POS !== 'undefined' && POS.cartTabs, null, { timeout: 120000 } );
    await page.waitForFunction( () => POS.get( 'register' )?.id === 8, null, { timeout: 120000 } );
    await page.waitForFunction( () => POS.order.getValue()?.customer_id && POS.order.getValue()?.type, null, { timeout: 60000 } );
    await page.evaluate( () => { document.querySelectorAll( '.is-popup' ).forEach( el => el.remove() ); nsState.setState( { popups: [] } ); } );

    // Ensure cart empty
    await page.evaluate( async () => { if ( POS.products.getValue().length ) { await POS.resetCurrentCart(); } } );
    await page.waitForTimeout( 500 );

    // 1. Empty cart -> Clear Cart disabled visual + no popup
    const emptyClass = await page.locator( '#void-button' ).getAttribute( 'class' );
    assert( /opacity-50/.test( emptyClass ) && /cursor-not-allowed/.test( emptyClass ), 'Clear Cart is visually disabled when cart empty: ' + emptyClass );
    await page.click( '#void-button' );
    await page.waitForTimeout( 400 );
    assert( await page.locator( '.is-popup' ).count() === 0, 'clicking disabled Clear Cart opens no confirmation' );

    // 2. Delete product decrements 3 -> 2 -> 1 -> removed
    const prod = await addProduct( '好趣味' );
    await page.evaluate( async () => {
        const p = POS.products.getValue()[ 0 ];
        POS.updateProduct( p, { quantity: 3 }, 0 );
        await POS.refreshCart();
    } );
    await page.waitForTimeout( 500 );
    let qty = await page.evaluate( () => Number( POS.products.getValue()[ 0 ]?.quantity ) );
    assert( qty === 3, 'product quantity set to 3' );
    const row = page.locator( '#cart-products-table .product-item' ).first();
    await row.waitFor();
    const trash = row.locator( 'a:has(.la-trash)' ).first();
    await trash.click();
    await page.waitForFunction( () => Number( POS.products.getValue()[ 0 ]?.quantity ) === 2, null, { timeout: 30000 } );
    assert( await page.locator( '#cart-products-table .product-item' ).count() === 1, 'first delete decrements 3 -> 2 and keeps row' );
    await trash.click();
    await page.waitForFunction( () => Number( POS.products.getValue()[ 0 ]?.quantity ) === 1, null, { timeout: 30000 } );
    assert( await page.locator( '#cart-products-table .product-item' ).count() === 1, 'second delete decrements 2 -> 1 and keeps row' );
    await trash.click();
    await page.waitForFunction( () => POS.products.getValue().length === 0, null, { timeout: 30000 } );
    await page.waitForTimeout( 500 );
    assert( await page.locator( '#cart-products-table .product-item' ).count() === 0, 'third delete removes row at quantity 1' );
    const totalAfterDelete = await page.evaluate( () => Number( POS.order.getValue().total ) );
    assert( totalAfterDelete === 0, 'order total returns to 0 after removing last item' );

    // 3. Clear Cart confirmation: cancel keeps state, confirm clears and restores defaults
    const defaults = await page.evaluate( () => ( { customerId: POS.order.getValue().customer_id, type: POS.order.getValue().type?.identifier } ) );
    await addProduct( '白象' );
    await page.evaluate( async () => {
        const o = POS.order.getValue();
        o.customer = { id: 7002, first_name: '测试', last_name: '客户B', name: '客户B', group: { minimal_credit_payment: 0 } };
        o.customer_id = 7002;
        o.type = { identifier: 'delivery', label: '配送' };
        POS.order.next( o );
        await POS.refreshCart();
    } );
    await page.waitForTimeout( 500 );
    const voidClass = await page.locator( '#void-button' ).getAttribute( 'class' );
    assert( ! /opacity-50/.test( voidClass ), 'Clear Cart is enabled when cart has items' );

    await page.click( '#void-button' );
    const confirm = page.locator( '.is-popup:has(#confirm-popup)' ).last();
    await confirm.waitFor( { timeout: 30000 } );
    const confirmText = norm( await confirm.innerText() );
    assert( confirmText.includes( '清空购物车' ) && confirmText.includes( '确定清空当前购物车吗' ), 'clear cart opens secondary confirmation: ' + confirmText );
    await confirm.getByRole( 'button', { name: '否' } ).click();
    await page.waitForTimeout( 500 );
    const kept = await page.evaluate( () => ( { count: POS.products.getValue().length, customer: POS.order.getValue().customer_id, type: POS.order.getValue().type?.identifier } ) );
    assert( kept.count === 1 && kept.customer === 7002 && kept.type === 'delivery', 'cancelling confirmation keeps cart/customer/type' );

    await page.click( '#void-button' );
    const confirm2 = page.locator( '.is-popup:has(#confirm-popup)' ).last();
    await confirm2.waitFor( { timeout: 30000 } );
    await confirm2.getByRole( 'button', { name: '是' } ).click();
    await page.waitForFunction( () => POS.products.getValue().length === 0, null, { timeout: 30000 } );
    await page.waitForTimeout( 800 );
    const afterClear = await page.evaluate( () => ( { count: POS.products.getValue().length, customer: POS.order.getValue().customer_id, type: POS.order.getValue().type?.identifier, total: Number( POS.order.getValue().total ) } ) );
    assert( afterClear.count === 0 && afterClear.total === 0, 'confirming Clear Cart empties cart' );
    assert( afterClear.customer === defaults.customerId && afterClear.type === defaults.type, 'Clear Cart restores default customer and order type: ' + JSON.stringify( afterClear ) );
    await shot( page, '275-clear-cart-confirm.png' );
    assert( pageErrors.length === 0, 'no page errors: ' + pageErrors.join( ' | ' ) );
    log( 'CART DELETE DECREMENT + CLEAR CART E2E PASSED' );
} catch ( e ) {
    await shot( page, '279-cart-delete-fail.png' ).catch( () => {} );
    throw e;
} finally {
    await browser.close();
}
