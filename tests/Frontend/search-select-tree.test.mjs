import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const source = readFileSync( new URL( '../../resources/ts/components/ns-search-select.vue', import.meta.url ), 'utf8' );

/**
 * Extract a component method/computed body so the real grouping logic is
 * exercised instead of only asserting that some strings exist. The body comes
 * from the checked-in component, never from untrusted input.
 */
function extractMethod( startMarker, endMarker, params = '' ) {
    const start = source.indexOf( startMarker );
    const end = source.indexOf( endMarker, start );

    assert.notEqual( start, -1, `missing start marker: ${ startMarker }` );
    assert.notEqual( end, -1, `missing end marker: ${ endMarker }` );

    const body = source.slice( start + startMarker.length, end );

    return new Function( `return function( ${ params } ) {${ body }\n};` )();
}

const treeGroups = extractMethod(
    '        treeGroups() {',
    '\n        },\n        showAsyncSearchHint()'
);

const mapSearchEntry = extractMethod(
    '        mapSearchEntry( entry, config ) {',
    '\n        },\n        isExpanded( key ) {',
    'entry, config'
);

const isExpanded = extractMethod(
    '        isExpanded( key ) {',
    '\n        },\n        toggleParent( key ) {',
    'key'
);

const toggleParent = extractMethod(
    '        toggleParent( key ) {',
    '\n        },\n        hasSelectedValues( field ) {',
    'key'
);

function groupsFor( options, config = {} ) {
    return treeGroups.call( {
        isTree: true,
        searchConfig: { parentAttribute: 'parent_id', ...config },
        filtredOptions: options,
    } );
}

test( 'tree grouping nests children under a selectable parent', () => {
    const groups = groupsFor( [
        { value: 1, label: '测试分类', parentId: null },
        { value: 17, label: '子分类', parentId: 1, parentLabel: '测试分类' },
    ] );

    assert.equal( groups.length, 1 );
    assert.equal( groups[ 0 ].key, '1' );
    assert.equal( groups[ 0 ].label, '测试分类' );
    assert.ok( groups[ 0 ].parent, 'the real parent row must remain selectable' );
    assert.equal( groups[ 0 ].children.length, 1 );
    assert.equal( groups[ 0 ].children[ 0 ].label, '子分类' );
} );

test( 'tree grouping keeps search-result context when the parent is missing', () => {
    const groups = groupsFor( [
        { value: 17, label: '子分类', parentId: 1, parentLabel: '测试分类' },
    ] );

    assert.equal( groups.length, 1 );
    assert.equal( groups[ 0 ].label, '测试分类' );
    assert.equal( groups[ 0 ].parent, null, 'a synthetic parent is a label only' );
    assert.equal( groups[ 0 ].children[ 0 ].label, '子分类' );
} );

test( 'tree grouping preserves option order and supports raw parent_id options', () => {
    const groups = groupsFor( [
        { value: 1, label: 'A', parent_id: null },
        { value: 2, label: 'B', parent_id: null },
        { value: 17, label: 'A child', parent_id: 1 },
    ] );

    assert.deepEqual( groups.map( group => group.label ), [ 'A', 'B' ] );
    assert.deepEqual( groups[ 0 ].children.map( child => child.label ), [ 'A child' ] );
} );

test( 'tree grouping is bypassed when tree mode is off', () => {
    const result = treeGroups.call( {
        isTree: false,
        searchConfig: {},
        filtredOptions: [ { value: 1, label: 'A' } ],
    } );

    assert.deepEqual( result, [] );
} );

test( 'mapping an async entry keeps parent fields only in tree mode', () => {
    const context = { field: { props: {} } };

    const treeOption = mapSearchEntry.call(
        context,
        { id: 17, name: '子分类', parent_id: 1, parent_name: '测试分类' },
        { tree: true, parentAttribute: 'parent_id', parentLabelAttribute: 'parent_name' }
    );

    assert.equal( treeOption.label, '子分类' );
    assert.equal( treeOption.value, 17 );
    assert.equal( treeOption.parentId, 1 );
    assert.equal( treeOption.parentLabel, '测试分类' );

    const plainOption = mapSearchEntry.call(
        context,
        { id: 2, name: '默认分类', parent_id: null },
        {}
    );

    assert.equal( 'parentId' in plainOption, false );
    assert.equal( 'parentLabel' in plainOption, false );
} );

test( 'parents are expanded by default and can be collapsed', () => {
    const context = {
        expandedParents: {},
        $set( object, key, value ) {
            object[ key ] = value;
        },
        isExpanded( key ) {
            return isExpanded.call( this, key );
        },
    };

    assert.equal( isExpanded.call( context, '1' ), true );
    toggleParent.call( context, '1' );
    assert.equal( isExpanded.call( context, '1' ), false );
    toggleParent.call( context, '1' );
    assert.equal( isExpanded.call( context, '1' ), true );
} );

test( 'tree template renders a collapse control and indented child rows', () => {
    assert.match( source, /<template v-if="isTree">/ );
    assert.match( source, /@click\.stop="toggleParent\( group\.key \)"/ );
    assert.match( source, /la-chevron-down/ );
    assert.match( source, /la-chevron-right/ );
    assert.match( source, /v-if="group\.children\.length > 0 && isExpanded\( group\.key \)"/ );
    assert.match( source, /class="pl-6"/ );
    assert.match( source, /<template v-else>/ );
} );
