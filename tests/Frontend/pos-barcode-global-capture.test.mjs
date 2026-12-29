import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(
    new URL( '../../resources/ts/pages/dashboard/pos/ns-pos-product-entry-toolbar.vue', import.meta.url ),
    'utf8'
);

/**
 * Extract real method bodies from the checked-in component so the tests
 * exercise the shipped logic, not a re-typed copy. Type annotations are
 * stripped because these are plain JS files run by node.
 */
function extractMethod( startMarker, endMarker ) {
    const start = source.indexOf( startMarker );
    const end = source.indexOf( endMarker, start );
    assert.notEqual( start, -1, `missing start marker: ${ startMarker }` );
    assert.notEqual( end, -1, `missing end marker: ${ endMarker }` );

    let body = source.slice( start + startMarker.length, end ).trim();
    // The method body ends with the closing "}," of the object literal entry.
    if ( body.endsWith( '},' ) ) {
        body = body.slice( 0, -2 );
    }
    return body
        .replace( /:\s*any\b/g, '' )
        .replace( /:\s*KeyboardEvent\b/g, '' )
        .replace( /:\s*boolean\b/g, '' );
}

const isEditableTargetBody = extractMethod(
    'isEditableTarget(target: any): boolean {',
    '\n\t\tresetScanBuffer()'
);
const resetScanBufferBody = extractMethod(
    'resetScanBuffer() {',
    '\n\t\tonGlobalKeydown(event: KeyboardEvent)'
);
const onGlobalKeydownBody = extractMethod(
    'onGlobalKeydown(event: KeyboardEvent) {',
    '\n\t\tasync resolveBarcodeProduct'
);

function makeContext( { popupOpen = false, submitted = [] } = {} ) {
    let now = 1000;
    const ctx = {
        scanBuffer: '',
        scanLastKeyAt: 0,
        scanResetTimeout: null,
        submitted,

        isEditableTarget( target ) {
            return vm.runInThisContext( `(function( target ) {${ isEditableTargetBody }})` )( target );
        },
        resetScanBuffer() {
            vm.runInThisContext( `(function() {${ resetScanBufferBody }})` ).call( this );
        },
        submitSearch( code ) {
            this.submitted.push( code );
        },
        // deterministic clock + no-op timers
        now: () => now,
        advance( ms ) { now += ms; },
    };

    ctx.onGlobalKeydown = function ( event ) {
        const handler = vm.runInThisContext(
            `(function( event, Date, document, clearTimeout, setTimeout ) {${ onGlobalKeydownBody.replace( /Date\.now\(\)/g, 'Date.now()' ) }})`
        );
        return handler.call(
            this,
            event,
            { now: ctx.now },
            { querySelectorAll: () => ( popupOpen ? [ {} ] : [] ) },
            () => {},
            () => 0
        );
    };

    return ctx;
}

function keyEvent( key, target = { tagName: 'BODY' } ) {
    return { key, target, preventDefault() {} };
}

function typeCode( ctx, code, gap = 20 ) {
    for ( const ch of code ) {
        ctx.onGlobalKeydown( keyEvent( ch ) );
        ctx.advance( gap );
    }
}

test( 'fast scanner sequence ending with Enter submits the barcode', () => {
    const ctx = makeContext();
    typeCode( ctx, '691131600109125' );
    ctx.onGlobalKeydown( keyEvent( 'Enter' ) );
    assert.deepEqual( ctx.submitted, [ '691131600109125' ] );
} );

test( 'slow human typing is ignored', () => {
    const ctx = makeContext();
    typeCode( ctx, '12345678', 200 );
    ctx.onGlobalKeydown( keyEvent( 'Enter' ) );
    assert.deepEqual( ctx.submitted, [] );
} );

test( 'short codes are ignored', () => {
    const ctx = makeContext();
    typeCode( ctx, 'abc' );
    ctx.onGlobalKeydown( keyEvent( 'Enter' ) );
    assert.deepEqual( ctx.submitted, [] );
} );

test( 'keystrokes while an input is focused are not captured', () => {
    const ctx = makeContext();
    for ( const ch of '99999999' ) {
        ctx.onGlobalKeydown( keyEvent( ch, { tagName: 'INPUT' } ) );
        ctx.advance( 20 );
    }
    ctx.onGlobalKeydown( keyEvent( 'Enter', { tagName: 'INPUT' } ) );
    assert.deepEqual( ctx.submitted, [] );
} );

test( 'keystrokes while a popup is open are not captured', () => {
    const ctx = makeContext( { popupOpen: true } );
    typeCode( ctx, '691131600109125' );
    ctx.onGlobalKeydown( keyEvent( 'Enter' ) );
    assert.deepEqual( ctx.submitted, [] );
} );
