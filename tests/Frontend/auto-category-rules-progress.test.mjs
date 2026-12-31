import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import test from 'node:test';

const read = ( path ) => readFileSync( new URL( '../../' + path, import.meta.url ), 'utf8' );
const popup = read( 'resources/ts/popups/ns-auto-category-rules-popup.vue' );
const routes = read( 'modules/NsMultiStore/Routes/api.php' );
const zh = JSON.parse( read( 'lang/zh.json' ) );

const createInstance = ( http = {}, overrides = {} ) => {
    const script = popup.slice( popup.indexOf( '<script>' ) + '<script>'.length, popup.indexOf( '</script>' ) );
    const body = script.replace( /^import .*?;\s*$/gm, '' ).replace( 'export default', 'component =' ) + '\ncomponent;';
    const timers = [];
    const storage = new Map();
    const component = vm.runInNewContext( body, {
        nsHttpClient: http,
        nsSnackBar: { success: () => {}, error: () => {} },
        Popup: { show: () => {} },
        nsConfirmPopup: {},
        popupCloser: () => {},
        __: ( key ) => zh[ key ] || key,
        encodeURIComponent,
        setInterval: ( fn, interval ) => { timers.push( { fn, interval } ); return timers.length; },
        clearInterval: () => {},
        window: { localStorage: {
            setItem: ( key, value ) => storage.set( key, value ),
            getItem: ( key ) => storage.get( key ) || null,
            removeItem: ( key ) => storage.delete( key ),
        } },
        component: null,
    } );

    const instance = {
        ...component.data.call( { popup: { params: {} } } ),
        popup: { params: {}, close: () => {} },
        isLoading: false,
        ...overrides,
    };

    for ( const [ key, descriptor ] of Object.entries( component.computed ) ) {
        const getter = typeof descriptor === 'function' ? descriptor : descriptor.get;
        Object.defineProperty( instance, key, { get: () => getter.call( instance ), configurable: true } );
    }
    for ( const [ key, method ] of Object.entries( component.methods ) ) {
        instance[ key ] = method.bind( instance );
    }

    return { instance, timers, storage };
};

test( 'progress UI marks and route expose queued, running, completed and failed states', () => {
    assert.match( popup, /id="rules-progress"/ );
    assert.match( popup, /id="rules-progress-bar"/ );
    assert.match( popup, /id="rules-progress-text"/ );
    assert.match( popup, /id="rules-progress-error"/ );
    assert.match( popup, /progressPercentage\(\)/ );
    assert.match( routes, /get\( 'products\/category-auto-rules\/progress\/\{token\}'/ );
    assert.equal( zh[ 'Reclassifying' ], '正在重分类' );
    assert.equal( zh[ 'Completed' ], '已完成' );
    assert.equal( zh[ 'Reclassification progress' ], '重分类进度' );
} );

test( 'performExecute queues a token, keeps execute disabled and polls progress until completed', () => {
    const states = [
        { status: 'queued', total: 100, processed: 0, success: 0, failed: 0 },
        { status: 'running', total: 100, processed: 50, success: 50, failed: 0 },
        { status: 'completed', total: 100, processed: 100, success: 98, failed: 2, unmatched: 5 },
    ];
    let stateIndex = 0;
    const http = {
        post: () => ( { subscribe: ( { next } ) => next( { status: 'success', data: { token: 'TOKEN-1', total: 100 } } ) } ),
        get: ( url ) => {
            if ( url.includes( '/progress/' ) ) {
                return { subscribe: ( { next } ) => next( { status: 'success', data: states[ Math.min( stateIndex++, states.length - 1 ) ] } ) };
            }
            return { subscribe: ( { next } ) => next( { status: 'success', data: { total: 0, items: [] } } ) };
        },
    };
    const { instance, timers, storage } = createInstance( http, {
        sourceIds: [ 2 ],
        targetId: 278,
        preview: { total: 1, page: 1, per_page: 15, items: [] },
        suggestionsConfirmed: true,
    } );

    instance.performExecute();
    assert.equal( instance.progressToken, 'TOKEN-1' );
    assert.equal( storage.get( 'ns_auto_category_rules_progress_token' ), 'TOKEN-1' );
    assert.equal( instance.isExecuting, true );
    assert.equal( instance.canExecute, false );
    assert.equal( timers.length, 1 );
    assert.equal( timers[ 0 ].interval, 700 );
    assert.equal( instance.progressPercentage(), 0 );
    assert.equal( instance.progressStageLabel(), zh[ 'Queued' ] );

    instance.pollProgress();
    assert.equal( instance.progressPercentage(), 50 );
    assert.equal( instance.progressStageLabel(), zh[ 'Reclassifying' ] );
    assert.equal( instance.canExecute, false );

    instance.pollProgress();
    assert.equal( instance.progressPercentage(), 100 );
    assert.equal( instance.progressStageLabel(), zh[ 'Completed' ] );
    assert.equal( instance.isExecuting, false );
    assert.equal( instance.result.success, 98 );
    assert.equal( instance.result.failed, 2 );
    assert.equal( instance.result.unmatched, 5 );
    assert.equal( storage.has( 'ns_auto_category_rules_progress_token' ), false );
} );

test( 'failed progress state and repeated network errors surface actionable messages', () => {
    const http = {
        post: () => ( { subscribe: ( { next } ) => next( { status: 'success', data: { token: 'TOKEN-2', total: 10 } } ) } ),
        get: () => ( { subscribe: ( { next } ) => next( {
            status: 'success',
            data: { status: 'failed', total: 10, processed: 4, success: 3, failed: 1, error: 'Simulated failure' },
        } ) } ),
    };
    const { instance, storage } = createInstance( http, { sourceIds: [ 2 ], targetId: 278 } );

    instance.performExecute();
    instance.pollProgress();
    assert.equal( instance.isExecuting, false );
    assert.equal( instance.error, 'Simulated failure' );
    assert.equal( instance.progressStageLabel(), zh[ 'Failed' ] );
    assert.equal( storage.size, 0 );

    const failingHttp = {
        get: () => ( { subscribe: ( { error } ) => error( { message: 'offline' } ) } ),
    };
    const failedPoll = createInstance( failingHttp, {
        progressToken: 'TOKEN-3',
        progress: { status: 'running', total: 10, processed: 2, success: 2, failed: 0 },
        isExecuting: true,
    } );
    for ( let i = 0; i < 10; i++ ) {
        failedPoll.instance.pollProgress();
    }
    assert.equal( failedPoll.instance.isExecuting, false );
    assert.equal( failedPoll.instance.progressError, zh[ 'Unable to check reclassification progress. Please retry later.' ] );
} );

test( 'reopening popup resumes a remembered token and close stops polling without cancelling the job', () => {
    const storage = new Map( [ [ 'ns_auto_category_rules_progress_token', 'TOKEN-4' ] ] );
    const http = {
        get: ( url ) => {
            if ( url.includes( '/progress/' ) ) {
                return { subscribe: ( { next } ) => next( { status: 'success', data: { status: 'running', total: 20, processed: 8, success: 8, failed: 0 } } ) };
            }
            return { subscribe: ( { next } ) => next( { status: 'success', data: null } ) };
        },
    };
    const timers = [];
    const script = popup.slice( popup.indexOf( '<script>' ) + '<script>'.length, popup.indexOf( '</script>' ) );
    const body = script.replace( /^import .*?;\s*$/gm, '' ).replace( 'export default', 'component =' ) + '\ncomponent;';
    const component = vm.runInNewContext( body, {
        nsHttpClient: http,
        nsSnackBar: { success: () => {}, error: () => {} },
        Popup: { show: () => {} },
        nsConfirmPopup: {},
        popupCloser: () => {},
        __: ( key ) => zh[ key ] || key,
        encodeURIComponent,
        setInterval: ( fn, interval ) => { timers.push( { fn, interval } ); return timers.length; },
        clearInterval: () => {},
        window: { localStorage: {
            setItem: ( key, value ) => storage.set( key, value ),
            getItem: ( key ) => storage.get( key ) || null,
            removeItem: ( key ) => storage.delete( key ),
        } },
        component: null,
    } );
    const instance = {
        ...component.data.call( { popup: { params: {} } } ),
        popup: { params: {}, close: () => {} },
        isLoading: false,
    };
    for ( const [ key, descriptor ] of Object.entries( component.computed ) ) {
        const getter = typeof descriptor === 'function' ? descriptor : descriptor.get;
        Object.defineProperty( instance, key, { get: () => getter.call( instance ), configurable: true } );
    }
    for ( const [ key, method ] of Object.entries( component.methods ) ) {
        instance[ key ] = method.bind( instance );
    }

    instance.resumeProgress();
    assert.equal( instance.progressToken, 'TOKEN-4' );
    assert.equal( instance.isExecuting, true );
    assert.equal( instance.canExecute, false );
    assert.equal( instance.progressPercentage(), 40 );
    assert.equal( storage.get( 'ns_auto_category_rules_progress_token' ), 'TOKEN-4' );

    instance.close();
    assert.equal( timers.length, 1 );
    assert.equal( storage.get( 'ns_auto_category_rules_progress_token' ), 'TOKEN-4' );
} );

test( 'suggestion dictionary populates editable textareas from built-in keywords', () => {
    const { instance } = createInstance( {
        get: () => ( {
            subscribe: handlers => handlers.next( {
                status: 'success',
                data: {
                    dictionary: [
                        { id: 277, name: '饼干', keywords: [ '奥利奥', '巧克力派' ] },
                        { id: 351, name: '槟榔', keywords: [ '口味王', '和成天下' ] },
                    ],
                },
            } ),
        } ),
    }, { targetMode: 'suggested' } );

    instance.loadSuggestionConfig();
    assert.equal( instance.dictionaryEdits[ 277 ], '奥利奥, 巧克力派' );
    assert.equal( instance.dictionaryEdits[ 351 ], '口味王, 和成天下' );
    assert.equal( instance.dictionaryEditsList[ 1 ].keywords, '口味王, 和成天下' );

    instance.resetKeywordOverrides();
    assert.equal( instance.dictionaryEdits[ 351 ], '口味王, 和成天下' );
    assert.equal( instance.keywordOverrides[ 351 ], undefined );
} );
