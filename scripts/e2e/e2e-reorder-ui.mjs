import { config, launch, shot } from './lib/common.mjs';

const BASE = config.baseUrl;
const SHOTS = config.outDir;
const results = [];
const check = ( name, ok, detail = '' ) => {
    results.push( { name, ok, detail } );
    console.log( `${ ok ? 'PASS' : 'FAIL' } | ${ name }${ detail ? ' | ' + detail : '' }` );
};

const browser = await launch();
const context = await browser.newContext( { viewport: { width: 1366, height: 768 } } );
const page = await context.newPage();
const posPage = await context.newPage();
page.setDefaultTimeout( 60000 );
posPage.setDefaultTimeout( 60000 );

const get = ( p, url ) => p.evaluate( async ( target ) =>
    new Promise( ( resolve, reject ) => nsHttpClient.get( target ).subscribe( { next: resolve, error: reject } ) ), url );

const pollApi = async ( p, url, predicate, timeoutMs = 30000 ) => {
    const start = Date.now();
    let last = null;
    while ( Date.now() - start < timeoutMs ) {
        last = await get( p, url );
        if ( predicate( last ) ) return last;
        await p.waitForTimeout( 800 );
    }
    return last;
};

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

try {
    await page.goto( `${ BASE }/sign-in`, { waitUntil: 'domcontentloaded' } );
    await page.fill( '#username', config.user );
    await page.fill( '#password', config.pass );
    await page.click( 'button:has-text("登录")' );
    await page.waitForURL( '**/dashboard**', { waitUntil: 'domcontentloaded' } );

    // POS home for style comparison (category buttons + product cards)
    await posPage.goto( `${ BASE }/dashboard/pos`, { waitUntil: 'domcontentloaded' } );
    await posPage.waitForFunction( () => typeof POS !== 'undefined' && POS.options, null, { timeout: 120000 } );
    await posPage.waitForSelector( '#pos-category-tabs button', { timeout: 60000 } );
    await shot( posPage, '275-pos-home-categories.png' );
    const posCat = await posPage.evaluate( () => {
        const btn = document.querySelector( '#pos-category-tabs button' );
        const grid = document.querySelector( '#pos-category-tabs .grid' );
        return { btnClass: btn?.className, gridClass: grid?.className };
    } );
    check( 'POS home category grid is 6-column', /xl:grid-cols-6/.test( posCat.gridClass || '' ), posCat.gridClass );

    // Show POS 5-column product cards by selecting category 350 (日用 -> 日用杂项)
    await posPage.locator( '#pos-category-tabs button', { hasText: '日用' } ).first().click();
    await posPage.waitForTimeout( 600 );
    await posPage.locator( '#pos-category-tabs button', { hasText: '日用杂项' } ).first().click();
    await posPage.waitForSelector( '#pos-product-grid .cell-item', { timeout: 60000 } );
    await posPage.waitForTimeout( 400 );
    const posProd = await posPage.evaluate( () => {
        const grid = document.querySelector( '#pos-product-grid' );
        const card = document.querySelector( '#pos-product-grid .cell-item' );
        return { gridClass: grid?.className, cardClass: card?.className, cards: document.querySelectorAll( '#pos-product-grid .cell-item' ).length };
    } );
    check( 'POS home product grid is 5-column cell-item', /xl:grid-cols-5/.test( posProd.gridClass || '' ) && /h-28/.test( posProd.cardClass || '' ),
        `cards=${ posProd.cards }` );
    await shot( posPage, '276-pos-home-products.png' );

    // Open reorder popup from categories CRUD
    await page.goto( `${ BASE }/dashboard/products/categories`, { waitUntil: 'domcontentloaded' } );
    await page.waitForSelector( 'button:has(.la-hand-pointer)', { timeout: 90000 } );
    await page.click( 'button:has(.la-hand-pointer)' );
    await page.waitForSelector( '.reorder-level1-grid button', { timeout: 60000 } );
    await page.waitForTimeout( 500 );

    const popup = page.locator( '.ns-box:has-text("重排分类与商品")' );
    const box = await popup.boundingBox();
    check( 'Popup fits 1366x768 viewport', box && box.x >= 0 && box.y >= 0 && box.x + box.width <= 1366 && box.y + box.height <= 768,
        JSON.stringify( box ) );
    const styles = await page.evaluate( () => ( {
        l1: document.querySelector( '.reorder-level1-grid' )?.className,
        l2: document.querySelector( '.reorder-level2-grid' )?.className,
        catActive: document.querySelector( '.reorder-level1-grid button.active, .reorder-level1-grid .bg-blue-50' )?.className,
        catInactive: document.querySelector( '.reorder-level1-grid .border-gray-300' )?.className,
        collapse: document.querySelector( '.reorder-categories' )?.className,
    } ) );
    check( 'Category grid aligns with POS 6 columns and inactive style',
        /grid-cols-6/.test( styles.l1 || '' ) && /border-gray-300 bg-white text-gray-700/.test( styles.catInactive || '' ),
        `inactive=${ styles.catInactive }` );
    check( 'Category area collapsed to 2 rows by default', /max-h-24/.test( styles.collapse || '' ), styles.collapse );
    await shot( page, '277-reorder-ui-collapsed.png' );

    // Expand / Collapse
    await page.click( 'button:has-text("展开全部分类")' );
    await page.waitForTimeout( 200 );
    const expanded = await page.evaluate( () => ( {
        cls: document.querySelector( '.reorder-categories' )?.className,
        btn: Array.from( document.querySelectorAll( 'button' ) ).find( b => b.textContent.includes( '收起分类' ) )?.textContent.trim(),
    } ) );
    check( 'Expand shows full categories and toggle becomes Collapse',
        /max-h-\[45vh\]/.test( expanded.cls || '' ) && !! expanded.btn, expanded.cls );
    await shot( page, '278-reorder-ui-expanded.png' );
    await page.click( 'button:has-text("收起分类")' );
    await page.waitForTimeout( 200 );
    check( 'Collapse returns to 2 rows',
        /max-h-24/.test( ( await page.evaluate( () => document.querySelector( '.reorder-categories' )?.className ) ) || '' ) );

    // Select L1 日用 (281) then L2 日用杂项 (350) -> product 5-column grid
    await page.locator( '.reorder-level1-grid button', { hasText: '日用' } ).first().click();
    await page.waitForSelector( '.reorder-level2-grid button', { timeout: 60000 } );
    const activeCls = await page.evaluate( () => document.querySelector( '.reorder-level1-grid .bg-blue-50' )?.className || '' );
    check( 'Selected category uses POS active blue style', /border-blue-500 bg-blue-50 text-blue-700 font-semibold/.test( activeCls ), activeCls );
    await page.locator( '.reorder-level2-grid button', { hasText: '日用杂项' } ).first().click();
    await page.waitForSelector( '.reorder-products-grid .cell-item', { timeout: 60000 } );
    await page.waitForTimeout( 400 );
    const prodGrid = await page.evaluate( () => ( {
        grid: document.querySelector( '.reorder-products-grid' )?.className,
        cards: document.querySelectorAll( '.reorder-products-grid .cell-item' ).length,
        draggable: document.querySelectorAll( '.reorder-products-grid .ns-draggable-item[data-id]' ).length,
    } ) );
    check( 'Popup product area is POS 5-column with POS-visible cards',
        /xl:grid-cols-5/.test( prodGrid.grid || '' ) && prodGrid.cards === 39 && prodGrid.draggable === 39,
        JSON.stringify( prodGrid ) );
    await shot( page, '279-reorder-ui-products.png' );

    // Duplicate-name product swap by data-id, save, POS updates
    const before = await get( posPage, '/api/categories/pos/350' );
    const dupes = await page.evaluate( () => {
        const entries = Array.from( document.querySelectorAll( '.reorder-products-grid .ns-draggable-item' ) )
            .map( el => ( { id: Number( el.getAttribute( 'data-id' ) ), name: el.querySelector( 'h3' )?.textContent.trim() } ) );
        const counts = {};
        entries.forEach( e => counts[ e.name ] = ( counts[ e.name ] || 0 ) + 1 );
        const name = Object.keys( counts ).find( k => counts[ k ] > 1 );
        return entries.filter( e => e.name === name ).slice( 0, 2 );
    } );
    await dragSwap( page, dupes[ 1 ].id, dupes[ 0 ].id, 'products' );
    const afterIds = await page.evaluate( () => Array.from( document.querySelectorAll( '.reorder-products-grid .ns-draggable-item[data-id]' ) )
        .map( el => Number( el.getAttribute( 'data-id' ) ) ) );
    const origA = before.products.findIndex( p => p.id === dupes[ 0 ].id );
    const origB = before.products.findIndex( p => p.id === dupes[ 1 ].id );
    check( 'Duplicate-name drag swaps exact ids', afterIds[ origA ] === dupes[ 1 ].id && afterIds[ origB ] === dupes[ 0 ].id,
        `${ dupes[ 0 ].name }: ${ dupes[ 0 ].id } <-> ${ dupes[ 1 ].id }` );
    await page.click( 'button:has-text("保存排序")' );
    await page.waitForTimeout( 1200 );
    await posPage.evaluate( () => nsEvent.emit( { identifier: 'ns-pos-categories-cache-clear' } ) );
    await posPage.waitForTimeout( 800 );
    const after = await pollApi( posPage, '/api/categories/pos/350?fresh=ui',
        r => r.products?.[ origA ]?.id === dupes[ 1 ].id && r.products?.[ origB ]?.id === dupes[ 0 ].id );
    check( 'POS product order reflects saved drag', after.products[ origA ]?.id === dupes[ 1 ].id && after.products[ origB ]?.id === dupes[ 0 ].id,
        `pos[${ origA }]=${ after.products[ origA ]?.id } pos[${ origB }]=${ after.products[ origB ]?.id }` );

    // L1 category drag swap (20,21) in 6-column button grid
    await page.click( '.ns-box:has-text("重排分类与商品") button:has-text("首页")' );
    await page.waitForSelector( '.reorder-level1-grid .ns-draggable-item[data-id="21"]', { timeout: 60000 } );
    await page.click( 'button:has-text("展开全部分类")' );
    await page.waitForTimeout( 300 );
    await dragSwap( page, 21, 20, 'level1' );
    const l1Ids = await page.evaluate( () => Array.from( document.querySelectorAll( '.reorder-level1-grid .ns-draggable-item[data-id]' ) )
        .map( el => Number( el.getAttribute( 'data-id' ) ) ) );
    check( 'L1 category grid drag swaps exact ids (21 before 20 among store-private)', l1Ids.indexOf( 21 ) >= 0 && l1Ids.indexOf( 21 ) < l1Ids.indexOf( 20 ), `idx21=${ l1Ids.indexOf( 21 ) } idx20=${ l1Ids.indexOf( 20 ) }` );
    await page.click( '.ns-box:has-text("重排分类与商品") button:has-text("保存排序")' );
    await page.waitForTimeout( 1200 );
    await posPage.evaluate( () => nsEvent.emit( { identifier: 'ns-pos-categories-cache-clear' } ) );
    await posPage.waitForTimeout( 800 );
    const rootAfter = await pollApi( posPage, '/api/categories/pos?fresh=ui', r =>
        ( r.level1Categories || [] ).some( c => c.id === 21 ) &&
        ( r.level1Categories || [] ).findIndex( c => c.id === 21 ) < ( r.level1Categories || [] ).findIndex( c => c.id === 20 ) );
    const ids = ( rootAfter.level1Categories || [] ).map( c => c.id );
    check( 'POS category order reflects saved L1 drag', ids.indexOf( 21 ) >= 0 && ids.indexOf( 21 ) < ids.indexOf( 20 ),
        `idx21=${ ids.indexOf( 21 ) } idx20=${ ids.indexOf( 20 ) }` );
    await shot( page, '280-reorder-ui-after-drag.png' );

    console.log( '\nSUMMARY:', results.filter( r => r.ok ).length, '/', results.length, 'PASS' );
    if ( results.some( r => ! r.ok ) ) process.exitCode = 1;
} catch ( e ) {
    console.error( 'E2E ERROR:', e );
    process.exitCode = 1;
} finally {
    await browser.close();
}
