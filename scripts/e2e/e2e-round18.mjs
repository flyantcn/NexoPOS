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

const setCart = async ( quantity, discountType = 'none', discount = 0 ) => {
    await page.evaluate( async ( { quantity, discountType, discount } ) => {
        const data = await new Promise( ( resolve, reject ) => nsHttpClient.post( '/api/products/search', { search: '好趣味' } )
            .subscribe( { next: resolve, error: reject } ) );
        const product = Array.isArray( data ) ? data[ 0 ] : data?.data?.[ 0 ];
        if ( POS.products.getValue().length === 0 ) {
            await POS.addToCart( product, true );
        }
        const prod = POS.products.getValue()[ 0 ];
        prod.discount_type = 'none'; prod.discount = 0; prod.discount_percentage = 0;
        POS.updateProduct( prod, { quantity }, 0 );
        const order = POS.order.getValue();
        order.discount_type = discountType;
        order.discount = discount;
        order.discount_percentage = 0;
        POS.order.next( order );
        await POS.refreshCart();
    }, { quantity, discountType, discount } );
    await page.waitForTimeout( 300 );
};

const openDiscount = async ( product = false ) => {
    if ( product ) {
        await page.locator( '#pos-cart .cursor-pointer', { hasText: '折扣' } ).first().click();
    } else {
        await page.locator( '#cart-products-summary a', { hasText: /折/ } ).click();
    }
    const popup = page.locator( '.is-popup:has(#discount-popup)' ).last();
    await popup.waitFor();
    return popup;
};

const typeNumpad = async ( popup, text ) => {
    for ( const ch of text ) {
        const key = ch === '.' ? /^\.$/ : new RegExp( `^${ ch }$` );
        await popup.locator( '.ns-numpad-key', { hasText: key } ).first().click();
    }
};

const confirm = async ( popup ) => {
    await popup.locator( '.ns-numpad-key', { hasText: '确认' } ).click();
    await page.waitForFunction( () => document.querySelectorAll( '.is-popup' ).length === 0, null, { timeout: 30000 } );
    await page.waitForTimeout( 300 );
};

await page.evaluate( () => POS.changeVisibleSection( 'both' ) );
await page.locator( '#cart-products-summary' ).waitFor();
await setCart( 20 );
assert( await page.evaluate( () => Number( POS.order.getValue().total ) ) === 20, 'cart starts at 20' );

// --- 1. 9折 on 20 -> 18 ---
const popup1 = await openDiscount();
await popup1.locator( '#switch-mode button', { hasText: '百分比' } ).click();
assert( norm( await popup1.locator( '#screen' ).innerText() ).includes( '10折' ), 'percentage mode defaults to 10折 (no discount)' );
await typeNumpad( popup1, '9' );
const screen9 = norm( await popup1.locator( '#screen' ).innerText() );
log( 'SCREEN 9折:', screen9 );
assert( screen9.includes( '本次折扣 9折' ) && /优惠金额\s*-\s*CNY 2/.test( screen9 ) && screen9.includes( '折后金额 CNY 18' ), '9折 preview: 本次折扣 9折, 优惠 2, 折后 18' );
await shot( page, '222-cart-fold-9.png' );
await confirm( popup1 );
const after9 = await page.evaluate( () => {
    const o = POS.order.getValue();
    return { total: Number( o.total ), discount: Number( o.discount ), pct: Number( o.discount_percentage ), type: o.discount_type };
} );
log( 'AFTER 9折:', after9 );
assert( after9.total === 18 && after9.discount === 2 && after9.pct === 10 && after9.type === 'percentage', 'POS stores discount_percentage=10, discount=2, total=18' );
const summary9 = norm( await page.locator( '#cart-products-summary' ).innerText() );
assert( summary9.includes( '9折' ) && summary9.includes( 'CNY 2' ) && summary9.includes( 'CNY 18' ), 'summary Disc shows 9折 + 优惠 2 + Total 18' );
const summaryFit = await page.evaluate( () => { const box = document.querySelector( '#cart-products-summary' ); const total = document.querySelector( '#cart-total' ); return { scroll: box.scrollWidth, client: box.clientWidth, right: total.getBoundingClientRect().right, edge: box.getBoundingClientRect().right }; } );
log( 'SUMMARY FIT:', summaryFit );
assert( summaryFit.right <= summaryFit.edge + 1, 'cart Total fully visible in summary row' );

// --- 2. Reopen shows 9折, then 8.5折, 10折, 0.1折 ---
const popup2 = await openDiscount();
assert( norm( await popup2.locator( '#screen' ).innerText() ).includes( '本次折扣 9折' ), 'reopen restores 9折' );
await typeNumpad( popup2, '8.5' );
const screen85 = norm( await popup2.locator( '#screen' ).innerText() );
log( 'SCREEN 8.5折:', screen85 );
assert( /优惠金额\s*-\s*CNY 3/.test( screen85 ) && screen85.includes( '折后金额 CNY 17' ), '8.5折 preview: 优惠 3, 折后 17' );
await confirm( popup2 );
const after85 = await page.evaluate( () => {
    const o = POS.order.getValue();
    return { total: Number( o.total ), discount: Number( o.discount ), pct: Number( o.discount_percentage ) };
} );
log( 'AFTER 8.5折:', after85 );
assert( after85.total === 17 && after85.discount === 3 && after85.pct === 15, '8.5折 stores pct=15, discount=3, total=17' );
await shot( page, '223-cart-fold-8point5.png' );

const popup3 = await openDiscount();
await typeNumpad( popup3, '10' );
await confirm( popup3 );
const after10 = await page.evaluate( () => {
    const o = POS.order.getValue();
    return { total: Number( o.total ), discount: Number( o.discount ), pct: Number( o.discount_percentage ) };
} );
assert( after10.total === 20 && after10.discount === 0 && after10.pct === 0, '10折 restores original price with pct=0' );
assert( ! norm( await page.locator( '#cart-products-summary' ).innerText() ).includes( '10折' ), 'no 10折 shown when no discount' );

const popup4 = await openDiscount();
await typeNumpad( popup4, '0' );
const screen01 = norm( await popup4.locator( '#screen' ).innerText() );
log( 'SCREEN 0.1折:', screen01 );
assert( screen01.includes( '本次折扣 0.1折' ), '0 clamps to 0.1折 lower bound' );
await confirm( popup4 );
assert( await page.evaluate( () => Number( POS.order.getValue().discount_percentage ) ) === 99, '0.1折 stores pct=99' );

// --- 3. Product discount 9折 ---
await setCart( 20 );
const productPopup = await openDiscount( true );
await productPopup.locator( '#screen' ).waitFor();
await typeNumpad( productPopup, '9' );
const productScreen = norm( await productPopup.locator( '#screen' ).innerText() );
log( 'PRODUCT SCREEN:', productScreen );
assert( productScreen.includes( '本次折扣 9折' ), 'product discount shows 9折' );
await confirm( productPopup );
const productState = await page.evaluate( () => POS.products.getValue()[ 0 ] );
log( 'PRODUCT DISCOUNT:', productState.discount_type, productState.discount_percentage, productState.discount );
assert( productState.discount_type === 'percentage' && Number( productState.discount_percentage ) === 10, 'product stores discount_percentage=10' );
assert( norm( await page.locator( '#pos-cart' ).innerText() ).includes( '9折' ), 'product line shows 9折' );

// --- 4. Round off + 折数 interaction (base 20, 8.4折 -> 16.8 -> round off -> 16) ---
await setCart( 20, 'flat', 4.5 );
const beforeFold = await page.evaluate( () => Number( POS.order.getValue().total ) );
log( 'BASE FOR ROUND OFF:', beforeFold );
assert( beforeFold === 15.5, 'base 15.5 for round off + fold test' );
const popup5 = await openDiscount();
await popup5.locator( '#switch-mode button', { hasText: '百分比' } ).click();
await typeNumpad( popup5, '8.4' );
const roundScreen = norm( await popup5.locator( '#screen' ).innerText() );
log( 'ROUND+FOLD SCREEN:', roundScreen );
assert( roundScreen.includes( '本次折扣 8.4折' ) && roundScreen.includes( '折后金额 CNY 16.8' ), '8.4折 on 20 shows 16.8 before round off' );
await popup5.locator( '#round-off button' ).click();
assert( norm( await popup5.locator( '#round-off button' ).innerText() ).includes( '取消抹零' ), 'round off toggles to 取消抹零' );
assert( norm( await popup5.locator( '#screen' ).innerText() ).includes( '折后金额 CNY 16' ), 'round off preview becomes 16' );
await confirm( popup5 );
const afterRound = await page.evaluate( () => {
    const o = POS.order.getValue();
    return { total: Number( o.total ), discount: Number( o.discount ), applied: o.round_off_applied };
} );
log( 'AFTER ROUND+FOLD:', afterRound );
assert( afterRound.total === 16 && afterRound.discount === 4 && afterRound.applied === true, 'round off on 8.4折 submits flat discount 4 and total 16' );
const popup6 = await openDiscount();
assert( norm( await popup6.locator( '#round-off button' ).innerText() ).includes( '取消抹零' ), 'reopen after round off shows 取消抹零' );
await popup6.locator( '#round-off button' ).click();
const restoredScreen = norm( await popup6.locator( '#screen' ).innerText() );
log( 'CANCEL ROUND RESTORE:', restoredScreen );
assert( restoredScreen.includes( '本次折扣 8.4折' ) && restoredScreen.includes( '折后金额 CNY 16.8' ), 'cancel round off restores 8.4折 and 16.8' );
await confirm( popup6 );
const restoredOrder = await page.evaluate( () => {
    const o = POS.order.getValue();
    return { total: Number( o.total ), discount: Number( o.discount ), pct: Number( o.discount_percentage ) };
} );
assert( restoredOrder.pct === 16 && Math.abs( restoredOrder.discount - 3.2 ) < 0.001 && Math.abs( restoredOrder.total - 16.8 ) < 0.001, 'confirm restores percentage 16% off and total 16.8' );

// --- 5. History order detail still shows discount percentage (unchanged) ---
await page.evaluate( () => POS.changeVisibleSection( 'both' ) );
await page.locator( '#orders-button' ).click();
const ordersPopup = page.locator( '.is-popup:has(#pending-order-info)' ).last();
await ordersPopup.waitFor();
await ordersPopup.getByText( '历史订单', { exact: true } ).click();
await ordersPopup.locator( '#history-order-details' ).waitFor();
await ordersPopup.locator( '[data-order-id]' ).first().click();
await page.waitForTimeout( 600 );
const paymentLabel = norm( await ordersPopup.locator( '#history-order-details' ).innerText() );
log( 'HISTORY DETAILS:', paymentLabel.slice( 0, 200 ) );
assert( ! /[0-9.]+折/.test( paymentLabel ), 'history order details unchanged (no fold rate text)' );
await shot( page, '224-history-unchanged.png' );
await ordersPopup.locator( '.ns-close-button' ).first().click();

await page.evaluate( async ( snapshot ) => {
    POS.buildProducts( snapshot.products );
    POS.buildOrder( snapshot.order );
    await POS.refreshCart();
}, originalCart );

await browser.close();
log( 'ROUND 18 E2E ASSERTIONS PASSED' );
