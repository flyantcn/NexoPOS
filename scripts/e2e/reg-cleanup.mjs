import { config, launch, shot } from './lib/common.mjs';
import { execSync } from 'node:child_process';

const base = config.baseUrl;
const log = ( ...a ) => console.log( ...a );
const assert = ( condition, message ) => {
    if ( ! condition ) throw new Error( 'ASSERT FAILED: ' + message );
    log( 'PASS:', message );
};
const norm = ( value ) => String( value || '' ).replace( /\s+/g, ' ' ).trim();

execSync( `${config.e2eDir}/category-cleanup-e2e-db.sh backup`, { stdio: 'inherit' } );

const browser = await launch();
const ctx = await browser.newContext( { viewport: { width: 1366, height: 768 } } );
const page = await ctx.newPage();
page.setDefaultTimeout( 120000 );
const pageErrors = [];
const consoleErrors = [];
page.on( 'pageerror', err => pageErrors.push( String( err ) ) );
page.on( 'console', msg => { if ( msg.type() === 'error' ) consoleErrors.push( msg.text() ); } );

const api = ( url, data = {} ) => page.evaluate( async ( { url, data } ) => {
    return await new Promise( resolve => nsHttpClient.post( url, data ).subscribe( { next: resolve, error: resolve } ) );
}, { url, data } );

const analyze = () => api( '/api/products/categories/cleanup/analyze' );

const waitForClosed = async () => {
    await page.waitForFunction( () => document.querySelectorAll( '.is-popup' ).length === 0 && ! document.querySelector( '#category-cleanup-popup' ), null, { timeout: 15000 } );
};

const openPopup = async () => {
    await page.locator( '.la-broom' ).first().click();
    await page.waitForSelector( '#category-cleanup-popup', { timeout: 60000 } );
    await page.waitForFunction( () => ( document.querySelector( '#cleanup-list tbody' )?.innerText || '' ).includes( '默认分类' ), null, { timeout: 60000 } );
    await page.waitForTimeout( 400 );
};

const clearSelection = async () => {
    for ( let i = 0; i < 120; i++ ) {
        const checked = page.locator( '#category-cleanup-popup #cleanup-list input.cleanup-check:checked' );
        if ( await checked.count() === 0 ) break;
        await checked.first().uncheck();
    }
    assert( await page.locator( '#category-cleanup-popup #cleanup-list input.cleanup-check:checked' ).count() === 0, 'selection cleared' );
};

try {
    await page.goto( base + '/sign-in', { waitUntil: 'domcontentloaded' } );
    await page.waitForSelector( '#username', { timeout: 60000 } );
    await page.fill( '#username', config.user );
    await page.fill( '#password', config.pass );
    await page.click( 'button:has-text("登录")' );
    for ( let i = 0; i < 60 && ! page.url().includes( '/dashboard' ); i++ ) {
        await page.waitForTimeout( 1000 );
    }
    if ( ! page.url().includes( '/dashboard' ) ) {
        log( 'LOGIN URL AFTER CLICK:', page.url() );
        await page.goto( base + '/dashboard', { waitUntil: 'domcontentloaded' } );
        await page.waitForTimeout( 1500 );
    }
    log( 'AFTER LOGIN URL:', page.url() );
    await page.goto( base + '/dashboard/products/categories', { waitUntil: 'domcontentloaded' } );
    log( 'CATEGORIES URL:', page.url() );
    await page.waitForFunction( () => typeof nsHttpClient !== 'undefined' && typeof Popup !== 'undefined', null, { timeout: 120000 } );

    const analysisBefore = await analyze();
    const summary = analysisBefore?.data?.summary;
    const items = analysisBefore?.data?.items || [];
    log( 'ANALYZE SUMMARY:', JSON.stringify( summary ) );
    assert( summary.total >= 140, 'pre-E2E visible total=' + summary.total );
    assert( summary.platform === 61, 'all null-store categories (legacy 1-10 + 268-318 = 61) are platform locked' );
    assert( summary.cleanable === 4 && summary.empty === 4 && summary.noise_empty === 0, '4 seeded empty store-private categories are cleanable' );
    const legacyItems = items.filter( i => i.id <= 10 );
    assert( legacyItems.length > 0 && legacyItems.every( i => i.analysis_kind === 'platform' && i.can_disable === false && i.can_delete === false ), 'legacy null-store categories 1-10 are platform locked' );
    const stdItems = items.filter( i => i.id >= 268 && i.id <= 318 );
    assert( stdItems.every( i => i.analysis_kind === 'platform' && i.can_disable === false && i.can_delete === false ), 'platform 268-318 all locked' );

    // 1. Open popup: layout and style checks
    await openPopup();
    const style = await page.evaluate( () => {
        const root = document.querySelector( '#category-cleanup-popup' );
        const cs = getComputedStyle( root );
        const rect = root.getBoundingClientRect();
        const list = document.querySelector( '#cleanup-list' );
        const footer = root.querySelector( '.ns-box-footer' );
        const header = root.querySelector( '.ns-box-header' );
        const execute = document.querySelector( '#cleanup-execute' );
        return {
            boxClass: root.classList.contains( 'ns-box' ),
            bg: cs.backgroundColor,
            radius: cs.borderTopLeftRadius,
            border: cs.borderTopWidth,
            rect: { x: Math.round( rect.x ), y: Math.round( rect.y ), w: Math.round( rect.width ), h: Math.round( rect.height ), right: Math.round( rect.right ), bottom: Math.round( rect.bottom ) },
            vw: window.innerWidth,
            vh: window.innerHeight,
            hasHeader: !! header,
            hasBody: !! root.querySelector( '.ns-box-body' ),
            hasFooter: !! footer,
            hasCloseBtn: !! root.querySelector( '.ns-close-button' ),
            headerText: header ? header.innerText.replace( /\s+/g, ' ' ).trim() : '',
            listH: Math.round( list.getBoundingClientRect().height ),
            footerBottom: Math.round( footer.getBoundingClientRect().bottom ),
            executeRect: ( () => { const r = execute.getBoundingClientRect(); return { x: r.x, y: r.y, w: r.width, h: r.height, bottom: r.bottom }; } )(),
            modeNote: document.querySelector( '#cleanup-mode-note' )?.innerText.replace( /\s+/g, ' ' ).trim(),
            checkedIds: Array.from( root.querySelectorAll( '#cleanup-list input.cleanup-check:checked' ) ).map( n => Number( n.value ) ),
            disabledPlatform: Array.from( root.querySelectorAll( '#cleanup-list input.cleanup-check:disabled' ) ).map( n => Number( n.value ) ),
            disableRadioChecked: document.querySelector( '#cleanup-action-disable' )?.checked,
            deleteRadioChecked: document.querySelector( '#cleanup-action-delete' )?.checked,
            deleteDisabled: document.querySelector( '#cleanup-action-delete' )?.disabled,
            selectedCount: document.querySelector( '#cleanup-selected-count' )?.innerText.replace( /\s+/g, ' ' ).trim(),
            executeLabel: document.querySelector( '#cleanup-execute' )?.innerText.replace( /\s+/g, ' ' ).trim(),
            deleteHint: document.querySelector( '#cleanup-delete-hint' )?.innerText.replace( /\s+/g, ' ' ).trim(),
        };
    } );
    log( 'STYLE/STATE:', JSON.stringify( style, null, 1 ) );
    assert( style.boxClass, 'root uses ns-box theme class' );
    assert( style.bg !== 'rgba(0, 0, 0, 0)' && style.bg !== 'transparent', 'popup has solid background' );
    assert( style.radius !== '0px', 'popup has rounded corners' );
    assert( style.border !== '0px', 'popup has border' );
    assert( style.hasHeader && style.hasBody && style.hasFooter && style.hasCloseBtn, 'ns-box-header/body/footer/ns-close-button all present' );
    assert( style.headerText.includes( '分类清理' ), 'header title visible' );
    assert( style.rect.x >= 0 && style.rect.y >= 0 && style.rect.right <= 1366 && style.rect.bottom <= 768, `popup fits 1366x768 viewport (${JSON.stringify( style.rect )})` );
    assert( style.rect.w >= 700, `popup has proper width (${style.rect.w})` );
    assert( style.footerBottom <= 768 && style.executeRect.bottom <= 768, 'footer and execute button fully visible' );
    assert( style.listH >= 100, 'category list has usable height' );
    assert( style.modeNote.includes( '默认仅停用分类' ), 'mode note explains disable by default' );
    assert( style.disableRadioChecked === true && style.deleteRadioChecked === false, 'default action is disable' );
    assert( style.checkedIds.every( id => ! ( id <= 10 || ( id >= 268 && id <= 318 ) ) ), 'default selection excludes platform/legacy null-store categories' );
    assert( style.disabledPlatform.includes( 1 ) && style.disabledPlatform.includes( 7 ) && style.disabledPlatform.includes( 9 ) && style.disabledPlatform.includes( 268 ) && style.disabledPlatform.includes( 281 ), 'legacy 1/7/9 and platform 268/281 checkboxes disabled' );
    assert( style.executeLabel.includes( '停用所选' ), `execute button clearly says disable (${style.executeLabel})` );
    await shot( page, '340-cleanup-fixed.png' );

    // 2. Close via ESC
    await page.keyboard.press( 'Escape' );
    await waitForClosed();
    log( 'PASS: popup closes with ESC' );

    // 3. Close via header ns-close-button
    await openPopup();
    await page.locator( '#category-cleanup-popup .ns-close-button' ).click();
    await waitForClosed();
    log( 'PASS: popup closes with header close button' );

    // 4. Close via bottom Close button
    await openPopup();
    await page.locator( '#category-cleanup-popup .ns-box-footer button:has-text("关闭")' ).click();
    await waitForClosed();
    log( 'PASS: popup closes with footer Close button' );

    // 5. Close via overlay click
    await openPopup();
    await page.mouse.click( 10, 10 );
    await waitForClosed();
    log( 'PASS: popup closes with overlay click' );

    // 6. Disable flow
    await openPopup();
    const emptyStorePrivate = items.filter( i =>
        i.id !== 1 && i.can_disable && i.can_delete
        && ( i.analysis_kind === 'empty' || i.analysis_kind === 'noise-empty' )
        && Number( i.products_count ) === 0
    );
    assert( emptyStorePrivate.length >= 3, `enough empty store-private categories for cleanup (${emptyStorePrivate.length})` );
    const [ disableA, disableB, deleteTarget, nonDeletable ] = [
        emptyStorePrivate[ 0 ],
        emptyStorePrivate[ 1 ],
        emptyStorePrivate[ 2 ],
        items.find( i => i.can_disable && ! i.can_delete && i.analysis_kind !== 'platform' ) || null,
    ];
    log( 'DISABLE IDS:', disableA.id, disableA.name, '/', disableB.id, disableB.name, 'DELETE TARGET:', deleteTarget.id, deleteTarget.name );

    await clearSelection();
    await page.locator( `#cleanup-row-${disableA.id} input.cleanup-check` ).check();
    await page.locator( `#cleanup-row-${disableB.id} input.cleanup-check` ).check();
    assert( ! await page.locator( '#cleanup-action-delete' ).isDisabled(), 'delete radio enabled for empty store-private selection' );
    assert( norm( await page.locator( '#cleanup-execute' ).innerText() ).includes( '停用所选 (2)' ), 'execute label shows 停用所选 (2)' );
    await page.locator( '#cleanup-execute' ).click();
    await page.waitForSelector( '#cleanup-confirm' );
    const disableConfirmTitle = norm( await page.locator( '#cleanup-confirm .font-semibold' ).first().innerText() );
    const disableConfirmNames = norm( await page.locator( '#cleanup-confirm-names' ).innerText() );
    const disableConfirmNote = norm( await page.locator( '#cleanup-confirm-note' ).innerText() );
    assert( disableConfirmTitle === '确认停用 (2)', `disable confirm title (${disableConfirmTitle})` );
    assert( disableConfirmNames.includes( disableA.name ) && disableConfirmNames.includes( disableB.name ), 'disable confirm lists selected names' );
    assert( disableConfirmNote.includes( '不会删除分类或商品' ), 'disable confirm explains categories/products are kept' );
    await shot( page, '341-cleanup-confirm-disable.png' );
    await page.locator( '#cleanup-confirm button:has-text("确认停用")' ).click();
    await page.waitForFunction( () => ( document.querySelector( '#cleanup-result-summary' )?.innerText || '' ).includes( '已停用' ), null, { timeout: 90000 } );
    const disableResult = norm( await page.locator( '#cleanup-result' ).innerText() );
    assert( disableResult.includes( '已停用: 2 个分类' ) && disableResult.includes( 'POS 分类列表隐藏' ), `disable result is explicit (${disableResult})` );
    assert( disableResult.includes( '失败: 0' ), 'disable result shows failed 0' );

    const afterDisable = ( await analyze() )?.data?.items || [];
    const mapA = afterDisable.find( i => i.id === disableA.id );
    const mapB = afterDisable.find( i => i.id === disableB.id );
    assert( Number( mapA?.displays_on_pos ) === 0 && Number( mapB?.displays_on_pos ) === 0, `categories ${disableA.id}/${disableB.id} have displays_on_pos=0 in DB` );
    assert( Number( mapA?.products_count ) === 0 && mapA?.can_disable === true, 'category still exists after disable (not deleted)' );
    const posCats = await api( '/api/categories/pos' );
    const posRootIds = ( posCats?.level1Categories || [] ).map( c => Number( c.id ) );
    log( 'POS ROOT COUNT:', posRootIds.length );
    assert( ! posRootIds.includes( disableA.id ) && ! posRootIds.includes( disableB.id ), 'disabled categories hidden from POS level1 categories' );
    await shot( page, '342-cleanup-disable-result.png' );

    // 7. Delete flow + delete guard
    await clearSelection();
    if ( nonDeletable ) {
        log( 'NON-DELETABLE ITEM:', nonDeletable.id, nonDeletable.name, nonDeletable.analysis_kind, nonDeletable.reason );
        assert( nonDeletable.can_disable === true, 'non-deletable test item is disableable' );
        await page.locator( `#cleanup-row-${nonDeletable.id} input.cleanup-check` ).check();
        assert( await page.locator( '#cleanup-row-' + nonDeletable.id + ' input.cleanup-check' ).isChecked(), 'non-deletable item checked' );
        assert( await page.locator( '#cleanup-action-delete' ).isDisabled(), 'delete radio disabled when selection contains non-deletable category' );
        const hint = norm( await page.locator( '#cleanup-delete-hint' ).innerText() );
        assert( hint.includes( '仅可停用' ), `delete hint shown (${hint})` );
        await page.locator( `#cleanup-row-${nonDeletable.id} input.cleanup-check` ).uncheck();
    }

    await page.locator( `#cleanup-row-${deleteTarget.id} input.cleanup-check` ).check();
    assert( ! await page.locator( '#cleanup-action-delete' ).isDisabled(), 'delete radio enabled for single empty store-private category' );
    await page.locator( '#cleanup-action-delete' ).check();
    assert( await page.locator( '#cleanup-action-delete' ).isChecked(), 'delete radio checked' );
    assert( norm( await page.locator( '#cleanup-execute' ).innerText() ).includes( '删除所选 (1)' ), 'execute label switches to 删除所选 (1)' );
    await page.locator( '#cleanup-execute' ).click();
    await page.waitForSelector( '#cleanup-confirm-warning' );
    assert( norm( await page.locator( '#cleanup-confirm-warning' ).innerText() ).includes( '删除不可恢复' ), 'delete confirm warns irreversible' );
    assert( norm( await page.locator( '#cleanup-confirm .font-semibold' ).first().innerText() ) === '确认删除 (1)', 'delete confirm title' );
    await page.locator( '#cleanup-confirm button:has-text("确认删除")' ).click();
    await page.waitForFunction( () => ( document.querySelector( '#cleanup-result-summary' )?.innerText || '' ).includes( '已删除' ), null, { timeout: 90000 } );
    const deleteResult = norm( await page.locator( '#cleanup-result' ).innerText() );
    assert( deleteResult.includes( '已删除: 1 个分类' ) && deleteResult.includes( '不可恢复' ), `delete result is explicit (${deleteResult})` );

    const afterDelete = await analyze();
    assert( afterDelete?.data?.summary?.total === summary.total - 1, `category total reduced ${summary.total} -> ${summary.total - 1} (${afterDelete?.data?.summary?.total})` );
    assert( ! ( afterDelete?.data?.items || [] ).some( i => i.id === deleteTarget.id ), `deleted category ${deleteTarget.id} is gone` );
    assert( afterDelete?.data?.summary?.platform === 61, 'platform tree untouched after cleanup' );
    await shot( page, '343-cleanup-delete-result.png' );

    const realPageErrors = pageErrors.filter( e => ! /ResizeObserver/.test( e ) );
    assert( realPageErrors.length === 0, `no page errors (${realPageErrors.join( ' | ' )})` );
    const badConsole = consoleErrors.filter( e => /Cannot read properties|TypeError|is not defined/.test( e ) );
    assert( badConsole.length === 0, `no fatal console errors (${badConsole.join( ' | ' )})` );
    log( 'E2E DONE' );
} finally {
    try {
        await shot( page, '344-cleanup-final.png' );
    } catch ( e ) {}
    await browser.close();
    execSync( `${config.e2eDir}/category-cleanup-e2e-db.sh restore`, { stdio: 'inherit' } );
    log( 'RESTORE DONE' );
}
