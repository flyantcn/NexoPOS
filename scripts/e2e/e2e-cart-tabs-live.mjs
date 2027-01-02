import { config, launch, shot } from './lib/common.mjs';
const base = config.baseUrl;
const assert = ( c, m ) => { if ( ! c ) throw new Error( 'ASSERT FAILED: ' + m ); console.log( 'PASS:', m ); };
const browser = await launch();
const page = await browser.newPage( { viewport: { width: 1366, height: 768 } } );
page.setDefaultTimeout( 25000 );

const add = async keyword => page.evaluate( async keyword => {
    const data = await new Promise( ( resolve, reject ) => nsHttpClient.post( '/api/products/search', { search: keyword } )
        .subscribe( { next: resolve, error: reject } ) );
    const product = Array.isArray( data ) ? data[ 0 ] : data?.data?.[ 0 ];
    await POS.addToCart( product, true );
    await POS.refreshCart();
}, keyword );

const tabInfo = () => page.evaluate( () => ( {
    kinds: POS.cartTabs.tabKinds( POS.cartTabs.activeTab ),
    count: POS.cartTabs.tabItemCount( POS.cartTabs.activeTab ),
    total: POS.cartTabs.tabTotal( POS.cartTabs.activeTab ),
    liveKinds: POS.products.getValue().length,
    liveCount: POS.products.getValue().reduce( ( sum, line ) => sum + ( Number( line.quantity ) || 0 ), 0 ),
    liveTotal: Number( POS.order.getValue()?.total ) || 0,
    label: document.querySelector( '#pos-cart-tab-1 .pos-cart-tab-label' )?.textContent,
    countText: document.querySelector( '#pos-cart-tab-1 .pos-cart-tab-count' )?.textContent,
    amountText: document.querySelector( '#pos-cart-tab-1 .pos-cart-tab-amount' )?.textContent,
    text: document.querySelector( '#pos-cart-tab-1' )?.innerText.replace( /\s+/g, ' ' ).trim(),
} ) );

try {
    await page.goto( base + '/sign-in', { waitUntil: 'domcontentloaded' } );
    await page.fill( '#username', config.user );
    await page.fill( '#password', config.pass );
    await page.click( 'button:has-text("登录")' );
    await page.waitForURL( '**/dashboard**', { waitUntil: 'domcontentloaded' } );
    await page.goto( base + '/dashboard/pos', { waitUntil: 'domcontentloaded' } );
    await page.waitForFunction( () => typeof POS !== 'undefined' && POS.cartTabs && document.querySelector( '#pos-cart-tabs' ), null, { timeout: 120000 } );
    await page.evaluate( () => { document.querySelectorAll( '.is-popup' ).forEach( el => el.remove() ); nsState.setState( { popups: [] } ); } );

    await add( '好趣味' );
    await page.waitForTimeout( 300 );
    let info = await tabInfo();
    console.log( 'AFTER ADD 1:', JSON.stringify( info ) );
    assert( info.count === info.liveCount && info.count > 0, 'tab count matches live cart after first add' );
    assert( Math.abs( info.total - info.liveTotal ) < 0.001 && info.total > 0, 'tab total matches live cart after first add' );
    assert( info.label === '订单 1', 'line 1 shows order name only' );
    assert( info.countText === `${info.kinds}-${info.count}`, 'line 2 shows kinds-count format' );
    assert( info.amountText === `${info.total}元`, 'line 3 shows amount with 元 suffix' );

    await add( '白象' );
    await page.waitForTimeout( 300 );
    const beforeDelete = await tabInfo();
    console.log( 'AFTER ADD 2:', JSON.stringify( beforeDelete ) );
    assert( beforeDelete.count > info.count && beforeDelete.total > info.total, 'tab count and amount increase on second add' );
    assert( beforeDelete.countText === `${beforeDelete.kinds}-${beforeDelete.count}`, 'line 2 updates live on second add' );
    assert( beforeDelete.amountText === `${beforeDelete.total}元`, 'line 3 updates live on second add' );

    await page.evaluate( async () => {
        const first = POS.products.getValue()[ 0 ];
        POS.removeProduct( first );
        await POS.refreshCart();
    } );
    await page.waitForTimeout( 300 );
    const afterDelete = await tabInfo();
    console.log( 'AFTER DELETE:', JSON.stringify( afterDelete ) );
    assert( afterDelete.count === afterDelete.liveCount && afterDelete.count < beforeDelete.count, 'tab count decreases live on product delete' );
    assert( Math.abs( afterDelete.total - afterDelete.liveTotal ) < 0.001 && afterDelete.total < beforeDelete.total, 'tab amount decreases live on product delete' );
    assert( afterDelete.countText === `${afterDelete.kinds}-${afterDelete.count}`, 'line 2 updates live on delete' );
    assert( afterDelete.amountText === `${afterDelete.total}元`, 'line 3 updates live on delete' );

    await page.click( '#pos-cart-tab-add' );
    await page.waitForTimeout( 250 );
    await page.click( '#pos-cart-tab-add' );
    await page.waitForTimeout( 250 );
    const geo = await page.evaluate( () => {
        const box = el => { const r = el.getBoundingClientRect(); return { x: Math.round(r.x), y: Math.round(r.y), w: Math.round(r.width), h: Math.round(r.height) }; };
        const q = s => document.querySelector( s );
        return {
            toolbox: box( q( '#cart-toolbox' ) ),
            rail: box( q( '#pos-cart-tabs' ) ),
            cartBody: box( q( '#pos-cart .ns-tab-item' ) ),
            grid: box( q( '#pos-grid' ) || q( '#pos-app .w-1\\/2:last-child' ) ),
            tabs: Array.from( document.querySelectorAll( '#pos-cart-tabs > div' ) ).map( el => box( el ) ),
            labelWritingMode: getComputedStyle( q( '.pos-cart-tab-label' ) ).writingMode,
        };
    } );
    console.log( 'GEO:', JSON.stringify( geo ) );
    assert( geo.toolbox.y + geo.toolbox.h <= geo.rail.y + 1, 'top button bar above order rail' );
    assert( geo.rail.w === 56, 'order rail widened to 56px' );
    assert( geo.rail.x < geo.cartBody.x && geo.cartBody.x < geo.grid.x, 'rail | cart | grid left-to-right' );
    assert( geo.tabs[ 0 ].y < geo.tabs[ 1 ].y && geo.tabs[ 1 ].y < geo.tabs[ 2 ].y, 'tabs stacked vertically' );
    assert( geo.labelWritingMode === 'vertical-rl', 'tab label vertical' );
    await shot( page, '257-cart-tabs-live-widened.png' );
    console.log( 'LIVE UPDATE & WIDENED RAIL PASSED' );
} finally { await browser.close(); }
