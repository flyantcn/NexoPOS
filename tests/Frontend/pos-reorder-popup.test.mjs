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

const createComponent = ( { responses = {}, postResponses = {}, confirmAction = true, hoveredDrop = null } = {} ) => {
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
            if ( selector.includes( '.ns-drop-zone[hovered="true"]' ) ) return hoveredDrop;
            if ( selector.includes( '.reorder-products-grid' ) ) return { querySelector: () => hoveredDrop };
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
        setTimeout: () => {},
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

test( 'category and product grids match POS classes, drag handles and expand/collapse labels', () => {
    assert.match( template, /reorder-level1-grid grid grid-cols-6 gap-2/ );
    assert.match( template, /reorder-level2-grid grid grid-cols-6 gap-2/ );
    assert.match( template, /reorder-products-grid grid grid-cols-2 sm:grid-cols-3 md:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 gap-1/ );
    assert.match( template, /widget-handle cursor-move w-full min-w-0 flex items-center justify-center rounded border px-2 py-2 text-sm/ );
    assert.match( template, /:title="item\.name"/ );
    assert.match( template, /<span class="truncate">\{\{ item\.name \}\}<\/span>/ );
    assert.doesNotMatch( template, /la-lock/ );
    assert.doesNotMatch( template, /Platform-level \(read-only\)/ );
    assert.doesNotMatch( template, /Platform-level items can only be reordered/ );
    assert.doesNotMatch( script, /canReorderPlatform/ );
    assert.doesNotMatch( script, /can_reorder_platform/ );
    assert.match( template, /widget-handle cell-item w-full h-28 cursor-move border border-pos-button-edge flex flex-row overflow-hidden relative bg-white hover:bg-box-background/ );
    assert.match( template, /object-cover h-full w-full/ );
    assert.match( template, /break-words text-fontcolor/ );
    assert.match( template, /:data-id="item\.id"/ );
    assert.match( template, /:class="categoriesExpanded \? 'max-h-\[45vh\]' : 'max-h-24'"/ );
    assert.match( template, /Expand All Categories/ );
    assert.match( template, /Collapse Categories/ );
    assert.match( script, /getAttribute\('data-id'\)/ );
    assert.doesNotMatch( script, /querySelector\('\.font-semibold'\)/ );
    assert.equal( zh[ 'Expand All Categories' ], '展开全部分类' );
    assert.equal( zh[ 'Collapse Categories' ], '收起分类' );
    assert.equal( zh[ 'Restore default order for the current list? The store custom order for this list will be cleared.' ], '恢复当前列表的默认顺序？本店该列表的自定义排序将被清除。' );
} );

test( 'categoryTabClass matches POS active and inactive button styles', () => {
    const { ctx } = createComponent();
    assert.equal( ctx.categoryTabClass( true ), 'border-blue-500 bg-blue-50 text-blue-700 font-semibold' );
    assert.equal( ctx.categoryTabClass( false ), 'border-gray-300 bg-white text-gray-700' );
} );

test( 'loadRoot reads POS level 1 and loadItems reads POS level 2 and visible products', () => {
    const l1 = { id: 275, name: '零食', parent_id: null, store_id: null, position: 0 };
    const l2 = { id: 350, name: '日用杂项', parent_id: 281, store_id: 7, position: 0 };
    const visibleProduct = { id: 501, name: '糖果', position: 0, store_id: 7, unit_quantities: [ { sale_price: 12 } ] };
    const responses = {
        '/api/categories/pos': {
            can_reorder_platform: true,
            level1Categories: [ l1 ],
        },
        '/api/categories/pos/275': {
            can_reorder_platform: true,
            currentCategory: l1,
            selectedCategory: l1,
            level2Categories: [ l2 ],
            products: [],
        },
        '/api/categories/pos/350': {
            can_reorder_platform: true,
            selectedCategory: l2,
            level2Categories: [],
            products: [ visibleProduct ],
        },
    };
    const { ctx, gets } = createComponent( { responses } );

    ctx.loadRoot();
    assert.deepEqual( plain( ctx.level1Categories.map( i => i.id ) ), [ 275 ] );
    assert.equal( ctx.activeScope, 'level1' );

    ctx.selectCategory( l1, 'level1' );
    assert.deepEqual( plain( ctx.level2Categories.map( i => i.id ) ), [ 350 ] );
    assert.equal( ctx.activeScope, 'level2' );

    ctx.selectCategory( l2, 'level2' );
    assert.deepEqual( plain( ctx.products.map( i => i.id ) ), [ 501 ] );
    assert.equal( ctx.activeScope, 'products' );
    assert.equal( ctx.formatPrice( visibleProduct ), '12 CNY' );
    assert.deepEqual( gets, [ '/api/categories/pos', '/api/categories/pos/275', '/api/categories/pos/350' ] );
} );

test( 'toggleCategories switches collapsed and expanded state', () => {
    const { ctx } = createComponent();
    assert.equal( ctx.categoriesExpanded, false );
    ctx.toggleCategories();
    assert.equal( ctx.categoriesExpanded, true );
    ctx.toggleCategories();
    assert.equal( ctx.categoriesExpanded, false );
} );

test( 'drag swap uses data-id so duplicate product names never mismatch', () => {
    const a = { id: 11, name: '打火机', position: 0, store_id: 7 };
    const b = { id: 22, name: '打火机', position: 1, store_id: 7 };
    const hoveredDrop = {
        querySelector: () => ( { getAttribute: () => '22' } ),
        setAttribute: () => {},
    };
    const { ctx } = createComponent( { hoveredDrop } );
    ctx.products = [ a, b ];
    ctx.originalProducts = plain( ctx.products );

    ctx.handleEndDragging( a, 0, 'products' );
    assert.deepEqual( plain( ctx.products.map( item => item.id ) ), [ 22, 11 ] );
    assert.equal( ctx.hasChanges, true );
    assert.equal( ctx.activeScope, 'products' );
} );

test( 'saveOrder submits visible draggable ids with position=index and clears POS grid cache', () => {
    const items = [ { id: 11, name: '打火机', position: 0 }, { id: 22, name: '打火机', position: 1 } ];
    const { ctx, posts, events } = createComponent( {
        postResponses: { '/api/products/reorder': { message: 'saved' } },
    } );
    ctx.products = [ items[ 1 ], items[ 0 ] ];
    ctx.originalProducts = plain( items );
    ctx.activeScope = 'products';
    ctx.checkForChanges();
    ctx.saveOrder();

    assert.equal( posts.length, 1 );
    assert.equal( posts[ 0 ].url, '/api/products/reorder' );
    assert.deepEqual( plain( posts[ 0 ].payload ), { items: [ { id: 22, position: 0 }, { id: 11, position: 1 } ], reset: false } );
    assert.deepEqual( plain( events ), [ { identifier: 'ns-pos-categories-cache-clear' } ] );
    assert.equal( ctx.hasChanges, false );
} );

test( 'restore default order confirms and posts reset flag then clears cache', () => {
    const items = [ { id: 11, name: '打火机', position: 3 }, { id: 22, name: '打火机', position: 5 } ];
    const { ctx, posts, events, confirmations } = createComponent( {
        responses: {
            '/api/categories/pos/350': { selectedCategory: { id: 350, parent_id: 281 }, products: items },
        },
        postResponses: { '/api/products/reorder': { message: 'reset' } },
    } );
    ctx.products = items;
    ctx.originalProducts = plain( items );
    ctx.selectedCategory = { id: 350, parent_id: 281 };
    ctx.activeScope = 'products';
    ctx.resetDefaultOrder();

    assert.equal( confirmations.length, 1 );
    assert.equal( confirmations[ 0 ].title, '恢复默认顺序' );
    assert.equal( confirmations[ 0 ].message, '恢复当前列表的默认顺序？本店该列表的自定义排序将被清除。' );
    assert.equal( posts[ 0 ].url, '/api/products/reorder' );
    assert.deepEqual( plain( posts[ 0 ].payload ), { items: [ { id: 11 }, { id: 22 } ], reset: true } );
    assert.deepEqual( plain( events ), [ { identifier: 'ns-pos-categories-cache-clear' } ] );
} );

test( 'platform-level items are draggable and included in the saved payload', () => {
    const platform = { id: 1, name: '平台分类', store_id: null, position: 0 };
    const own = { id: 54, name: '店铺分类', store_id: 7, position: 0 };
    const { ctx, posts } = createComponent( {
        responses: {
            '/api/categories/pos': { can_reorder_platform: false, level1Categories: [ platform, own ] },
        },
    } );
    ctx.loadRoot();

    assert.equal( ctx.canDragItem( platform ), true );
    assert.equal( ctx.canDragItem( own ), true );
    ctx.level1Categories = [ own, platform ];
    ctx.checkForChanges();
    ctx.saveOrder();

    assert.equal( posts[ 0 ].url, '/api/categories/reorder' );
    assert.deepEqual( plain( posts[ 0 ].payload.items ), [ { id: 54, position: 0 }, { id: 1, position: 1 } ] );
} );

test( 'POS grid clears its 5-minute category cache on cache-clear event', () => {
    const grid = read( 'resources/ts/pages/dashboard/pos/ns-pos-grid.vue' );
    assert.match( grid, /categoryCacheTtl: 5 \* 60 \* 1000/ );
    assert.match( grid, /categoryCacheLimit: 20/ );
    assert.match( grid, /identifier === 'ns-pos-categories-cache-clear'[\s\S]{0,120}this\.categoryCache\.clear\(\);\s*this\.refreshCurrentCategory\(\);/ );
} );
