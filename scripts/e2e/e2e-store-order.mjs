import { config, launch, shot } from './lib/common.mjs';

const BASE = config.baseUrl;
const SHOTS = config.outDir;
const PHASE = process.argv[ 2 ] || 'save';
const results = [];
const check = ( name, ok, detail = '' ) => {
    results.push( { name, ok, detail } );
    console.log( `${ ok ? 'PASS' : 'FAIL' } | ${ name }${ detail ? ' | ' + detail : '' }` );
};

const browser = await launch();
const context = await browser.newContext( { viewport: { width: 1366, height: 768 } } );
const page = await context.newPage();
const posPage = await context.newPage();
page.setDefaultTimeout( 90000 );
posPage.setDefaultTimeout( 90000 );

const get = ( p, url ) => p.evaluate( async ( target ) =>
    new Promise( ( resolve, reject ) => nsHttpClient.get( target ).subscribe( { next: resolve, error: reject } ) ), url );

const dragSwap = async ( p, draggedId, targetId, scope ) => {
    const grid = p.locator( `.reorder-${ scope }-grid` );
    const handle = grid.locator( `.ns-draggable-item[data-id="${ draggedId }"] .widget-handle` );
    const target = grid.locator( `.ns-draggable-item[data-id="${ targetId }"]` );
    await handle.scrollIntoViewIfNeeded();
    const from = await handle.boundingBox();
    const to = await target.boundingBox();
    if ( ! from || ! to ) throw new Error( `missing drag box ${ draggedId } -> ${ targetId }` );
    await p.mouse.move( from.x + from.width / 2, from.y + from.height / 2 );
    await p.mouse.down();
    await p.mouse.move( to.x + to.width / 2, to.y + to.height / 2, { steps: 12 } );
    await p.waitForTimeout( 150 );
    await p.mouse.up();
    await p.waitForTimeout( 300 );
};

const openPopup = async () => {
    await page.goto( `${ BASE }/dashboard/products/categories`, { waitUntil: 'domcontentloaded' } );
    await page.waitForSelector( 'button:has(.la-hand-pointer)', { timeout: 90000 } );
    await page.click( 'button:has(.la-hand-pointer)' );
    await page.waitForSelector( '.reorder-level1-grid button', { timeout: 60000 } );
    await page.waitForTimeout( 500 );
};

const clearCacheAndGet = async ( url ) => {
    await posPage.evaluate( () => nsEvent.emit( { identifier: 'ns-pos-categories-cache-clear' } ) );
    await posPage.waitForTimeout( 700 );
    return get( posPage, url );
};

const pollApi = async ( url, predicate, timeoutMs = 30000 ) => {
    const start = Date.now();
    let last = null;
    while ( Date.now() - start < timeoutMs ) {
        last = await get( posPage, url );
        if ( predicate( last ) ) return last;
        await page.waitForTimeout( 800 );
    }
    return last;
};

try {
    await page.goto( `${ BASE }/sign-in`, { waitUntil: 'domcontentloaded' } );
    await page.fill( '#username', config.user );
    await page.fill( '#password', config.pass );
    await page.click( 'button:has-text("登录")' );
    await page.waitForURL( '**/dashboard**', { waitUntil: 'domcontentloaded' } );

    await posPage.goto( `${ BASE }/dashboard/pos`, { waitUntil: 'domcontentloaded' } );
    await posPage.waitForFunction( () => typeof POS !== 'undefined' && POS.options, null, { timeout: 120000 } );

    if ( PHASE === 'save' ) {
        await openPopup();

        const dom = await page.evaluate( () => ( {
            locks: document.querySelectorAll( '.reorder-level1-grid .la-lock, .reorder-level2-grid .la-lock, .reorder-products-grid .la-lock' ).length,
            readonlyText: document.body.innerText.includes( '平台级项目仅超级管理员可排序' ),
            platformDraggable: !! document.querySelector( '.reorder-level1-grid .ns-draggable-item[data-id="275"]' ),
            firstL1: Number( document.querySelector( '.reorder-level1-grid .ns-draggable-item[data-id]' )?.getAttribute( 'data-id' ) ),
        } ) );
        check( 'Popup has no lock icons / read-only prompt', dom.locks === 0 && dom.readonlyText === false, JSON.stringify( dom ) );
        check( 'Platform L1 (275 零食) is draggable', dom.platformDraggable === true );

        await dragSwap( page, 275, dom.firstL1, 'level1' );
        const firstAfterDrag = await page.evaluate( () => Number( document.querySelector( '.reorder-level1-grid .ns-draggable-item[data-id]' ).getAttribute( 'data-id' ) ) );
        check( 'Platform L1 drag to first position works', firstAfterDrag === 275, `first=${ firstAfterDrag }` );
        await shot( page, '284-store-order-l1-dragged.png' );

        await page.click( '.ns-box:has-text("重排分类与商品") button:has-text("保存排序")' );
        await page.waitForTimeout( 1200 );
        const rootAfter = await pollApi( '/api/categories/pos?fresh=store-order', r => r.level1Categories?.[0]?.id === 275 );
        check( 'POS L1 order follows store override (275 first, platform row)',
            rootAfter.level1Categories[0]?.id === 275 && rootAfter.level1Categories[0]?.store_id === null,
            `first=${ rootAfter.level1Categories[0]?.id } store=${ rootAfter.level1Categories[0]?.store_id }` );
        check( 'can_reorder_platform field still present in POS payload', typeof rootAfter.can_reorder_platform === 'boolean', String( rootAfter.can_reorder_platform ) );

        // L2: select 281 日用, drag platform L2 285 onto 282
        await page.waitForTimeout( 600 );
        await page.locator( '.reorder-level1-grid button', { hasText: '日用' } ).first().click();
        await page.waitForSelector( '.reorder-level2-grid button', { timeout: 60000 } );
        await dragSwap( page, 285, 282, 'level2' );
        const l2Ids = await page.evaluate( () => Array.from( document.querySelectorAll( '.reorder-level2-grid .ns-draggable-item[data-id]' ) )
            .map( el => Number( el.getAttribute( 'data-id' ) ) ) );
        check( 'Platform L2 drag swaps exact ids', l2Ids[ 0 ] === 285 && l2Ids[ 3 ] === 282, `ids=${ l2Ids.join( ',' ) }` );
        await page.click( '.ns-box:has-text("重排分类与商品") button:has-text("保存排序")' );
        await page.waitForTimeout( 1200 );
        const l2After = await pollApi( '/api/categories/pos/281?fresh=store-order', r => r.level2Categories?.[0]?.id === 285 );
        check( 'POS L2 order follows store override (285 first, platform row)',
            l2After.level2Categories[0]?.id === 285 && l2After.level2Categories[0]?.store_id === null,
            `first=${ l2After.level2Categories[0]?.id } store=${ l2After.level2Categories[0]?.store_id }` );

        // Products: select 350 日用杂项, drag 221 onto 211
        await page.locator( '.reorder-level2-grid button', { hasText: '日用杂项' } ).first().click();
        await page.waitForSelector( '.reorder-products-grid .cell-item', { timeout: 60000 } );
        await page.waitForTimeout( 400 );
        const cards = await page.evaluate( () => document.querySelectorAll( '.reorder-products-grid .ns-draggable-item[data-id]' ).length );
        check( 'Product grid shows POS-visible products (39)', cards === 39, `cards=${ cards }` );
        await dragSwap( page, 221, 211, 'products' );
        const prodIds = await page.evaluate( () => Array.from( document.querySelectorAll( '.reorder-products-grid .ns-draggable-item[data-id]' ) )
            .map( el => Number( el.getAttribute( 'data-id' ) ) ) );
        check( 'Product drag swaps exact ids', prodIds[ 0 ] === 221, `first=${ prodIds[ 0 ] }` );
        await page.click( '.ns-box:has-text("重排分类与商品") button:has-text("保存排序")' );
        await page.waitForTimeout( 1200 );
        const prodAfter = await pollApi( '/api/categories/pos/350?fresh=store-order', r => r.products?.[0]?.id === 221 );
        check( 'POS product order follows store override (221 first)', prodAfter.products[0]?.id === 221, `first=${ prodAfter.products[0]?.id }` );

        const priceAfter = await get( posPage, '/api/categories/pos/350?sort_by=price_asc&fresh=store-order' );
        const priceOf = ( p ) => {
            const q = ( p.unit_quantities || [] )[ 0 ] || {};
            return Number( q.sale_price ?? q.sale_price_net ?? q.sale_price_gross ?? 0 );
        };
        const prices = priceAfter.products.map( priceOf );
        const ascending = prices.every( ( v, i ) => i === 0 || prices[ i - 1 ] <= v );
        check( 'sort_by=price_asc overrides store order (ascending price)', ascending && priceAfter.products[0]?.id !== 221,
            `first=${ priceAfter.products[0]?.id } price=${ prices[0] }` );
        await shot( page, '285-store-order-products-saved.png' );
    } else {
        await openPopup();

        // Reset L1
        await page.click( '.ns-box:has-text("重排分类与商品") button:has-text("恢复默认顺序")' );
        await page.waitForSelector( '#confirm-popup', { timeout: 30000 } );
        const confirmText = await page.locator( '#confirm-popup p' ).textContent();
        check( 'Reset confirm explains store custom order will be cleared', ( confirmText || '' ).includes( '本店该列表的自定义排序将被清除' ), confirmText );
        await page.click( '#confirm-popup .action-buttons button:first-child' );
        await page.waitForTimeout( 1500 );
        const rootAfter = await pollApi( '/api/categories/pos?fresh=store-reset', r => r.level1Categories?.[0]?.id !== 275 );
        check( 'L1 reset restores default order (275 no longer first)',
            rootAfter.level1Categories[0]?.id === 1 && rootAfter.level1Categories[0]?.id !== 275,
            `first=${ rootAfter.level1Categories[0]?.id }` );

        // Reset L2
        await page.locator( '.reorder-level1-grid button', { hasText: '日用' } ).first().click();
        await page.waitForSelector( '.reorder-level2-grid button', { timeout: 60000 } );
        await page.click( '.ns-box:has-text("重排分类与商品") button:has-text("恢复默认顺序")' );
        await page.waitForSelector( '#confirm-popup', { timeout: 30000 } );
        await page.click( '#confirm-popup .action-buttons button:first-child' );
        await page.waitForTimeout( 1500 );
        const l2After = await pollApi( '/api/categories/pos/281?fresh=store-reset', r => r.level2Categories?.[0]?.id === 282 );
        check( 'L2 reset restores default order (282 first)', l2After.level2Categories[0]?.id === 282, `first=${ l2After.level2Categories[0]?.id }` );

        // Reset products
        await page.locator( '.reorder-level2-grid button', { hasText: '日用杂项' } ).first().click();
        await page.waitForSelector( '.reorder-products-grid .cell-item', { timeout: 60000 } );
        await page.click( '.ns-box:has-text("重排分类与商品") button:has-text("恢复默认顺序")' );
        await page.waitForSelector( '#confirm-popup', { timeout: 30000 } );
        await page.click( '#confirm-popup .action-buttons button:first-child' );
        await page.waitForTimeout( 1500 );
        const prodAfter = await pollApi( '/api/categories/pos/350?fresh=store-reset', r => r.products?.[0]?.id === 211 );
        check( 'Products reset restores default order (211 first)', prodAfter.products[0]?.id === 211, `first=${ prodAfter.products[0]?.id }` );
        await shot( page, '286-store-order-after-reset.png' );
    }

    console.log( '\nSUMMARY:', results.filter( r => r.ok ).length, '/', results.length, 'PASS' );
    if ( results.some( r => ! r.ok ) ) process.exitCode = 1;
} catch ( e ) {
    console.error( 'E2E ERROR:', e );
    process.exitCode = 1;
} finally {
    await browser.close();
}
