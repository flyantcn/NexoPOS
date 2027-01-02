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
const sh = ( cmd ) => execSync( cmd, { encoding: 'utf8', env: { ...process.env, XDG_RUNTIME_DIR: '/run/user/1000' } } ).trim();

const browser = await launch();
const page = await browser.newPage( { viewport: { width: 1366, height: 768 } } );
page.setDefaultTimeout( 90000 );

const reloadCategories = async () => {
    for ( let attempt = 1; attempt <= 3; attempt++ ) {
        try {
            await page.goto( base + '/dashboard/products/categories', { waitUntil: 'domcontentloaded', timeout: 60000 } );
            await page.waitForFunction( () => typeof nsHttpClient !== 'undefined' && typeof Popup !== 'undefined', null, { timeout: 120000 } );
            return;
        } catch ( error ) {
            log( 'RELOAD RETRY', attempt, String( error.message ).split( '\n' )[ 0 ] );
        }
    }
    throw new Error( 'Unable to reload categories page' );
};

const openPopup = async () => {
    const button = page.locator( 'a:has-text("分类自动管理")' ).first();
    await button.waitFor();
    await button.click();
    const popup = page.locator( '.is-popup:has(#auto-category-rules-popup)' ).last();
    await popup.waitFor();
    await popup.locator( '#source-category-tree input[type=checkbox]' ).first().waitFor();
    return popup;
};

// Keep the dev worker paused briefly so the queued state is observable.
sh( `podman stop -t 10 ${config.db.workerContainer}` );
log( 'WORKER STOPPED:', sh( `podman inspect ${config.db.workerContainer} --format "{{.State.Status}}"` ) );

const gotoCategories = async () => {
    for ( let attempt = 1; attempt <= 3; attempt++ ) {
        try {
            await page.goto( base + '/sign-in', { waitUntil: 'domcontentloaded', timeout: 60000 } );
            await page.locator( '#username' ).waitFor( { timeout: 30000 } );
            await page.fill( '#username', config.user );
            await page.fill( '#password', config.pass );
            await page.click( 'button:has-text("登录")' );
            await page.waitForURL( '**/dashboard**', { waitUntil: 'domcontentloaded', timeout: 60000 } );
            await page.goto( base + '/dashboard/products/categories', { waitUntil: 'domcontentloaded', timeout: 60000 } );
            await page.waitForFunction( () => typeof nsHttpClient !== 'undefined' && typeof Popup !== 'undefined', null, { timeout: 120000 } );
            return;
        } catch ( error ) {
            log( 'SIGNIN RETRY', attempt, String( error.message ).split( '\n' )[ 0 ] );
        }
    }
    throw new Error( 'Unable to sign in to dev 8081' );
};

await gotoCategories();
await page.waitForFunction( () => typeof nsHttpClient !== 'undefined' && typeof Popup !== 'undefined', null, { timeout: 120000 } );

const popup = await openPopup();
await popup.locator( '#rules-mode button', { hasText: '排除' } ).click();
await popup.waitForFunction( () => document.querySelector( '#include-children' )?.checked === true );
for ( const id of [ 23, 24, 32, 28, 31, 38, 25, 92 ] ) {
    await popup.locator( `#source-category-tree input[type=checkbox][value="${id}"]` ).check();
}
await popup.locator( '#target-category-tree input[type=radio][value="278"]' ).check();
await popup.getByRole( 'button', { name: '预览' } ).click();
await popup.waitForFunction( () => document.querySelector( '#rules-preview' )?.innerText.includes( '受影响商品:' ), null, { timeout: 60000 } );
const previewText = norm( await popup.locator( '#rules-preview' ).innerText() );
log( 'PREVIEW:', previewText.slice( 0, 140 ) );
const total = Number( previewText.match( /受影响商品:\s*(\d+)/ )?.[ 1 ] ?? 0 );
assert( total > 1000, `large manual rule preview selects ${total} products` );
assert( await popup.getByRole( 'button', { name: '执行重分类' } ).isEnabled(), 'execute enabled after preview' );

await popup.getByRole( 'button', { name: '执行重分类' } ).click();
const confirm = page.locator( '.is-popup:has(#confirm-popup)' ).last();
await confirm.waitFor();
await confirm.locator( '.action-buttons button' ).first().click();

await popup.locator( '#rules-progress' ).waitFor();
const queuedText = norm( await popup.locator( '#rules-progress' ).innerText() );
log( 'QUEUED PROGRESS:', queuedText );
assert( queuedText.includes( '排队中' ) && queuedText.includes( `0 / ${total} (0%)` ), `progress bar shows queued 0/${total} immediately` );
assert( await popup.getByRole( 'button', { name: '执行重分类' } ).isDisabled(), 'execute button disabled while queued' );
const token = await page.evaluate( () => window.localStorage.getItem( 'ns_auto_category_rules_progress_token' ) );
assert( !! token && token.length >= 20, 'progress token persisted in localStorage' );
await shot( page, '233-progress-queued.png' );

// Close popup and reload page while job is still queued.
await popup.locator( '.ns-close-button' ).first().click();
await reloadCategories();
const popup2 = await openPopup();
await popup2.locator( '#rules-progress' ).waitFor();
assert( norm( await popup2.locator( '#rules-progress' ).innerText() ).includes( '排队中' ), 'reopened popup resumes queued progress from stored token' );
assert( await popup2.getByRole( 'button', { name: '执行重分类' } ).isDisabled(), 'execute stays disabled on reopen while task active' );

// Resume dev worker and observe progress advancing to completion.
sh( `podman start ${config.db.workerContainer}` );
log( 'WORKER STARTED:', sh( `podman inspect ${config.db.workerContainer} --format "{{.State.Status}}"` ) );
const observed = [];
let runningShot = false;
const deadline = Date.now() + 180000;
while ( Date.now() < deadline ) {
    const state = await page.evaluate( async ( t ) => await new Promise( ( resolve ) => {
        nsHttpClient.get( '/api/products/category-auto-rules/progress/' + t )
            .subscribe( { next: resolve, error: () => resolve( null ) } );
    } ), token );
    if ( state?.data && [ 'running', 'completed', 'failed' ].includes( state.data.status ) ) {
        observed.push( state.data );
    }
    if ( ! runningShot && norm( await popup2.locator( '#rules-progress' ).innerText() ).includes( '正在重分类' ) ) {
        runningShot = true;
        log( 'RUNNING PROGRESS:', norm( await popup2.locator( '#rules-progress' ).innerText() ) );
        await shot( page, '234-progress-running.png' );
    }
    if ( state?.data && [ 'completed', 'failed' ].includes( state.data.status ) ) {
        break;
    }
    await page.waitForTimeout( 100 );
}
log( 'OBSERVED STATES:', observed.length, JSON.stringify( observed.slice( 0, 5 ) ), '...', JSON.stringify( observed.slice( -3 ) ) );
assert( observed.some( s => s.status === 'running' && s.processed > 0 && s.processed < total ), 'API progress increments observed across chunks' );
assert( observed.some( s => s.status === 'running' && s.processed >= 500 ), 'progress reaches at least one 500-row chunk' );

await popup2.locator( '#rules-result' ).waitFor( { timeout: 180000 } );
await popup2.waitForFunction( () => ( document.querySelector( '#rules-progress' )?.innerText || '' ).includes( '已完成' ), null, { timeout: 180000 } );
const finalProgress = norm( await popup2.locator( '#rules-progress' ).innerText() );
const finalResult = norm( await popup2.locator( '#rules-result' ).innerText() );
log( 'FINAL PROGRESS:', finalProgress );
log( 'FINAL RESULT:', finalResult );
assert( finalProgress.includes( '(100%)' ), 'progress reaches 100%' );
assert( /成功:\s*[1-9]/.test( finalResult ), 'completed result reports successful reclassifications' );
assert( await popup2.getByRole( 'button', { name: '执行重分类' } ).isDisabled(), 'execute disabled after completion when no products remain to move' );
await shot( page, '235-progress-completed.png' );

// Verify progress cache, worker log and DB changes.
const progressState = JSON.parse( sh( `podman exec -i -u www-data -w /var/www/html ${config.db.phpContainer} php <<'PHP'
<?php
require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
echo json_encode(Illuminate\\Support\\Facades\\Cache::get("category-auto-rules-progress:${token}"));
PHP` ) );
log( 'PROGRESS CACHE:', JSON.stringify( progressState ) );
assert( progressState.status === 'completed' && progressState.processed === total && progressState.success > 1000 && progressState.updated_chunks > 1, 'progress cache holds completed chunked counters' );
const logTail = sh( 'grep "local.INFO: category_auto_rules_execute" /home/cui/nexopos-dev/storage/logs/laravel.log | tail -2' );
log( 'WORKER LOG TAIL:', logTail.slice( 0, 220 ) );
assert( logTail.includes( 'category_auto_rules_execute' ), 'worker executed reclassification job' );

log( sh( `${config.e2eDir}/suggested-e2e-db.sh diff` ) );
const diff = JSON.parse( sh( `cat ${path.join( config.outDir, 'e2e-suggested-changed.json' )}` ) );
assert( Object.keys( diff.products ).length > 1000, 'more than 1000 products reclassified' );

// Simulate a failed progress state and verify UI error display.
sh( `podman exec -i -u www-data -w /var/www/html ${config.db.phpContainer} php <<'PHP'
<?php
require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
Illuminate\\Support\\Facades\\Cache::put("category-auto-rules-progress:${token}", ["token"=>"${token}","status"=>"failed","total"=>${total},"processed"=>1000,"success"=>900,"failed"=>100,"updated_chunks"=>2,"error"=>"Simulated worker failure"], now()->addHour());
PHP` );
await page.evaluate( ( t ) => window.localStorage.setItem( 'ns_auto_category_rules_progress_token', t ), token );
await reloadCategories();
const popup3 = await openPopup();
await popup3.locator( '#rules-progress' ).waitFor();
await popup3.waitForFunction( () => ( document.querySelector( '#rules-error' )?.innerText || '' ).includes( 'Simulated worker failure' ), null, { timeout: 60000 } );
assert( norm( await popup3.locator( '#rules-error' ).innerText() ).includes( 'Simulated worker failure' ), 'failed progress displays worker error' );
assert( norm( await popup3.locator( '#rules-progress' ).innerText() ).includes( '失败' ), 'failed progress stage label shown' );
await shot( page, '236-progress-failed.png' );

await popup3.locator( '.ns-close-button' ).first().click();
await page.evaluate( () => window.localStorage.removeItem( 'ns_auto_category_rules_progress_token' ) );
await browser.close();
log( sh( `${config.e2eDir}/suggested-e2e-db.sh diff && ${config.e2eDir}/suggested-e2e-db.sh restore && ${config.e2eDir}/suggested-e2e-db.sh cleanup` ) );
log( 'PROGRESS BAR E2E PASSED' );
