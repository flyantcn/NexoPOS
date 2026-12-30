import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import test from 'node:test';

const read = ( path ) => readFileSync( new URL( '../../' + path, import.meta.url ), 'utf8' );

const popup = read( 'resources/ts/popups/ns-auto-category-rules-popup.vue' );
const routes = read( 'modules/NsMultiStore/Routes/api.php' );
const zh = JSON.parse( read( 'lang/zh.json' ) );

const loadComponent = ( http = {} ) => {
    const script = popup.slice( popup.indexOf( '<script>' ) + '<script>'.length, popup.indexOf( '</script>' ) );
    const body = script.replace( /^import .*?;\s*$/gm, '' ).replace( 'export default', 'component =' ) + '\ncomponent;';

    return vm.runInNewContext( body, {
        nsHttpClient: http,
        nsSnackBar: { success: () => {}, error: () => {} },
        Popup: { show: () => {} },
        nsConfirmPopup: {},
        popupCloser: () => {},
        __: ( key ) => zh[ key ] || key,
        component: null,
    } );
};

const createInstance = ( overrides = {}, http = {} ) => {
    const component = loadComponent( http );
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

test( 'suggestion mode UI exposes scope, gap categories, dictionary, confidence filter and unmatched list', () => {
    assert.match( popup, /id="rules-target-mode"/ );
    assert.match( popup, /id="rules-target-scope"/ );
    assert.match( popup, /id="rules-dictionary"/ );
    assert.match( popup, /createGapCategories\(\)/ );
    assert.match( popup, /id="rules-confidence-filter"/ );
    assert.match( popup, /id="rules-confirm-suggestions"/ );
    assert.match( popup, /id="rules-unmatched"/ );
    assert.match( popup, /updateSuggestion\( item\.id, \$event\.target\.value \)/ );
    assert.match( popup, /\{\{ __\( 'Suggested Category' \) \}\}/ );
    assert.match( popup, /\{\{ __\( 'Match Keyword' \) \}\}/ );
    assert.match( popup, /\{\{ __\( 'Confidence' \) \}\}/ );
    assert.match( routes, /get\( 'products\/category-auto-rules\/suggestion-config'/ );
    assert.match( routes, /post\( 'products\/category-auto-rules\/gap-categories'/ );
    assert.equal( zh[ 'System Suggested' ], '系统推荐' );
    assert.equal( zh[ 'Unmatched Products' ], '未匹配商品' );
    assert.equal( zh[ 'Confirm Suggestions' ], '批量确认建议' );
} );

test( 'manual payload stays unchanged while suggested payload carries mode, scope, overrides and snapshot', () => {
    const { instance } = createInstance( {
        sourceIds: [ 2 ],
        targetId: 278,
    } );

    assert.deepEqual( JSON.parse( JSON.stringify( instance.rulePayload() ) ), {
        mode: 'include',
        category_ids: [ 2 ],
        include_children: true,
        target_category_id: 278,
    } );

    instance.targetMode = 'suggested';
    instance.targetId = null;
    instance.keywordOverrides = { 278: [ '特制棉花糖' ] };
    instance.suggestionSnapshot = { 10: 275, 11: null };

    assert.deepEqual( JSON.parse( JSON.stringify( instance.rulePayload() ) ), {
        mode: 'include',
        category_ids: [ 2 ],
        include_children: true,
        target_category_id: null,
        target_mode: 'suggested',
        target_scope: 'standard',
        keyword_overrides: { 278: [ '特制棉花糖' ] },
        suggestion_snapshot: { 10: 275, 11: null },
    } );
} );

test( 'suggested mode validation and execution gate require source selection and confirmed suggestions', () => {
    const { instance } = createInstance(
        { targetMode: 'suggested', sourceIds: [], targetId: null },
        { post: () => ( { subscribe: () => {} } ) }
    );

    assert.equal( instance.validateLocal(), zh[ 'Please select at least one source category.' ] );
    assert.equal( instance.canPreview, false );

    instance.sourceIds = [ 2 ];
    assert.equal( instance.validateLocal(), null );
    assert.equal( instance.canPreview, true );
    assert.equal( instance.canExecute, false );

    instance.preview = { total: 3, page: 1, per_page: 15, items: [], targets: [] };
    assert.equal( instance.canExecute, false );
    instance.confirmSuggestions();
    assert.equal( instance.canExecute, true );

    instance.doPreview( 1 );
    assert.equal( instance.canExecute, false );
} );

test( 'per-row suggestion changes update snapshot, preview rows and unmatched list', () => {
    const targets = [ { id: 275, name: '零食' }, { id: 278, name: '糖果' } ];
    const { instance } = createInstance( {
        targetMode: 'suggested',
        preview: {
            total: 2,
            page: 1,
            per_page: 15,
            items: [
                { id: 10, name: '悠哈软糖', category_name: '默认分类', suggested_category_id: 278, suggested_category_name: '糖果', matched_keyword: '软糖', confidence: 'high', unmatched: false },
                { id: 11, name: '涂山九尾狐', category_name: '默认分类', suggested_category_id: null, suggested_category_name: null, matched_keyword: null, confidence: null, unmatched: true },
            ],
            unmatched_total: 1,
            unmatched_items: [ { id: 11, name: '涂山九尾狐', category_name: '默认分类' } ],
            targets,
        },
    } );

    assert.equal( instance.suggestedTargetOptions.length, 2 );
    assert.equal( instance.confidenceLabel( 'high' ), zh[ 'High' ] );
    assert.equal( instance.confidenceLabel( null ), zh[ 'Unmatched' ] );

    instance.updateSuggestion( 11, 275 );
    assert.equal( instance.suggestionSnapshot[ 11 ], 275 );
    assert.equal( instance.preview.items[ 1 ].suggested_category_id, 275 );
    assert.equal( instance.preview.items[ 1 ].matched_keyword, zh[ 'Manual' ] );
    assert.equal( instance.preview.items[ 1 ].unmatched, false );
    assert.equal( instance.preview.unmatched_items.length, 0 );

    instance.updateSuggestion( 10, '' );
    assert.equal( instance.suggestionSnapshot[ 10 ], null );
    assert.equal( instance.preview.items[ 0 ].unmatched, true );
} );

test( 'keyword dictionary edits can be saved, reset and displayed, and saved suggested rule restores defaults', () => {
    const config = {
        data: {
            targets: [ { id: 278, name: '糖果', level: 2 } ],
            dictionary: [ { id: 278, name: '糖果', keywords: [ '软糖', '硬糖' ] } ],
        },
    };
    const http = {
        get: ( url ) => {
            if ( url.includes( 'suggestion-config' ) ) {
                return { subscribe: ( { next } ) => next( config ) };
            }
            return { subscribe: ( { next } ) => next( {
                data: { mode: 'include', category_ids: [], target_mode: 'suggested', target_scope: 'legacy', keyword_overrides: { 278: [ '特制糖' ] } },
            } ) };
        },
    };
    const { instance } = createInstance( { targetMode: 'suggested' }, http );

    instance.loadSuggestionConfig();
    assert.equal( instance.suggestionConfig.dictionary.length, 1 );
    assert.equal( instance.dictionaryEditsList[ 0 ].keywords, '软糖, 硬糖' );

    instance.dictionaryEdits = { 278: '特制糖，棉花糖\n' };
    instance.saveKeywordOverrides();
    assert.deepEqual( JSON.parse( JSON.stringify( instance.keywordOverrides ) ), { 278: [ '特制糖', '棉花糖' ] } );
    assert.equal( instance.showDictionary, false );

    instance.resetKeywordOverrides();
    assert.deepEqual( JSON.parse( JSON.stringify( instance.keywordOverrides ) ), {} );
    assert.equal( instance.suggestionConfig.dictionary.length, 1 );

    instance.loadSavedRule();
    assert.equal( instance.targetMode, 'suggested' );
    assert.equal( instance.targetScope, 'legacy' );
    assert.deepEqual( Array.from( instance.sourceIds ), [ 2 ] );
    assert.deepEqual( JSON.parse( JSON.stringify( instance.keywordOverrides ) ), { 278: [ '特制糖' ] } );
} );

test( 'switching to suggested mode loads suggestion config and defaults source to category 2', () => {
    let requested = 0;
    const http = {
        get: ( url ) => {
            if ( url.includes( 'suggestion-config' ) ) {
                requested++;
                return { subscribe: ( { next } ) => next( {
                    data: { targets: [ { id: 278, name: '糖果', level: 2 } ], dictionary: [ { id: 278, name: '糖果', keywords: [ '软糖' ] } ] },
                } ) };
            }
            return { subscribe: ( { next } ) => next( { data: null } ) };
        },
    };
    const { component, instance } = createInstance( { targetMode: 'manual', sourceIds: [] }, http );

    instance.targetMode = 'suggested';
    component.watch.targetMode.call( instance, 'suggested' );
    assert.deepEqual( Array.from( instance.sourceIds ), [ 2 ] );
    assert.equal( requested, 1 );
    assert.equal( instance.suggestionConfig.dictionary[ 0 ].keywords[ 0 ], '软糖' );
} );

