import { config, launch, shot } from './lib/common.mjs';
import { execSync } from 'node:child_process';
import path from 'node:path';

const base = config.baseUrl;
const log = ( ...a ) => console.log( ...a );
const assert = ( condition, message ) => {
    if ( ! condition ) throw new Error( 'ASSERT FAILED: ' + message );
    log( 'PASS:', message );
};
const norm = ( value ) => String( value || '' ).replace( /\s+/g, ' ' ).trim();

const browser = await launch();
const page = await browser.newPage( { viewport: { width: 1366, height: 768 } } );
page.setDefaultTimeout( 90000 );

const api = ( url, method = 'GET', data = null ) => page.evaluate( async ( { url, method, data } ) => {
    return await new Promise( ( resolve, reject ) => {
        const opts = { next: resolve, error: resolve };
        if ( method === 'GET' ) nsHttpClient.get( url ).subscribe( opts );
        else if ( method === 'POST' ) nsHttpClient.post( url, data || {} ).subscribe( opts );
        else nsHttpClient.put( url, data || {} ).subscribe( opts );
    } );
}, { url, method, data } );

await page.goto( base + '/sign-in', { waitUntil: 'domcontentloaded' } );
await page.fill( '#username', config.user );
await page.fill( '#password', config.pass );
await page.click( 'button:has-text("登录")' );
await page.waitForURL( '**/dashboard**', { waitUntil: 'domcontentloaded' } );
await page.goto( base + '/dashboard/products/categories', { waitUntil: 'domcontentloaded' } );
await page.waitForFunction( () => typeof nsHttpClient !== 'undefined' && typeof Popup !== 'undefined', null, { timeout: 120000 } );

const beforePos = await api( '/api/categories/pos' );
const beforeRootIds = ( beforePos?.level1Categories || [] ).map( c => Number( c.id ) );
assert( beforeRootIds.includes( 268 ) && beforeRootIds.includes( 310 ), 'POS level1 includes standard tree roots 268 and 310' );
assert( beforeRootIds.includes( 1 ) || beforeRootIds.includes( 2 ), 'POS level1 includes legacy categories before reclassification' );

const openButton = page.locator( 'a:has-text("分类自动管理")' ).first();
await openButton.waitFor();
await openButton.click();
const popup = page.locator( '.is-popup:has(#auto-category-rules-popup)' ).last();
await popup.waitFor();
await popup.locator( '#source-category-tree input[type=checkbox]' ).first().waitFor();

// --- 1. Switch to System Suggested mode ---
await popup.locator( '#rules-target-mode button', { hasText: '系统推荐' } ).click();
await popup.waitForFunction( () => document.querySelector( '#rules-target-scope' )?.value === 'standard' );
assert( await popup.locator( '#source-category-tree input[type=checkbox][value="2"]' ).isChecked(), 'suggested mode defaults source to category 2' );
assert( await popup.locator( '#target-category-tree' ).count() === 0, 'manual target tree hidden in suggested mode' );
await popup.getByRole( 'button', { name: '编辑词库' } ).click();
await popup.locator( '#rules-dictionary textarea' ).first().waitFor();
assert( await popup.locator( '#rules-dictionary textarea' ).count() > 10, 'suggestion dictionary loaded on mode switch' );
await popup.getByRole( 'button', { name: '编辑词库' } ).click();

// --- 2. Fill gap categories (store private, platform tree untouched) ---
await popup.getByRole( 'button', { name: '补齐缺口分类' } ).click();
await page.waitForFunction( () => {
    const text = document.querySelector( '#source-category-tree' )?.innerText || '';
    return [ '玩具/卡牌', '冷冻饮品', '粮油调味', '日用杂项' ].every( name => text.includes( name ) );
}, null, { timeout: 60000 } );
const catResp = await api( '/api/crud/ns.products-categories?per_page=1000' );
const cats = ( catResp?.data?.data || catResp?.data || [] ).map( c => ( { ...c, id: Number( c.id ), parent_id: Number( c.parent_id ) || 0, store_id: c.store_id === null ? null : Number( c.store_id ) } ) );
const gapNames = [ '玩具/卡牌', '冷冻饮品', '粮油调味', '日用杂项' ];
const gaps = cats.filter( c => gapNames.includes( c.name ) );
assert( gaps.length === 4, 'four store-private gap categories created' );
const dbState = JSON.parse( execSync( `export XDG_RUNTIME_DIR=/run/user/1000; podman exec -i -u www-data -w /var/www/html nexopos-php php <<'PHP'
<?php
require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
echo json_encode([
  "gaps" => Illuminate\\Support\\Facades\\DB::table("nexopos_products_categories")->where("id",">",318)->get()->toArray(),
  "standard" => Illuminate\\Support\\Facades\\DB::table("nexopos_products_categories")->whereBetween("id",[268,318])->get()->toArray(),
]);
PHP`, { encoding: 'utf8' } ).trim() );
const expectedGaps = dbState.gaps.filter( c => [ 281, 298, 304, 310 ].includes( Number( c.parent_id ) ) );
assert( expectedGaps.length === 4 && expectedGaps.every( c => Number( c.store_id ) === 7 && Number( c.displays_on_pos ) === 1 ), 'four gap categories are store 7 private and POS visible (extra pre-existing gaps allowed)' );
assert( expectedGaps.map( c => Number( c.parent_id ) ).sort( ( a, b ) => a - b ).join( ',' ) === '281,298,304,310', 'gap categories placed under expected standard parents' );
const baseline = JSON.parse( execSync( `cat ${path.join( config.outDir, 'e2e-suggested-backup.json' )}`, { encoding: 'utf8' } ) );
assert( dbState.standard.length === 51 && dbState.standard.every( c => c.store_id === null && Number( c.total_items ) === Number( baseline.categories[ c.id ] ?? 0 ) ), 'platform standard tree 268-318 untouched (store null, total_items unchanged)' );
await shot( page, '229-suggested-config.png' );

const gapIds = gaps.map( c => c.id );
const posAfterGap310 = await api( '/api/categories/pos/310' );
const pos310Children = ( posAfterGap310?.level2Categories || [] ).map( c => Number( c.id ) );
assert( pos310Children.includes( gapIds.find( id => gaps.find( g => g.id === id ).name === '玩具/卡牌' ) ), 'POS level2 under 310 shows new gap category' );

// --- 3. Preview standard snacks subtree (large realistic dataset) ---
await popup.locator( '#source-category-tree input[type=checkbox][value="2"]' ).uncheck();
await popup.locator( '#source-category-tree input[type=checkbox][value="275"]' ).check();
await popup.getByRole( 'button', { name: '预览' } ).click();
await popup.locator( '#rules-preview' ).waitFor();
await page.waitForFunction( () => document.querySelector( '#rules-preview' )?.innerText.includes( '覆盖率' ), null, { timeout: 60000 } );
const statsText = norm( await popup.locator( '#rules-preview' ).innerText() );
log( 'SUGGESTED PREVIEW HEADER:', statsText.slice( 0, 220 ) );
const affected = Number( statsText.match( /受影响商品:\s*(\d+)/ )?.[ 1 ] ?? 0 );
assert( affected >= 3000, 'standard snacks subtree preview covers ' + affected + ' products' );
const coverage = Number( statsText.match( /覆盖率:\s*([\d.]+)%/ )?.[ 1 ] ?? 0 );
const unmatched = Number( statsText.match( /未匹配:\s*(\d+)/ )?.[ 1 ] ?? -1 );
assert( coverage > 70 && coverage < 100, `coverage is realistic (${coverage}%)` );
assert( unmatched > 0, `unmatched products listed (${unmatched})` );
assert( await popup.locator( '#rules-unmatched' ).count() === 1, 'unmatched product section displayed' );
assert( await popup.getByRole( 'button', { name: '执行重分类' } ).isDisabled(), 'execute disabled until suggestions confirmed' );
await shot( page, '230-suggested-preview.png' );

// --- 4. Confidence filter ---
await popup.locator( '#rules-confidence-filter' ).selectOption( 'high' );
await popup.getByRole( 'button', { name: '预览' } ).click();
await page.waitForFunction( () => document.querySelectorAll( '#rules-preview tbody tr' ).length > 0 );
await popup.waitForFunction( () => Array.from( document.querySelectorAll( '#rules-preview tbody tr' ) ).every( tr => tr.cells[ 5 ]?.innerText.trim() === '高' ), null, { timeout: 60000 } );
assert( true, 'confidence=high filter shows only high confidence rows' );
await popup.locator( '#rules-confidence-filter' ).selectOption( 'all' );

// --- 5. Dictionary edit + save + reset ---
await popup.getByRole( 'button', { name: '编辑词库' } ).click();
await popup.locator( '#rules-dictionary textarea' ).first().waitFor();
const firstDict = popup.locator( '#rules-dictionary textarea' ).first();
await firstDict.fill( ( await firstDict.inputValue() ) + ', 测试自定义词' );
await popup.getByRole( 'button', { name: '保存词库' } ).click();
assert( await popup.locator( '#rules-dictionary' ).count() === 0, 'dictionary saved and closed' );
await popup.getByRole( 'button', { name: '编辑词库' } ).click();
await popup.getByRole( 'button', { name: '重置词库' } ).click();
assert( await popup.locator( '#rules-dictionary' ).count() === 0, 'dictionary reset and closed' );

// --- 6. Small controlled source (35, product 4893) with manual suggestion override + execute ---
await popup.locator( '#source-category-tree input[type=checkbox][value="275"]' ).uncheck();
await popup.locator( '#source-category-tree input[type=checkbox][value="35"]' ).check();
await popup.locator( '#include-children' ).uncheck();
await popup.getByRole( 'button', { name: '预览' } ).click();
await popup.waitForFunction( () => document.querySelector( '#rules-preview' )?.innerText.includes( '受影响商品: 1' ), null, { timeout: 60000 } );
assert( await popup.locator( '#rules-confidence-filter' ).count() === 1, 'small source preview ready' );
const targetSelect = popup.locator( '#suggestion-4893' );
if ( await targetSelect.count() === 0 ) {
    await popup.locator( '#unmatched-4893' ).waitFor();
}
const rowSelect = popup.locator( 'select[id="suggestion-4893"], select[id="unmatched-4893"]' ).first();
const chosenOption = await rowSelect.locator( 'option' ).nth( 2 ).getAttribute( 'value' );
await rowSelect.selectOption( chosenOption );
assert( await popup.getByRole( 'button', { name: '执行重分类' } ).isDisabled(), 'execute still disabled after manual suggestion edit' );
await popup.locator( '#rules-confirm-suggestions' ).click();
assert( await popup.getByRole( 'button', { name: '执行重分类' } ).isEnabled(), 'execute enabled after confirming suggestions' );
await shot( page, '231-suggested-override.png' );

await popup.getByRole( 'button', { name: '执行重分类' } ).click();
const confirm = page.locator( '.is-popup:has(#confirm-popup)' ).last();
await confirm.waitFor();
assert( norm( await confirm.locator( '#confirm-popup' ).innerText() ).includes( '1' ), 'confirmation shows 1 product' );
await confirm.locator( '.action-buttons button' ).first().click();
await popup.locator( '#rules-result' ).waitFor();
const resultText = norm( await popup.locator( '#rules-result' ).innerText() );
log( 'SUGGESTED RESULT:', resultText );
assert( resultText.includes( '成功: 1' ) && resultText.includes( '失败: 0' ), 'suggested execution moved 1 product' );
await shot( page, '232-suggested-executed.png' );

// Verify exact DB change + total_items
log( execSync( `${config.e2eDir}/suggested-e2e-db.sh diff`, { encoding: 'utf8' } ).trim() );
const diff = JSON.parse( execSync( `cat ${path.join( config.outDir, 'e2e-suggested-changed.json' )}`, { encoding: 'utf8' } ) );
assert( Object.keys( diff.products ).length === 1 && diff.products[ '4893' ] === 35, 'only product 4893 changed from category 35' );

const finalPos = await api( '/api/categories/pos' );
const finalRootIds = ( finalPos?.level1Categories || [] ).map( c => Number( c.id ) );
assert( finalRootIds.includes( 268 ) && finalRootIds.includes( 310 ), 'POS level1 still includes standard roots after reclassification' );
assert( finalRootIds.includes( 35 ), 'legacy 1-125 categories remain visible (manual deactivation later)' );

await popup.locator( '.ns-close-button' ).first().click();
await browser.close();
log( execSync( `${config.e2eDir}/suggested-e2e-db.sh diff && ${config.e2eDir}/suggested-e2e-db.sh restore && ${config.e2eDir}/suggested-e2e-db.sh cleanup`, { encoding: 'utf8' } ).trim() );
log( 'SUGGESTED CATEGORY RULES E2E PASSED' );
