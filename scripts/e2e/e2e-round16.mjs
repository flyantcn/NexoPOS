import { config, launch, shot } from './lib/common.mjs';

const base = config.baseUrl;
const log = ( ...a ) => console.log( ...a );
const assert = ( condition, message ) => {
    if ( ! condition ) throw new Error( 'ASSERT FAILED: ' + message );
    log( 'PASS:', message );
};
const norm = ( value ) => String( value || '' ).replace( /\s+/g, ' ' ).trim();

const browser = await launch();
const page = await browser.newPage( { viewport: { width: 1366, height: 768 } } );
page.setDefaultTimeout( 60000 );

await page.goto( base + '/sign-in', { waitUntil: 'domcontentloaded' } );
await page.fill( '#username', config.user );
await page.fill( '#password', config.pass );
await page.click( 'button:has-text("登录")' );
await page.waitForURL( '**/dashboard**', { waitUntil: 'domcontentloaded' } );
await page.goto( base + '/dashboard/pos', { waitUntil: 'domcontentloaded' } );
await page.waitForFunction( () => typeof POS !== 'undefined' && typeof POS.userCan === 'function', null, { timeout: 120000 } );
await page.waitForFunction( () => POS.settings.getValue()?.register?.id, null, { timeout: 120000 } );
await page.evaluate( () => {
    document.querySelectorAll( '.is-popup' ).forEach( el => el.remove() );
    nsState.setState( { popups: [] } );
} );
await page.waitForTimeout( 500 );

const originalCart = await page.evaluate( () => ( {
    products: JSON.parse( JSON.stringify( POS.products.getValue() ) ),
    order: JSON.parse( JSON.stringify( POS.order.getValue() ) ),
} ) );

await page.evaluate( () => POS.changeVisibleSection( 'both' ) );
await page.locator( '#cart-products-summary' ).waitFor();
await page.evaluate( async () => {
    const data = await new Promise( ( resolve, reject ) => nsHttpClient.post( '/api/products/search', { search: '好趣味' } )
        .subscribe( { next: resolve, error: reject } ) );
    const product = Array.isArray( data ) ? data[ 0 ] : data?.data?.[ 0 ];
    await POS.addToCart( product, true );
    POS.updateProduct( POS.products.getValue()[ 0 ], { quantity: 20 }, 0 );
    await POS.updateCart( POS.order.getValue(), { discount_type: 'flat', discount: 4.5, discount_percentage: undefined } );
} );
await page.waitForTimeout( 500 );
const initial = await page.evaluate( () => {
    const o = POS.order.getValue();
    return { total: Number( o.total ), discount: Number( o.discount ) };
} );
log( 'INITIAL CART:', initial );
assert( initial.total === 15.5 && initial.discount === 4.5, 'cart starts at 15.5 with flat discount 4.5' );

const openDiscount = async () => {
    await page.locator( '#cart-products-summary a', { hasText: '折扣' } ).click();
    const popup = page.locator( '.is-popup:has(#discount-popup)' ).last();
    await popup.waitFor();
    return popup;
};

const popup1 = await openDiscount();
const btn1 = popup1.locator( '#round-off button' );
const screen1 = async () => norm( await popup1.locator( '#screen' ).innerText() );
assert( norm( await btn1.innerText() ).includes( '抹零' ) && ! norm( await btn1.innerText() ).includes( '取消抹零' ), 'initial button says 抹零' );
log( 'INITIAL SCREEN:', await screen1(), 'BTN:', norm( await btn1.innerText() ) );
assert( ( await screen1() ).includes( '15.5' ), 'initial after-discount 15.5' );
await btn1.click();
await page.waitForTimeout( 200 );
assert( await popup1.count() === 1, 'popup stays open after clicking 抹零' );
assert( norm( await btn1.innerText() ).includes( '取消抹零' ), 'button switches to 取消抹零' );
assert( ( await screen1() ).includes( '15' ) && ! ( await screen1() ).includes( '15.5' ), 'after-discount preview becomes integer 15' );
await shot( page, '218-round-off-toggle.png' );

await popup1.locator( '.ns-numpad-key', { hasText: '确认' } ).click();
await page.waitForFunction( () => document.querySelectorAll( '.is-popup' ).length === 0, null, { timeout: 30000 } );
await page.waitForTimeout( 400 );
const afterConfirm = await page.evaluate( () => {
    const o = POS.order.getValue();
    return { total: Number( o.total ), discount: Number( o.discount ), applied: o.round_off_applied, amount: o.round_off_amount };
} );
log( 'AFTER CONFIRM:', afterConfirm );
assert( afterConfirm.total === 15 && afterConfirm.discount === 5, 'POS shows 15 with cumulative discount 5' );
assert( afterConfirm.applied === true && afterConfirm.amount === 0.5, 'round off session marker stored on POS.order' );

const popup2 = await openDiscount();
const btn2 = popup2.locator( '#round-off button' );
const screen2 = norm( await popup2.locator( '#screen' ).innerText() );
log( 'REOPEN SCREEN:', screen2, 'BTN:', norm( await btn2.innerText() ) );
assert( norm( await btn2.innerText() ).includes( '取消抹零' ), 'reopened popup shows 取消抹零' );
assert( await btn2.isEnabled(), 'cancel round off button enabled' );
assert( screen2.includes( '15' ) && ! screen2.includes( '15.5' ), 'reopened preview shows integer 15' );
await shot( page, '219-round-off-reopen.png' );

await btn2.click();
await page.waitForTimeout( 200 );
const screen2Cancel = norm( await popup2.locator( '#screen' ).innerText() );
log( 'AFTER CANCEL SCREEN:', screen2Cancel, 'BTN:', norm( await btn2.innerText() ) );
assert( norm( await btn2.innerText() ).includes( '抹零' ) && ! norm( await btn2.innerText() ).includes( '取消抹零' ), 'button switches back to 抹零' );
assert( screen2Cancel.includes( '15.5' ), 'preview restores 15.5 after cancel' );

await popup2.locator( '.ns-numpad-key', { hasText: '确认' } ).click();
await page.waitForFunction( () => document.querySelectorAll( '.is-popup' ).length === 0, null, { timeout: 30000 } );
await page.waitForTimeout( 400 );
const restored = await page.evaluate( () => {
    const o = POS.order.getValue();
    return { total: Number( o.total ), discount: Number( o.discount ), applied: o.round_off_applied };
} );
log( 'RESTORED:', restored );
assert( restored.total === 15.5 && restored.discount === 4.5, 'POS shows 15.5 with original discount 4.5 restored' );
assert( restored.applied === false, 'round off marker cleared after cancel+confirm' );
await shot( page, '220-round-off-cancelled.png' );

await page.evaluate( async ( snapshot ) => {
    POS.buildProducts( snapshot.products );
    POS.buildOrder( snapshot.order );
    await POS.refreshCart();
}, originalCart );

await browser.close();
log( 'ROUND 16 E2E ASSERTIONS PASSED' );
