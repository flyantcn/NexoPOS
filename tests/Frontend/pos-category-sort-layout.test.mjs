import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const grid = readFileSync( new URL( '../../resources/ts/pages/dashboard/pos/ns-pos-grid.vue', import.meta.url ), 'utf8' );
const sortControl = readFileSync( new URL( '../../resources/ts/pages/dashboard/pos/cart-header-buttons/ns-pos-grid-sort-control.vue', import.meta.url ), 'utf8' );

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
    assert.match( sortControl, /id="pos-product-sort-dropdown"/ );
    assert.match( sortControl, /v-model="sortBy"/ );
    assert.match( sortControl, /value="price_asc"/ );
    assert.match( sortControl, /@change="applySort"/ );
    assert.match( grid, /ns\.pos\.grid-sort-changed/ );
    assert.match( grid, /sort_by=\$\{ encodeURIComponent\( requestedSort \) \}/ );
    assert.match( grid, /applySort\(\)[\s\S]*?loadCategories\( this\.selectedCategory \|\| this\.currentCategory, this\.sortBy \)/ );
} );

test( 'POS sort control offers sales volume and sales amount options', () => {
    assert.match( sortControl, /<option value="sales_volume_desc">[^\n]*销量从高到低/ );
    assert.match( sortControl, /<option value="sales_amount_desc">[^\n]*销售额从高到低/ );
    assert.match( grid, /requestedSort === 'default'[\s\S]*?\? baseUrl[\s\S]*?: `\$\{ baseUrl \}\?sort_by=\$\{ encodeURIComponent\( requestedSort \) \}`/ );
} );
