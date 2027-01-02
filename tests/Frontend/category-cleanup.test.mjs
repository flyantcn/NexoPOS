import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import test from 'node:test';

const read = ( path ) => readFileSync( new URL( '../../' + path, import.meta.url ), 'utf8' );
const popup = read( 'resources/ts/popups/ns-category-cleanup-popup.vue' );
const button = read( 'resources/ts/components/ns-category-cleanup-button.vue' );
const routes = read( 'modules/NsMultiStore/Routes/api.php' );
const zh = JSON.parse( read( 'lang/zh.json' ) );

const items = [
    { id: 1, name: '测试分类', products_count: 0, is_platform: true, analysis_kind: 'platform', recommended_action: 'none', reason: '平台级/非店铺私有分类，不可停用或删除', can_disable: false, can_delete: false },
    { id: 26, name: '不显示', products_count: 0, is_platform: false, analysis_kind: 'noise-empty', recommended_action: 'disable', reason: '噪声类空分类', can_disable: true, can_delete: true },
    { id: 39, name: '低温奶酪', products_count: 0, is_platform: false, analysis_kind: 'empty', recommended_action: 'disable', reason: '空分类', can_disable: true, can_delete: true },
    { id: 23, name: '1-5元', products_count: 69, is_platform: false, analysis_kind: 'noise-has-products', recommended_action: 'none', reason: '有商品，停用后 POS 分类筛选不可见此分类商品', can_disable: true, can_delete: false },
    { id: 55, name: '饮料', products_count: 32, is_platform: false, analysis_kind: 'duplicate', recommended_action: 'none', reason: '名称与 268 饮料 重复', can_disable: true, can_delete: false },
    { id: 2, name: '默认分类', products_count: 845, is_platform: false, analysis_kind: 'in-use', recommended_action: 'keep', reason: '默认分类', can_disable: true, can_delete: false },
    { id: 281, name: '日用', products_count: 0, is_platform: true, analysis_kind: 'platform', recommended_action: 'none', reason: '平台级/非店铺私有分类，不可停用或删除', can_disable: false, can_delete: false },
    { id: 268, name: '饮料', products_count: 60, is_platform: true, analysis_kind: 'platform', recommended_action: 'none', reason: '平台级/非店铺私有分类，不可停用或删除', can_disable: false, can_delete: false },
];

const createInstance = ( overrides = {}, calls = [] ) => {
    const script = popup.slice( popup.indexOf( '<script>' ) + '<script>'.length, popup.indexOf( '</script>' ) );
    const body = script.replace( /^import .*?;\s*$/gm, '' ).replace( 'export default', 'component =' ) + '\ncomponent;';
    const http = {
        post: ( url, data ) => ( {
            subscribe: handlers => {
                calls.push( { url, data } );
                if ( url.endsWith( '/analyze' ) ) {
                    handlers.next( {
                        status: 'success',
                        data: {
                            items,
                            summary: { total: 172, cleanable: 38, empty: 35, noise_empty: 3, noise_has_products: 13, duplicate: 13, in_use: 57, platform: 51 },
                        },
                    } );
                } else {
                    handlers.next( {
                        status: 'success',
                        data: {
                            action: data?.action || 'disable',
                            success: 2,
                            failed: 0,
                            details: [],
                        },
                    } );
                }
            },
        } ),
    };
    const component = vm.runInNewContext( body, {
        nsHttpClient: http,
        nsSnackBar: { success: () => {}, error: () => {} },
        popupCloser: function() {
            calls.push( { type: 'popupCloser', target: this } );
        },
        popupResolver: function() {
            calls.push( { type: 'popupResolver', target: this } );
        },
        __: ( key ) => zh[ key ] || key,
        component: null,
    } );

    const instance = {
        ...component.data.call( {} ),
        ...overrides,
    };
    for ( const [ key, descriptor ] of Object.entries( component.computed ) ) {
        const getter = typeof descriptor === 'function' ? descriptor : descriptor.get;
        Object.defineProperty( instance, key, { get: () => getter.call( instance ), configurable: true } );
    }
    for ( const [ key, method ] of Object.entries( component.methods ) ) {
        instance[ key ] = method.bind( instance );
    }

    instance.__component = component;
    instance.__mounted = () => component.mounted.call( instance );

    return instance;
};

test( 'cleanup UI uses standard popup box, header close button and Chinese labels', () => {
    assert.match( popup, /class="[^"]*ns-box[^"]*"[^>]*id="category-cleanup-popup"|id="category-cleanup-popup"[^>]*class="[^"]*ns-box/ );
    assert.match( popup, /ns-box-header/ );
    assert.match( popup, /ns-box-body/ );
    assert.match( popup, /ns-box-footer/ );
    assert.match( popup, /<ns-close-button @click="close\(\)"><\/ns-close-button>/ );
    assert.match( popup, /props: \[ 'popup', 'cleanupUrl', 'canDelete', 'onRefresh' \]/ );
    assert.match( popup, /import popupCloser from '~\/libraries\/popup-closer';/ );
    assert.match( popup, /import popupResolver from '~\/libraries\/popup-resolver';/ );
    assert.match( popup, /this\.popupCloser\(\);/ );
    assert.match( popup, /this\.popup\.close\(\);/ );
    assert.doesNotMatch( popup, /popupCloser\(\s*Popup\s*\)/ );
    assert.doesNotMatch( popup, /class="[^"]*ns-popup/ );
    assert.match( popup, /id="cleanup-summary"/ );
    assert.match( popup, /id="cleanup-list"/ );
    assert.match( popup, /id="cleanup-confirm"/ );
    assert.match( popup, /id="cleanup-delete-hint"/ );
    assert.match( popup, /id="cleanup-result-summary"/ );
    assert.match( popup, /id="cleanup-mode-note"/ );
    assert.match( popup, /:disabled="! item\.can_disable"/ );
    assert.match( popup, /result\.action === 'delete'/ );
    assert.match( button, /__\( 'Category Cleanup' \)/ );
    assert.match( routes, /post\( 'products\/categories\/cleanup\/analyze'/ );
    assert.match( routes, /post\( 'products\/categories\/cleanup\/execute'/ );
    assert.equal( zh[ 'Category Cleanup' ], '分类清理' );
    assert.equal( zh[ 'Confirm Delete' ], '确认删除' );
    assert.equal( zh[ 'Platform Locked' ], '平台级不可操作' );
    assert.equal( zh[ 'Disable Selected' ], '停用所选' );
    assert.equal( zh[ 'categories' ], '个分类' );
    assert.match( zh[ 'hidden from POS category list, can be re-enabled' ], /POS 分类列表隐藏/ );
    assert.match( zh[ 'By default, cleanup only disables categories: they are hidden from the POS category list but can be re-enabled later. Deletion is only available for empty store-owned categories with no references and cannot be undone.' ], /默认仅停用分类/ );
} );

test( 'default selection picks empty and noise-empty only; platform disabled', () => {
    const instance = createInstance( { canDelete: true } );
    instance.loadAnalysis();

    assert.equal( instance.summary.total, 172 );
    assert.deepEqual( instance.selectedIds, [ 26, 39 ] );
    assert.equal( instance.selectedItems.length, 2 );
    assert.equal( instance.deleteAllowed, true );
    assert.equal( instance.action, 'disable' );
    assert.equal( items.find( i => i.id === 281 ).can_disable, false );
    assert.ok( ! instance.selectedIds.includes( 1 ) );
    assert.ok( ! instance.selectedIds.includes( 281 ) );

    instance.search = '饮料';
    assert.deepEqual( instance.filteredItems.map( i => i.id ), [ 55, 268 ] );
    instance.search = '';
    instance.kindFilter = 'noise-has-products';
    assert.deepEqual( instance.filteredItems.map( i => i.id ), [ 23 ] );
} );

test( 'delete is only available when all selected are empty store-private categories', () => {
    const instance = createInstance( { canDelete: true } );
    instance.loadAnalysis();

    instance.selectedIds = [ 26, 39 ];
    assert.equal( instance.deleteAllowed, true );
    assert.equal( instance.executeLabel, '停用所选 (2)' );
    instance.chooseAction( 'delete' );
    assert.equal( instance.action, 'delete' );
    assert.equal( instance.executeLabel, '删除所选 (2)' );

    instance.selectedIds = [ 26, 23 ];
    assert.equal( instance.deleteAllowed, false );
    instance.openConfirm();
    assert.equal( instance.action, 'disable' );
    instance.confirmOpen = false;
    assert.match( instance.deleteDisabledReason, /仅可停用/ );

    instance.selectedIds = [ 26, 281 ];
    assert.equal( instance.deleteAllowed, false );

    const noDeleteRight = createInstance( { canDelete: false } );
    noDeleteRight.loadAnalysis();
    noDeleteRight.selectedIds = [ 26 ];
    assert.equal( noDeleteRight.deleteAllowed, false );
    assert.match( noDeleteRight.deleteDisabledReason, /没有删除分类的权限/ );
} );

test( 'second confirmation lists names and executes cleanup then refreshes', () => {
    const calls = [];
    let refreshed = 0;
    const instance = createInstance( {
        canDelete: true,
        onRefresh: () => { refreshed++; },
    }, calls );
    instance.loadAnalysis();

    instance.selectedIds = [ 26, 39 ];
    instance.chooseAction( 'delete' );
    instance.openConfirm();
    assert.equal( instance.confirmOpen, true );
    assert.equal( instance.confirmTitle, '确认删除 (2)' );
    assert.equal( instance.confirmNames, '不显示、低温奶酪' );

    instance.confirmExecute();
    assert.equal( instance.confirmOpen, false );
    assert.equal( instance.result.success, 2 );
    assert.equal( instance.result.action, 'delete' );
    assert.equal( instance.action, 'disable' );
    assert.equal( refreshed, 1 );
    assert.equal( calls.length, 3 );
    assert.equal( calls[ 1 ].url, '/api/products/categories/cleanup/execute' );
    assert.equal( calls[ 1 ].data.action, 'delete' );
    assert.deepEqual( Array.from( calls[ 1 ].data.ids ), [ 26, 39 ] );
} );

test( 'popup is bound to ESC via popupCloser on mount and closes through popup.close()', () => {
    const calls = [];
    let closed = 0;
    const instance = createInstance( {
        popup: { hash: 'popup-test', close: () => { closed++; } },
    }, calls );

    assert.equal( typeof instance.__component.methods.popupCloser, 'function' );
    assert.equal( typeof instance.popupCloser, 'function' );
    assert.ok( instance.__component.methods.popupResolver );

    instance.__mounted();
    assert.equal( calls[ 0 ].type, 'popupCloser' );
    assert.equal( calls[ 0 ].target, instance );
    assert.match( calls[ 1 ].url, /\/analyze$/ );

    instance.close();
    assert.equal( closed, 1 );
} );
