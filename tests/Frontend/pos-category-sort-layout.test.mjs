import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const grid = readFileSync( new URL( '../../resources/ts/pages/dashboard/pos/ns-pos-grid.vue', import.meta.url ), 'utf8' );

test( 'POS grid renders horizontal L1 and L2 categories above the product area', () => {
    const categoryTabs    =   grid.indexOf( 'id="pos-category-tabs"' );
    const productArea     =   grid.indexOf( 'id="grid-products"' );

    assert.notEqual( categoryTabs, -1 );
    assert.ok( productArea > categoryTabs );
    assert.match( grid, /v-for="category of level1Categories"/ );
    assert.match( grid, /v-for="category of level2Categories"/ );
    assert.doesNotMatch( grid, /v-if="hasCategories" class="grid grid-cols-2/ );
} );

test( 'POS product grid is no longer mutually exclusive with categories', () => {
    assert.match( grid, /<div v-if="hasProducts" id="pos-product-grid"/ );
    assert.doesNotMatch( grid, /v-if="! hasCategories"[^>]*id="pos-product-grid"/ );
    assert.match( grid, /id="pos-product-grid"[\s\S]*?v-for="product of products"/ );
    assert.ok( grid.indexOf( 'id="pinned-products"' ) > grid.indexOf( 'id="grid-products"' ) );
} );

test( 'POS grid exposes sorting and reloads the current selection', () => {
    assert.match( grid, /id="pos-product-sort"/ );
    assert.match( grid, /v-model="sortBy"/ );
    assert.match( grid, /value="price_asc"/ );
    assert.match( grid, /@change="applySort"/ );
    assert.match( grid, /sort_by=\$\{ encodeURIComponent\( requestedSort \) \}/ );
    assert.match( grid, /applySort\(\)[\s\S]*?loadCategories\( this\.selectedCategory \|\| this\.currentCategory, this\.sortBy \)/ );
} );
