import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import test from 'node:test';

const read = ( path ) => readFileSync( new URL( '../../' + path, import.meta.url ), 'utf8' );

const popup = read( 'resources/ts/popups/ns-auto-category-rules-popup.vue' );
const button = read( 'resources/ts/components/ns-auto-category-rules-button.vue' );
const components = read( 'resources/ts/components/components.ts' );
const provider = read( 'modules/NsMultiStore/Providers/NsMultiStoreServiceProvider.php' );
const routes = read( 'modules/NsMultiStore/Routes/api.php' );
const zh = JSON.parse( read( 'lang/zh.json' ) );

const loadComponent = () => {
    const script = popup.slice( popup.indexOf( '<script>' ) + '<script>'.length, popup.indexOf( '</script>' ) );
    const body = script.replace( /^import .*?;\s*$/gm, '' ).replace( 'export default', 'component =' ) + '\ncomponent;';

    return vm.runInNewContext( body, {
        nsHttpClient: {},
        nsSnackBar: {},
        Popup: {},
        nsConfirmPopup: {},
        popupCloser: () => {},
        __: ( key ) => zh[ key ] || key,
        component: null,
    } );
};

const createInstance = ( overrides = {} ) => {
    const component = loadComponent();
    const instance = { ...component.data.call( { popup: { params: {} } } ), isLoading: false, ...overrides };

    for ( const [ key, descriptor ] of Object.entries( component.computed ) ) {
        const getter = typeof descriptor === 'function' ? descriptor : descriptor.get;

        Object.defineProperty( instance, key, {
            get: () => getter.call( instance ),
            configurable: true,
        } );
    }

    for ( const [ key, method ] of Object.entries( component.methods ) ) {
        instance[ key ] = method.bind( instance );
    }

    return { component, instance };
};

test( 'category rules button is registered and injected into category CRUD header', () => {
    assert.match( button, /Auto Category Rules/ );
    assert.match( button, /nsAutoCategoryRulesPopup/ );
    assert.match( components, /import nsAutoCategoryRulesButton from '\.\/ns-auto-category-rules-button\.vue'/ );
    assert.match( components, /nsAutoCategoryRulesButton,/ );
    assert.match( provider, /ProductCategoryCrud::class \. '@getHeaderButtons'/ );
    assert.match( provider, /\$buttons\[\] = 'nsAutoCategoryRulesButton'/ );
    assert.match( provider, /\[ 'autoCategoryRulesUrl' \] = ns\(\)->url\( '\/api\/products\/category-auto-rules' \)/ );
    assert.match( routes, /get\( 'products\/category-auto-rules'/ );
    assert.match( routes, /put\( 'products\/category-auto-rules'/ );
    assert.match( routes, /post\( 'products\/category-auto-rules\/preview'/ );
    assert.match( routes, /post\( 'products\/category-auto-rules\/execute'/ );
} );

test( 'popup renders mode switch, source multi-select, children switch, target single-select, preview and execute', () => {
    assert.match( popup, /id="rules-mode"/ );
    assert.match( popup, /id="source-category-tree"/ );
    assert.match( popup, /id="include-children" type="checkbox" v-model="includeChildren"/ );
    assert.match( popup, /id="target-category-tree"/ );
    assert.match( popup, /type="radio" name="auto-category-target" :value="category\.id" v-model="targetId"/ );
    assert.match( popup, /id="rules-preview"/ );
    assert.match( popup, /id="rules-result"/ );
    assert.match( popup, /max-h-40 overflow-y-auto/ );
    assert.match( popup, /Popup\.show\( nsConfirmPopup/ );
    assert.match( popup, /\/api\/crud\/ns\.products-categories\?per_page=1000/ );
    assert.match( popup, /:disabled="! canPreview/ );
    assert.match( popup, /:disabled="! canExecute/ );
    assert.equal( zh[ 'Auto Category Rules' ], '分类自动管理' );
    assert.equal( zh[ 'The target category cannot be a source category or its descendant.' ], '目标分类不能是源分类或其子分类。' );
} );

test( 'source category selection recursively includes descendants when enabled', () => {
    const categories = [
        { id: 1, name: 'Root', parent_id: 0 },
        { id: 2, name: 'Child', parent_id: 1 },
        { id: 3, name: 'Grandchild', parent_id: 2 },
        { id: 4, name: 'Other', parent_id: 0 },
    ];
    const { instance } = createInstance( { categories, sourceIds: [ 1 ], includeChildren: true } );

    assert.deepEqual( Array.from( instance.selectedCategoryIds() ).sort( ( a, b ) => a - b ), [ 1, 2, 3 ] );
    instance.includeChildren = false;
    assert.deepEqual( Array.from( instance.selectedCategoryIds() ), [ 1 ] );
    assert.deepEqual( Array.from( instance.orderedCategories.map( c => c.id ) ), [ 1, 2, 3, 4 ] );
    assert.equal( instance.orderedCategories[ 2 ].level, 2 );
} );

test( 'validation rejects empty source, missing target, and target equal to source or descendant', () => {
    const categories = [
        { id: 1, name: 'Root', parent_id: 0 },
        { id: 2, name: 'Child', parent_id: 1 },
        { id: 3, name: 'Grandchild', parent_id: 2 },
        { id: 4, name: 'Target', parent_id: 0 },
    ];
    const { instance } = createInstance( { categories, sourceIds: [], targetId: null, includeChildren: true } );

    assert.equal( instance.validateLocal(), zh[ 'Please select at least one source category.' ] );
    instance.sourceIds = [ 1 ];
    assert.equal( instance.validateLocal(), zh[ 'Please select a target category.' ] );
    instance.targetId = 1;
    assert.equal( instance.validateLocal(), zh[ 'The target category cannot be a source category or its descendant.' ] );
    instance.targetId = 3;
    assert.equal( instance.validateLocal(), zh[ 'The target category cannot be a source category or its descendant.' ] );
    instance.includeChildren = false;
    assert.equal( instance.validateLocal(), zh[ 'The target category cannot be a source category or its descendant.' ] );
    instance.includeChildren = true;
    instance.targetId = 4;
    assert.equal( instance.validateLocal(), null );
    assert.equal( instance.canPreview, true );
    assert.equal( instance.canExecute, false );
    assert.deepEqual( JSON.parse( JSON.stringify( instance.rulePayload() ) ), {
        mode: 'include',
        category_ids: [ 1 ],
        include_children: true,
        target_category_id: 4,
    } );
} );

test( 'preview required before execute and search filters keep ancestor context', () => {
    const categories = [
        { id: 1, name: 'Root', parent_id: 0 },
        { id: 2, name: 'Child', parent_id: 1 },
        { id: 4, name: 'Target', parent_id: 0 },
    ];
    const { component, instance } = createInstance( { categories, sourceIds: [ 1 ], targetId: 4, includeChildren: true } );

    instance.search = 'Child';
    assert.deepEqual( Array.from( instance.visibleTree.map( c => c.id ) ), [ 1, 2 ] );
    assert.equal( instance.targetName, 'Target' );
    assert.equal( instance.canExecute, false );

    instance.preview = { total: 7, page: 1, per_page: 15, items: [] };
    assert.equal( instance.canExecute, true );
    assert.ok( component.watch.mode && component.watch.sourceIds && component.watch.includeChildren && component.watch.targetId );
    instance.mode = 'exclude';
    instance.resetPreview();
    assert.equal( instance.preview, null );
} );
