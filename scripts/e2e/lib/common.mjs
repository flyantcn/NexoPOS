import fs from 'node:fs';
import path from 'node:path';
import { chromium } from '../../../node_modules/playwright/index.mjs';
import { config } from './config.mjs';

export { config };

export const launch = () => chromium.launch( {
    executablePath: config.chromePath,
    headless: true,
    args: [ '--no-sandbox' ],
} );

export const newPage = async ( browser, viewport = { width: 1366, height: 768 } ) => {
    const page = await browser.newPage( { viewport } );
    page.setDefaultTimeout( 60000 );
    return page;
};

export const login = async ( page, base = config.baseUrl ) => {
    await page.goto( `${ base }/sign-in`, { waitUntil: 'domcontentloaded' } );
    await page.waitForSelector( '#username' );
    await page.fill( '#username', config.user );
    await page.fill( '#password', config.pass );
    await page.click( 'button:has-text("登录")' );
    for ( let i = 0; i < 60 && ! page.url().includes( '/dashboard' ); i++ ) {
        await page.waitForTimeout( 500 );
    }
    if ( ! page.url().includes( '/dashboard' ) ) {
        throw new Error( `Login failed for ${ config.user }: ${ page.url() }` );
    }
};

export const clearOverlays = async ( page ) => page.evaluate( () => {
    document.querySelectorAll( '.is-popup' ).forEach( el => el.remove() );
    nsState.setState( { popups: [] } );
} );

export const shot = async ( page, filename ) => {
    fs.mkdirSync( config.outDir, { recursive: true } );
    await page.screenshot( { path: path.join( config.outDir, filename ) } );
};

export const assert = ( condition, message ) => {
    if ( ! condition ) throw new Error( 'ASSERT FAILED: ' + message );
    console.log( 'PASS:', message );
};

export const norm = ( value ) => String( value || '' ).replace( /\s+/g, ' ' ).trim();
