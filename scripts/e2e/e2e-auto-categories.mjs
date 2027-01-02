import { config, launch, shot } from './lib/common.mjs';
import { execSync } from 'node:child_process';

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
await page.goto( base + '/dashboard/products/categories', { waitUntil: 'domcontentloaded' } );
await page.waitForFunction( () => typeof nsHttpClient !== 'undefined' && typeof Popup !== 'undefined', null, { timeout: 120000 } );

const openButton = page.locator( 'a:has-text("分类自动管理")' ).first();
await openButton.waitFor();
await openButton.click();
const popup = page.locator( '.is-popup:has(#auto-category-rules-popup)' ).last();
await popup.waitFor();
await popup.locator( '#source-category-tree input[type=checkbox]' ).first().waitFor();

assert( await popup.locator( '#include-children' ).isChecked(), 'include children checked by default' );
assert( await popup.locator( '#source-category-tree input[type=checkbox]' ).count() > 100, 'category tree loaded' );

// --- 1. Include mode: source 35 (工艺/礼品, 1 product) -> target 1 (测试分类) ---
await popup.locator( '#source-category-tree input[type=checkbox][value="35"]' ).check();
await popup.locator( '#target-category-tree input[type=radio][value="1"]' ).check();
await shot( page, '225-auto-rules-config.png' );

await popup.getByRole( 'button', { name: '预览' } ).click();
await popup.locator( '#rules-preview' ).waitFor();
const previewText = norm( await popup.locator( '#rules-preview' ).innerText() );
log( 'INCLUDE PREVIEW:', previewText.slice( 0, 160 ) );
assert( previewText.includes( '受影响商品: 1' ), 'include preview shows 1 affected product' );

await popup.getByRole( 'button', { name: '执行重分类' } ).click();
const confirm = page.locator( '.is-popup:has(#confirm-popup)' ).last();
await confirm.waitFor();
const confirmText = norm( await confirm.locator( '#confirm-popup' ).innerText() );
log( 'CONFIRM:', confirmText );
assert( confirmText.includes( '1' ) && confirmText.includes( '测试分类' ), 'confirmation shows count and target category' );
await confirm.locator( '.action-buttons button' ).first().click();
await popup.locator( '#rules-result' ).waitFor();
const resultText = norm( await popup.locator( '#rules-result' ).innerText() );
log( 'INCLUDE RESULT:', resultText );
assert( resultText.includes( '成功: 1' ) && resultText.includes( '失败: 0' ), 'include execute reports success 1 / failed 0' );
await shot( page, '226-auto-rules-executed.png' );

await popup.getByRole( 'button', { name: '保存规则' } ).click();
await page.waitForTimeout( 500 );
const saved = await page.evaluate( () => new Promise( ( resolve ) => nsHttpClient.get( '/api/products/category-auto-rules' ).subscribe( { next: resolve, error: resolve } ) ) );
log( 'SAVED RULE:', saved?.data );
assert( saved?.data?.target_category_id === 1 && saved?.data?.category_ids?.includes( 35 ), 'rule persisted at store level' );

// Restore exact changed product IDs before exclusion test
log( execSync( `${config.e2eDir}/auto-rules-db.sh diff && ${config.e2eDir}/auto-rules-db.sh restore`, { encoding: 'utf8' } ).trim() );

// --- 2. Exclude mode: exclude all categories except 1 and 35, target 1 ---
await popup.locator( '.ns-close-button' ).first().click();
await page.waitForTimeout( 300 );
const allCategoryIds = await page.evaluate( () => new Promise( ( resolve ) => nsHttpClient.get( '/api/crud/ns.products-categories?per_page=1000' ).subscribe( {
    next: response => resolve( ( response?.data || [] ).map( c => Number( c.id ) ) ),
    error: () => resolve( [] ),
} ) ) );
const excludeIds = allCategoryIds.filter( id => id !== 1 && id !== 35 );
await page.evaluate( async ( ids ) => {
    await new Promise( ( resolve, reject ) => nsHttpClient.put( '/api/products/category-auto-rules', {
        mode: 'exclude', category_ids: ids, include_children: false, target_category_id: 1,
    } ).subscribe( { next: resolve, error: reject } ) );
}, excludeIds );
await openButton.click();
const popup2 = page.locator( '.is-popup:has(#auto-category-rules-popup)' ).last();
await popup2.waitFor();
await popup2.locator( '#source-category-tree input[type=checkbox]' ).first().waitFor();
await popup2.locator( '#rules-mode button', { hasText: '排除' } ).waitFor();
await page.waitForFunction( () => { const cb = document.querySelector( '#include-children' ); return cb && ! cb.checked; }, null, { timeout: 30000 } );
assert( await popup2.locator( '#include-children' ).isChecked() === false, 'saved exclude rule restored with include_children=false' );
await popup2.getByRole( 'button', { name: '预览' } ).click();
await popup2.locator( '#rules-preview' ).waitFor();
const excludePreview = norm( await popup2.locator( '#rules-preview' ).innerText() );
log( 'EXCLUDE PREVIEW:', excludePreview.slice( 0, 160 ) );
assert( excludePreview.includes( '受影响商品: 1' ), 'exclude preview shows 1 affected product' );
await popup2.getByRole( 'button', { name: '执行重分类' } ).click();
const confirm2 = page.locator( '.is-popup:has(#confirm-popup)' ).last();
await confirm2.waitFor();
await confirm2.locator( '.action-buttons button' ).first().click();
await popup2.locator( '#rules-result' ).waitFor();
const result2 = norm( await popup2.locator( '#rules-result' ).innerText() );
log( 'EXCLUDE RESULT:', result2 );
assert( result2.includes( '成功: 1' ) && result2.includes( '失败: 0' ), 'exclude execute reports success 1 / failed 0' );
await shot( page, '227-auto-rules-exclude.png' );

// --- 3. Anti-cycle: source 268 (饮料, includes child 269) -> target 269 ---
await execSync( `${config.e2eDir}/auto-rules-db.sh diff && ${config.e2eDir}/auto-rules-db.sh restore`, { encoding: 'utf8' } );
await popup2.locator( '#source-category-tree input[type=checkbox][value="268"]' ).check();
await popup2.locator( '#target-category-tree input[type=radio][value="269"]' ).check();
await popup2.getByRole( 'button', { name: '预览' } ).click();
await popup2.locator( '#rules-error' ).waitFor();
const errorText = norm( await popup2.locator( '#rules-error' ).innerText() );
log( 'ANTI-CYCLE ERROR:', errorText );
assert( errorText.includes( '目标分类不能是源分类或其子分类' ), 'target=descendant rejected with clear message' );
await shot( page, '228-auto-rules-anticycle.png' );

await popup2.locator( '.ns-close-button' ).first().click();
await browser.close();
log( execSync( `${config.e2eDir}/auto-rules-db.sh diff && ${config.e2eDir}/auto-rules-db.sh restore && ${config.e2eDir}/auto-rules-db.sh cleanrule`, { encoding: 'utf8' } ).trim() );
log( 'AUTO CATEGORY RULES E2E PASSED' );
