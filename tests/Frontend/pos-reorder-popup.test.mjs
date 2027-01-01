import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import test from 'node:test';

const read = ( path ) => readFileSync( new URL( '../../' + path, import.meta.url ), 'utf8' );
const zh = JSON.parse( read( 'lang/zh.json' ) );
const popupSource = read( 'resources/ts/popups/ns-reorder-popup.vue' );
const template = popupSource.match( /<template>([\s\S]*)<\/template>/ )[ 1 ];
const script = popupSource.match( /<script[^>]*>([\s\S]*?)<\/script>/ )[ 1 ];
const plain = ( value ) => JSON.parse( JSON.stringify( value ) );

const createComponent = ( { responses = {}, postResponses = {}, confirmAction = true, hoveredDrop = null, hoveredIntermediate = null } = {} ) => {
    const gets = [];
    const posts = [];
    const events = [];
    const snackbars = [];
    const confirmations = [];

    const nsHttpClient = {
        get: ( url ) => {
            gets.push( url );
            return {
                subscribe: ( { next, error } ) => {
                    const keys = Object.keys( responses );
                    const key = keys.find( k => url === k ) || keys.find( k => url.startsWith( k + '/' ) );
                    if ( key && !( responses[ key ] instanceof Error ) ) {
                        next( responses[ key ] );
                    } else {
                        error( responses[ key ] || new Error( 'Unexpected GET ' + url ) );
                    }
                },
            };
        },
        post: ( url, payload ) => {
            posts.push( { url, payload } );
            return {
                subscribe: ( { next, error } ) => {
                    const response = postResponses[ url ];
                    if ( response instanceof Error ) {
                        error( response );
                    } else {
                        next( response || { message: 'OK' } );
                    }
                },
            };
        },
    };

    const document = {
        addEventListener: () => {},
        removeEventListener: () => {},
        querySelectorAll: () => [],
        querySelector: ( selector ) => {
            if ( selector.includes( '.intermediate-dropzone' ) ) return hoveredIntermediate;
            if ( selector.includes( '.ns-drop-zone' ) ) return hoveredDrop;
            return null;
        },
    };

    const sandbox = {
        __: ( key ) => zh[ key ] || key,
        popupCloser: () => {},
        popupResolver: () => {},
        Popup: {
            show: ( component, params ) => {
                confirmations.push( params );
                params.onAction?.( confirmAction );
            },
        },
        nsHttpClient,
        nsSnackBar: {
            success: ( message ) => snackbars.push( { type: 'success', message } ),
            error: ( message ) => snackbars.push( { type: 'error', message } ),
        },
        nsEvent: { emit: ( event ) => events.push( event ) },
        nsCurrency: ( value ) => `${ value } CNY`,
        nsDropzone: { name: 'ns-dropzone' },
        nsDraggable: { name: 'ns-draggable' },
        nsConfirmPopup: { name: 'ns-pos-confirm-popup' },
        document,
        JSON,
        Math,
        Number,
        String,
        Array,
        console,
    };

    vm.runInNewContext(
        script.replace( /^\s*import .*?;\s*$/gm, '' ).replace( /export default\s*/, 'globalThis.__component = ' ),
        sandbox
    );

    const component = sandbox.__component;
    const ctx = {
        ...component.data(),
        ...component.methods,
    };

    return { component, ctx, gets, posts, events, snackbars, confirmations };
};

test( 'template uses POS item cards, data-id matching and restore default order', () => {
    assert.match( script, /\/api\/categories\/pos\/\$\{ categoryId \}/ );
    assert.match( script, /\/api\/categories\/pos'/ );
    assert.doesNotMatch( script, /\/api\/categories\/\$\{categoryId \|\| ''\}\?parent=/ );
    assert.doesNotMatch( script, /\/api\/categories\/\$\{categoryId\}\/products/ );
    assert.match( template, /:data-id="item\.id"/ );
    assert.match( template, /productImage\( item \)/ );
    assert.match( template, /formatPrice\( item \)/ );
    assert.equal( ( template.match( /canNavigateInto\(item\)/g ) || [] ).length, 2 );
    assert.match( template, /Restore Default Order/ );
    assert.match( template, /Custom order applies only when POS sort is set to Default/ );
    assert.match( script, /getAttribute\('data-id'\)/ );
    assert.doesNotMatch( script, /querySelector\('\.font-semibold'\)/ );
    assert.equal( zh[ 'Restore Default Order' ], '恢复默认顺序' );
    assert.equal( zh[ 'Platform-level items can only be reordered by a super admin.' ], '平台级项目仅超级管理员可排序。' );
} );

test( 'loadItems reads level 1, level 2 and POS-visible products from POS endpoints', () => {
    const l1 = { id: 275, name: '零食', parent_id: null, store_id: null, position: 0 };
    const l2 = { id: 276, name: '膨化食品', parent_id: 275, store_id: null, position: 0 };
    const visibleProduct = { id: 501, name: '糖果', position: 0, store_id: null, unit_quantities: [ { sale_price: 12 } ] };
    const responses = {
        '/api/categories/pos': {
            can_reorder_platform: true,
            level1Categories: [ l1 ],
            level2Categories: [],
            products: [],
        },
        '/api/categories/pos/275': {
            can_reorder_platform: true,
            level1Categories: [ l1 ],
            level2Categories: [ l2 ],
            selectedCategory: l1,
            products: [],
        },
        '/api/categories/pos/276': {
            can_reorder_platform: true,
            level1Categories: [ l1 ],
            level2Categories: [ l2 ],
            selectedCategory: l2,
            products: [ visibleProduct ],
        },
    };
    const { ctx, gets } = createComponent( { responses } );

    ctx.loadItems( null );
    assert.equal( ctx.itemType, 'category' );
    assert.deepEqual( ctx.items.map( i => i.id ), [ 275 ] );
    assert.equal( ctx.canReorderPlatform, true );

    ctx.breadcrumb.push( l1 );
    ctx.loadItems( 275 );
    assert.equal( ctx.itemType, 'category' );
    assert.deepEqual( ctx.items.map( i => i.id ), [ 276 ] );

    ctx.breadcrumb.push( l2 );
    ctx.loadItems( 276 );
    assert.equal( ctx.itemType, 'product' );
    assert.deepEqual( ctx.items.map( i => i.id ), [ 501 ] );
    assert.equal( ctx.formatPrice( visibleProduct ), '12 CNY' );
    assert.deepEqual( gets, [ '/api/categories/pos', '/api/categories/pos/275', '/api/categories/pos/276' ] );
} );

test( 'drag swap uses data-id so duplicate product names never mismatch', () => {
    const a = { id: 11, name: '糖果', position: 0, store_id: null };
    const b = { id: 22, name: '糖果', position: 1, store_id: null };
    const hoveredDrop = {
        querySelector: () => ( { getAttribute: () => '22' } ),
        setAttribute: () => {},
    };
    const { ctx } = createComponent( {
        responses: { '/api/categories/pos': { can_reorder_platform: true, level1Categories: [ a, b ] } },
        hoveredDrop,
    } );
    ctx.loadItems( null );

    ctx.handleEndDragging( a, 0 );
    assert.deepEqual( ctx.items.map( item => item.id ), [ 22, 11 ] );
    assert.equal( ctx.hasChanges, true );
} );

test( 'saveOrder submits visible draggable ids with position=index and clears POS grid cache', () => {
    const items = [ { id: 11, name: '糖果', position: 0 }, { id: 22, name: '糖果', position: 1 } ];
    const { ctx, posts, events } = createComponent( {
        responses: {
            '/api/categories/pos': { can_reorder_platform: true, level1Categories: [ { id: 275, name: '零食', parent_id: 275, store_id: null } ] },
            '/api/categories/pos/275': { can_reorder_platform: true, selectedCategory: { id: 275, parent_id: 275 }, products: items },
        },
        postResponses: { '/api/products/reorder': { message: 'saved' } },
    } );
    ctx.loadItems( 275 );
    ctx.items = [ items[ 1 ], items[ 0 ] ];
    ctx.checkForChanges();
    ctx.saveOrder();

    assert.equal( posts.length, 1 );
    assert.equal( posts[ 0 ].url, '/api/products/reorder' );
    assert.deepEqual( plain( posts[ 0 ].payload ), { items: [ { id: 22, position: 0 }, { id: 11, position: 1 } ], reset: false } );
    assert.deepEqual( plain( events ), [ { identifier: 'ns-pos-categories-cache-clear' } ] );
    assert.equal( ctx.hasChanges, false );
} );

test( 'restore default order confirms and posts reset flag then clears cache', () => {
    const items = [ { id: 11, name: '糖果', position: 3 }, { id: 22, name: '糖果', position: 5 } ];
    const { ctx, posts, events, confirmations } = createComponent( {
        responses: {
            '/api/categories/pos': { can_reorder_platform: true, level1Categories: [ { id: 275, name: '零食', parent_id: 275, store_id: null } ] },
            '/api/categories/pos/275': { can_reorder_platform: true, selectedCategory: { id: 275, parent_id: 275 }, products: items },
        },
        postResponses: { '/api/products/reorder': { message: 'reset' } },
    } );
    ctx.loadItems( 275 );
    ctx.resetDefaultOrder();

    assert.equal( confirmations.length, 1 );
    assert.equal( confirmations[ 0 ].title, '恢复默认顺序' );
    assert.equal( posts[ 0 ].url, '/api/products/reorder' );
    assert.deepEqual( plain( posts[ 0 ].payload ), { items: [ { id: 11 }, { id: 22 } ], reset: true } );
    assert.deepEqual( plain( events ), [ { identifier: 'ns-pos-categories-cache-clear' } ] );
} );

test( 'store-side view locks platform-level items and only submits store-private ones', () => {
    const platform = { id: 1, name: '平台分类', store_id: null, position: 0 };
    const own = { id: 54, name: '店铺分类', store_id: 7, position: 0 };
    const { ctx, posts } = createComponent( {
        responses: {
            '/api/categories/pos': { can_reorder_platform: false, level1Categories: [ platform, own ] },
        },
    } );
    ctx.loadItems( null );

    assert.equal( ctx.canReorderPlatform, false );
    assert.equal( ctx.canDragItem( platform ), false );
    assert.equal( ctx.canDragItem( own ), true );
    ctx.items = [ own, platform ];
    ctx.saveOrder();

    assert.deepEqual( plain( posts[ 0 ].payload.items ), [ { id: 54, position: 0 } ] );
} );

test( 'POS grid clears its 5-minute category cache on cache-clear event', () => {
    const grid = read( 'resources/ts/pages/dashboard/pos/ns-pos-grid.vue' );
    assert.match( grid, /categoryCacheTtl: 5 \* 60 \* 1000/ );
    assert.match( grid, /categoryCacheLimit: 20/ );
    assert.match( grid, /identifier === 'ns-pos-categories-cache-clear'[\s\S]{0,120}this\.categoryCache\.clear\(\);\s*this\.refreshCurrentCategory\(\);/ );
} );
