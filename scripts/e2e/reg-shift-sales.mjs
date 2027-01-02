import { config, launch, shot } from './lib/common.mjs';
import { writeFileSync } from 'node:fs';
import path from 'node:path';

const base = config.baseUrl;
const log = ( ...a ) => console.log( ...a );
const assert = ( c, m ) => { if ( ! c ) throw new Error( 'ASSERT FAILED: ' + m ); log( 'PASS:', m ); };
const norm = ( s ) => String( s || '' ).replace( /\s+/g, ' ' ).trim();

const browser = await launch();
const page = await browser.newPage( { viewport: { width: 1366, height: 768 } } );
page.setDefaultTimeout( 90000 );
const pageErrors = [];
page.on( 'pageerror', e => pageErrors.push( e.message.slice( 0, 200 ) ) );

const key = ( text ) => page.locator( '#payment-numpad > div' ).first().getByText( text, { exact: true } ).first();
const tapConfirm = () => page.locator( '#payment-numpad' ).getByText( /加入明细|完成收款|确定收款/ ).first().click();
const method = ( label ) => page.locator( '#payment-methods button' ).filter( { hasText: label } ).first();
const cells = () => page.locator( '#payment-method-cells .ns-payment-method-cell' );
const setAmount = async ( text ) => {
    const bs = page.locator( '#payment-numpad .la-backspace' ).first();
    for ( let i = 0; i < 10; i++ ) await bs.click().catch( () => {} );
    for ( const ch of String( text ) ) {
        await key( ch ).click();
    }
};
const waitCartEmpty = () => page.waitForFunction( () => POS.products.getValue().length === 0 && Number( POS.order.getValue().total ) === 0, null, { timeout: 60000 } );
const addByBarcode = async ( code, expectIncrease ) => {
    const before = await page.evaluate( () => Number( POS.order.getValue().total ) );
    const bar = page.locator( 'input[aria-label="条码"]' ).last();
    await bar.click();
    await bar.fill( code );
    await bar.press( 'Enter' );
    for ( let i = 0; i < 20; i++ ) {
        await page.waitForTimeout( 500 );
        const now = await page.evaluate( () => Number( POS.order.getValue().total ) );
        if ( Math.abs( now - before ) > 0.001 ) return now;
    }
    throw new Error( 'barcode did not add product: ' + code );
};

try {
    // Login robustly
    await page.goto( base + '/sign-in', { waitUntil: 'domcontentloaded' } );
    await page.waitForSelector( '#username' );
    await page.fill( '#username', config.user );
    await page.fill( '#password', config.pass );
    await page.click( 'button:has-text("登录")' );
    for ( let i = 0; i < 60 && ! page.url().includes( '/dashboard' ); i++ ) await page.waitForTimeout( 1000 );
    await page.goto( base + '/dashboard/pos', { waitUntil: 'domcontentloaded' } );
    await page.waitForFunction( () => typeof POS !== 'undefined', null, { timeout: 120000 } );
    await page.waitForFunction( () => {
        if ( typeof POS === 'undefined' ) return false;
        if ( POS.get( 'register' )?.id ) return true;
        return !! document.querySelector( '#ns-pos-cash-registers-popup' );
    }, null, { timeout: 60000 } );
    await page.waitForTimeout( 500 );

    // Close baseline open shift if present
    const hadOpenRegister = await page.evaluate( () => !! POS.get( 'register' )?.id );
    if ( hadOpenRegister ) {
        await page.getByText( '菜单', { exact: true } ).first().click();
        await page.getByText( '交接班', { exact: true } ).first().click();
        const baselineShift = page.locator( '.is-popup:has(#shift-account-balances)' );
        await baselineShift.waitFor( { timeout: 30000 } );
        await baselineShift.getByText( '交接班（关班）', { exact: true } ).click();
        await page.waitForTimeout( 1000 );
        const baselineClose = page.locator( '.is-popup' ).last();
        await baselineClose.locator( '#opening-account-balances' ).waitFor( { timeout: 30000 } );
        await baselineClose.locator( '#register-amount-numpad .ns-numpad-key' ).last().click();
        await page.waitForTimeout( 500 );
        await page.locator( '.is-popup' ).last().getByText( '是', { exact: true } ).first().click();
        await page.waitForTimeout( 3000 );
        log( 'BASELINE SHIFT CLOSED' );
        await page.goto( base + '/dashboard/pos', { waitUntil: 'domcontentloaded' } );
        await page.waitForTimeout( 2500 );
    }

    // --- Opening shift with per-account opening balances ---
    const guide = page.locator( '#ns-pos-cash-registers-popup:visible' );
    await guide.waitFor( { timeout: 120000 } );
    await guide.getByText( '安卓收银机' ).first().click();
    const open = page.locator( '.is-popup' ).last();
    await open.locator( '#opening-account-balances' ).waitFor( { timeout: 30000 } );
    const typeOn = async ( popup, value ) => {
        for ( const ch of String( value ) ) {
            await popup.locator( '#register-amount-numpad .ns-numpad-key' ).filter( { hasText: new RegExp( '^' + ( ch === '.' ? '\\.' : ch ) + '$' ) } ).first().click();
        }
    };
    await open.locator( '#opening-account-4' ).click();
    await typeOn( open, '100' );
    await open.locator( '#opening-account-25' ).click();
    await typeOn( open, '50' );
    await open.locator( '#opening-account-26' ).click();
    await typeOn( open, '25' );
    const openSummary = norm( await open.locator( '#opening-total-display' ).innerText() );
    assert( openSummary.includes( '175' ), 'opening total 175 (100 + 50 + 25): ' + openSummary );
    await shot( page, '302-reg-opening-accounts.png' );
    await open.locator( '#register-amount-numpad .ns-numpad-key' ).last().click();
    await page.waitForTimeout( 500 );
    await page.locator( '.is-popup' ).last().getByText( '是', { exact: true } ).first().click();
    await page.waitForFunction( () => typeof POS !== 'undefined' && POS.get( 'register' )?.id === 8, null, { timeout: 120000 } );
    await page.waitForTimeout( 800 );
    const popupCountAfterOpen = await page.locator( '.is-popup' ).count();
    assert( popupCountAfterOpen === 0, 'no stray cash register options popup after opening shift' );
    log( 'REGISTER OPENED:', JSON.stringify( await page.evaluate( () => ( { id: POS.get( 'register' )?.id, name: POS.get( 'register' )?.name, balance: POS.get( 'register' )?.balance } ) ) ) );

    const orderIds = [];

    // --- 1) Non-combined single payment (cash exact) ---
    let total = await addByBarcode( 't693665816605-115', 5 );
    assert( Math.abs( total - 5 ) < 0.001, 'barcode added product total=5' );
    await page.click( '#pay-button' );
    await page.locator( '#ns-payment-popup' ).waitFor( { timeout: 30000 } );
    await page.waitForTimeout( 500 );
    assert( await page.locator( '#payment-amount-input' ).count() === 0, 'non-combined hides amount input bar' );
    const payHead = norm( await page.locator( '#ns-payment-popup' ).innerText() );
    assert( payHead.includes( '导购' ) && payHead.includes( 'ssg105' ), 'payment popup shows salesperson dropdown ssg105' );
    assert( payHead.includes( '打印小票' ), 'payment popup shows print receipt checkbox' );
    assert( ( await page.locator( '#ns-payment-popup input[type=checkbox]' ).count() ) >= 1, 'print receipt checkbox present' );
    const cartTop = norm( await page.locator( '#pos-app' ).innerText() );
    assert( cartTop.includes( '备注' ) && cartTop.includes( '优惠券' ), 'cart toolbar shows note and coupon entries' );
    await method( '现金' ).click();
    await page.waitForTimeout( 200 );
    const [resp1] = await Promise.all( [
        page.waitForResponse( r => r.url().endsWith( '/api/orders' ) && r.request().method() === 'POST', { timeout: 60000 } ),
        tapConfirm(),
    ] );
    const body1 = await resp1.json();
    assert( body1.status === 'success' && body1.data?.order?.id, 'single cash order submitted: ' + JSON.stringify( body1 ).slice( 0, 160 ) );
    orderIds.push( { label: 'single-cash', id: body1.data.order.id } );
    await page.locator( '#ns-payment-popup' ).waitFor( { state: 'detached', timeout: 30000 } );
    await waitCartEmpty();
    log( 'ORDER 1 single cash id=' + body1.data.order.id );
    await shot( page, '303-after-single-cash.png' );

    // --- 2) Cross-account change: total 10, pay cash 20, change 10 via WeChat ---
    await addByBarcode( 't693665816605-115', 5 );
    total = await addByBarcode( 't693665816605-115', 10 );
    assert( Math.abs( total - 10 ) < 0.001, 'second cart total=10' );
    await page.click( '#pay-button' );
    await page.locator( '#ns-payment-popup' ).waitFor( { timeout: 30000 } );
    await page.waitForTimeout( 500 );
    await method( '现金' ).click();
    await setAmount( '20' );
    await page.waitForTimeout( 400 );
    const status = norm( await page.locator( '#payment-status-display' ).innerText() );
    assert( /找零/.test( status ) && status.includes( '10' ), 'overpay cash 20 shows change 10: ' + status );
    assert( await page.locator( '#change-method-selector' ).count() === 1, 'change method selector visible' );
    const changeText = norm( await page.locator( '#change-method-selector' ).innerText() );
    assert( changeText.includes( '现金' ) && changeText.includes( '微信' ) && changeText.includes( '支付宝' ), 'change methods include cash/wechat/alipay: ' + changeText );
    await page.locator( '#change-method-selector button' ).filter( { hasText: '微信' } ).click();
    await page.waitForTimeout( 200 );
    await shot( page, '304-cross-account-change.png' );
    const [resp2] = await Promise.all( [
        page.waitForResponse( r => r.url().endsWith( '/api/orders' ) && r.request().method() === 'POST', { timeout: 60000 } ),
        tapConfirm(),
    ] );
    const body2 = await resp2.json();
    assert( body2.status === 'success' && body2.data?.order?.id, 'cross-account change order submitted' );
    orderIds.push( { label: 'cross-change', id: body2.data.order.id } );
    await page.locator( '#ns-payment-popup' ).waitFor( { state: 'detached', timeout: 30000 } );
    await waitCartEmpty();
    log( 'ORDER 2 cross change id=' + body2.data.order.id );

    // --- 3) Combined payment: cash 4 + UnionPay 6 on total 10, edit cell, delete cell, re-add, finish ---
    await addByBarcode( 't693665816605-115', 5 );
    total = await addByBarcode( 't693665816605-115', 10 );
    assert( Math.abs( total - 10 ) < 0.001, 'third cart total=10' );
    await page.click( '#pay-button' );
    await page.locator( '#ns-payment-popup' ).waitFor( { timeout: 30000 } );
    await page.waitForTimeout( 500 );
    await page.locator( '#payment-methods input[type=checkbox]' ).check();
    assert( await page.locator( '#payment-amount-input' ).count() === 1, 'combined mode shows amount input bar' );
    await method( '现金' ).click();
    await setAmount( '4' );
    await tapConfirm();
    await page.waitForTimeout( 400 );
    assert( await cells().count() === 1, 'combined first cell cash 4' );
    await method( '银联卡' ).click();
    await setAmount( '6' );
    await tapConfirm();
    await page.waitForTimeout( 400 );
    assert( await cells().count() === 2, 'combined has 2 method cells' );
    const cellsText = norm( await page.locator( '#payment-method-cells' ).innerText() );
    assert( cellsText.includes( '现金' ) && cellsText.includes( '银联卡' ), 'cells show cash and UnionPay: ' + cellsText );
    assert( ( await page.locator( '#payment-status-display' ).innerText() ).includes( '已付清' ), 'combined fully paid status' );
    await cells().filter( { hasText: '现金' } ).first().click();
    await page.waitForTimeout( 300 );
    assert( ( await page.locator( '#payment-amount-input' ).innerText() ).includes( '4' ), 'click cell edits its amount (4)' );
    await shot( page, '305-combined-split-edit.png' );
    await cells().filter( { hasText: '银联卡' } ).first().locator( 'button[title="删除此笔付款"]' ).click();
    await page.waitForTimeout( 400 );
    assert( await cells().count() === 0, 'deleting UnionPay after edit leaves no payment cells' );
    assert( ( await page.locator( '#payment-status-display' ).innerText() ).includes( '10' ), 'remaining recalculated to 10 after cell delete' );
    await method( '现金' ).click();
    await setAmount( '10' );
    await tapConfirm();
    await page.waitForTimeout( 400 );
    assert( await cells().count() === 1, 're-added single cash cell 10' );
    assert( ( await page.locator( '#payment-method-cells' ).innerText() ).includes( '现金' ), 'single cash cell shows 现金' );
    assert( ( await page.locator( '#payment-status-display' ).innerText() ).includes( '已付清' ), 'combined fully paid before finishing' );
    const [resp3] = await Promise.all( [
        page.waitForResponse( r => r.url().endsWith( '/api/orders' ) && r.request().method() === 'POST', { timeout: 60000 } ),
        tapConfirm(),
    ] );
    const body3 = await resp3.json();
    assert( body3.status === 'success' && body3.data?.order?.id, 'combined payment order submitted' );
    orderIds.push( { label: 'combined-cash-unionpay', id: body3.data.order.id } );
    await page.locator( '#ns-payment-popup' ).waitFor( { state: 'detached', timeout: 30000 } );
    await waitCartEmpty();
    log( 'ORDER 3 combined id=' + body3.data.order.id );

    // Wait for register history/account balances to settle (async posting)
    let settled = null;
    const settleStart = Date.now();
    while ( Date.now() - settleStart < 120000 ) {
        settled = await page.evaluate( async () => {
            const res = await fetch( '/api/cash-registers/8', { headers: { Accept: 'application/json' } } );
            if ( ! res.ok ) return { ok: false, status: res.status };
            const body = await res.json();
            const reg = body?.register || body?.data || body;
            return { ok: true, reg };
        } );
        const balances = settled?.reg?.account_balances || [];
        const cash = balances.find( b => b.name === '现金' )?.balance;
        const wechat = balances.find( b => b.name === '微信' )?.balance;
        if ( Number( cash ) === 135 && Number( wechat ) === 40 ) break;
        await page.waitForTimeout( 2000 );
    }
    const cashB = ( settled?.reg?.account_balances || [] ).find( b => b.name === '现金' )?.balance;
    const wechatB = ( settled?.reg?.account_balances || [] ).find( b => b.name === '微信' )?.balance;
    log( 'BALANCES SETTLED after ms=' + ( Date.now() - settleStart ) + ' cash=' + cashB + ' wechat=' + wechatB + ' register_balance=' + settled?.reg?.balance );
    assert( Number( cashB ) === 135, 'API cash account balance settles to 135: ' + cashB );
    assert( Number( wechatB ) === 40, 'API wechat account balance settles to 40: ' + wechatB );

    // --- 4) Shift summary / handover popup balances ---
    await page.getByText( '菜单', { exact: true } ).first().click();
    await page.getByText( '交接班', { exact: true } ).first().click();
    const shift = page.locator( '.is-popup:has(#shift-account-balances)' );
    await shift.waitFor( { timeout: 30000 } );
    const shiftText = norm( await shift.innerText() );
    log( 'SHIFT SUMMARY:', shiftText.slice( 0, 500 ) );
    assert( shiftText.includes( '总余额' ) && shiftText.includes( '各账户余额' ), 'handover popup shows account balances' );
    userCheck: {
        // Expected: cash 100 + 5 + 20 + 10 = 135; wechat 50 - 10 = 40; alipay 25
        assert( shiftText.includes( '现金' ) && shiftText.includes( '135' ), 'handover cash balance reflects opening 100 + 5 + 20 + 10 = 135' );
        assert( shiftText.includes( '微信' ) && shiftText.includes( '40' ), 'handover wechat balance reflects opening 50 - 10 change = 40' );
        assert( shiftText.includes( '支付宝' ) && shiftText.includes( '25' ), 'handover alipay balance 25' );
        assert( shiftText.includes( '200' ), 'handover total 200 (135 + 40 + 25)' );
    }
    await shot( page, '306-shift-summary.png' );

    // Close shift with counted balances equal to expected (difference 0)
    await shift.getByText( '交接班（关班）', { exact: true } ).click();
    await page.waitForTimeout( 1200 );
    const close = page.locator( '.is-popup' ).last();
    await close.locator( '#opening-account-balances' ).waitFor( { timeout: 30000 } );
    const closeText = norm( await close.innerText() );
    assert( closeText.includes( '总余额' ), 'close popup shows total balance' );
    await shot( page, '307-close-popup.png' );
    await close.locator( '#register-amount-numpad .ns-numpad-key' ).last().click();
    await page.waitForTimeout( 500 );
    await page.locator( '.is-popup' ).last().getByText( '是', { exact: true } ).first().click();
    await page.waitForTimeout( 2500 );
    const used = await page.evaluate( async () => {
        const res = await fetch( '/api/cash-registers/used', { headers: { Accept: 'application/json' } } );
        return { status: res.status, body: await res.text() };
    } );
    assert( used.status >= 400 || ! /安卓收银机/.test( used.body ) || used.status === 204, 'register 8 closed after handover/close: ' + used.status );
    log( 'CLOSE RESPONSE STATUS:', used.status );

    writeFileSync( path.join( config.outDir, 'reg-shift-orders.json' ), JSON.stringify( orderIds, null, 2 ) );
    assert( pageErrors.length === 0, 'no page errors during shift flow: ' + pageErrors.join( ' | ' ) );
    log( 'SHIFT OPEN + SALES + PAYMENTS + CLOSE E2E PASSED' );
} catch ( e ) {
    await shot( page, '308-shift-fail.png' ).catch( () => {} );
    throw e;
} finally {
    await browser.close();
}
