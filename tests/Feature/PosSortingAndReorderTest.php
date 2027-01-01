<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductUnitQuantity;
use App\Models\Role;
use App\Models\TaxGroup;
use App\Models\Unit;
use App\Models\UnitGroup;
use App\Models\User;
use App\Models\UserAttribute;
use App\Models\UserRoleRelation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Models\StoreProduct;
use Modules\NsMultiStore\Models\UserStoreRelation;
use Modules\NsMultiStore\Providers\NsMultiStoreServiceProvider;
use Modules\NsMultiStore\Services\StoreService;
use Modules\NsMultiStore\Tests\Traits\WithEmployees;
use Tests\TestCase;

class PosSortingAndReorderTest extends TestCase
{
    use WithEmployees;

    protected Store $storeA;

    protected Store $storeB;

    protected User $admin;

    protected User $storeAdmin;

    protected Unit $unit;

    protected array $createdCategoryIds = [];

    protected array $createdProductIds = [];

    protected array $createdUnitQuantityIds = [];

    protected array $createdUserIds = [];

    protected array $createdStoreIds = [];

    protected array $originalOptions = [];

    protected function setUp(): void
    {
        parent::setUp();

        try {
            Artisan::call( 'modules:migrate', [ 'moduleNamespace' => 'NsMultiStore' ] );
        } catch ( \Throwable $e ) {
            // Module tables may already exist in the static test database.
        }

        ns()->registerGatePermissions();

        Permission::firstOrCreate(
            [ 'namespace' => 'nexopos.update.categories' ],
            [ 'name' => 'Update Categories', 'description' => 'POS sorting tests.' ]
        );
        Permission::firstOrCreate(
            [ 'namespace' => 'nexopos.update.products' ],
            [ 'name' => 'Update Products', 'description' => 'POS sorting tests.' ]
        );

        if ( UnitGroup::query()->count() === 0 ) {
            UnitGroup::factory()->create();
        }
        $this->unit = Unit::query()->firstOrFail();

        if ( TaxGroup::query()->count() === 0 ) {
            TaxGroup::factory()->create();
        }

        $this->storeA = Store::factory()->create();
        $this->storeB = Store::factory()->create();
        $this->createdStoreIds = [ $this->storeA->id, $this->storeB->id ];

        $admin = User::whereHas( 'roles', fn ( $query ) => $query->where( 'namespace', Role::ADMIN ) )->first();
        $this->assertInstanceOf( User::class, $admin );
        $this->admin = $admin;

        $this->storeAdmin = $this->createEmployee( [ $this->storeA ], Role::STOREADMIN );
        $this->createdUserIds[] = $this->storeAdmin->id;

        $storeAdminRole = Role::namespace( Role::STOREADMIN );
        $storeAdminRole->addPermissions( [
            'nexopos.update.categories',
            'nexopos.update.products',
        ] );
        Cache::forget( 'ns-all-permissions-' . $this->storeAdmin->id );
        ns()->registerGatePermissions();

        foreach ( [ 'ns_pos_hide_empty_categories', 'ns_pos_hide_exhausted_products', 'ns_pos_vat', 'ns_pos_prefered_price' ] as $key ) {
            $this->originalOptions[ $key ] = ns()->option->get( $key );
        }

        ns()->option->set( 'ns_pos_hide_empty_categories', 'no' );
        ns()->option->set( 'ns_pos_hide_exhausted_products', 'no' );
        ns()->option->set( 'ns_pos_vat', 'disabled' );

        app()->singleton( StoreService::class );
        app( StoreService::class )->defineCurrentStore( null );
    }

    protected function tearDown(): void
    {
        if ( ! empty( $this->createdUnitQuantityIds ) ) {
            ProductUnitQuantity::withoutGlobalScopes()->whereIn( 'id', $this->createdUnitQuantityIds )->delete();
        }
        if ( ! empty( $this->createdProductIds ) ) {
            StoreProduct::withoutGlobalScopes()->whereIn( 'product_id', $this->createdProductIds )->delete();
            Product::withoutGlobalScopes()->whereIn( 'id', $this->createdProductIds )->delete();
        }
        if ( ! empty( $this->createdCategoryIds ) ) {
            ProductCategory::withoutGlobalScopes()->whereIn( 'id', $this->createdCategoryIds )->delete();
        }
        if ( ! empty( $this->createdUserIds ) ) {
            UserStoreRelation::query()->whereIn( 'user_id', $this->createdUserIds )->delete();
            UserRoleRelation::query()->whereIn( 'user_id', $this->createdUserIds )->delete();
            UserAttribute::query()->whereIn( 'user_id', $this->createdUserIds )->delete();
            User::withoutGlobalScopes()->whereIn( 'id', $this->createdUserIds )->delete();
        }
        if ( ! empty( $this->createdStoreIds ) ) {
            Store::query()->whereIn( 'id', $this->createdStoreIds )->delete();
        }

        foreach ( $this->originalOptions as $key => $value ) {
            ns()->option->set( $key, $value );
        }

        NsMultiStoreServiceProvider::resetScopeBeforeUpdate();

        parent::tearDown();
    }

    public function test_product_position_accepts_values_above_127(): void
    {
        $category = $this->makeCategory( 'Position Category ' . uniqid(), null, null, 1 );
        $product = $this->makeProduct( 'Position Product ' . uniqid(), $category->id, null, 10, 200 );

        $stored = DB::table( 'nexopos_products' )->where( 'id', $product->id )->value( 'position' );

        $this->assertSame( 200, (int) $stored );
    }

    public function test_pos_categories_api_returns_levels_and_sorts_by_price(): void
    {
        $rootA = $this->makeCategory( 'POS Root A ' . uniqid(), null, null, 1 );
        $rootB = $this->makeCategory( 'POS Root B ' . uniqid(), null, null, 2 );
        $child = $this->makeCategory( 'POS Child ' . uniqid(), null, $rootA->id, 1 );
        $expensive = $this->makeProduct( 'POS Expensive ' . uniqid(), $rootA->id, $this->storeA->id, 30, 1 );
        $cheap = $this->makeProduct( 'POS Cheap ' . uniqid(), $rootA->id, $this->storeA->id, 10, 2 );

        $this->actingAsStoreAdmin();

        $defaultResponse = $this->getJson( '/api/categories/pos' );
        $defaultResponse->assertOk();
        $defaultResponse->assertJsonStructure( [
            'products',
            'categories',
            'level1Categories',
            'level2Categories',
            'currentCategory',
            'selectedCategory',
            'pinnedProducts',
        ] );

        $defaultPayload = $defaultResponse->json();
        $firstLevelId = collect( $defaultPayload[ 'level1Categories' ] )->pluck( 'id' )->first();
        $this->assertNotNull( $firstLevelId );
        $this->assertEquals( $firstLevelId, $defaultPayload[ 'currentCategory' ][ 'id' ] );
        $this->assertEquals( $firstLevelId, $defaultPayload[ 'selectedCategory' ][ 'id' ] );
        $this->assertContains( $rootA->id, collect( $defaultPayload[ 'level1Categories' ] )->pluck( 'id' )->all() );
        $this->assertContains( $rootB->id, collect( $defaultPayload[ 'level1Categories' ] )->pluck( 'id' )->all() );

        $response = $this->getJson( '/api/categories/pos/' . $rootA->id );
        $response->assertOk();

        $payload = $response->json();
        $this->assertEquals( $rootA->id, $payload[ 'currentCategory' ][ 'id' ] );
        $this->assertEquals( $rootA->id, $payload[ 'selectedCategory' ][ 'id' ] );
        $this->assertContains( $child->id, collect( $payload[ 'level2Categories' ] )->pluck( 'id' )->all() );
        $this->assertSame(
            [ $expensive->id, $cheap->id ],
            collect( $payload[ 'products' ] )->pluck( 'id' )->map( fn ( $id ) => (int) $id )->all()
        );

        $sorted = $this->getJson( '/api/categories/pos/' . $rootA->id . '?sort_by=price_asc' );
        $sorted->assertOk();
        $this->assertSame(
            [ $cheap->id, $expensive->id ],
            collect( $sorted->json( 'products' ) )->pluck( 'id' )->map( fn ( $id ) => (int) $id )->all()
        );

        $this->assertNotContains( $rootB->id, collect( $payload[ 'level2Categories' ] )->pluck( 'id' )->all() );
    }

    public function test_pos_categories_api_handles_level2_selection(): void
    {
        $root = $this->makeCategory( 'POS L1 ' . uniqid(), null, null, 1 );
        $child = $this->makeCategory( 'POS L2 ' . uniqid(), null, $root->id, 1 );
        $product = $this->makeProduct( 'POS L2 Product ' . uniqid(), $child->id, $this->storeA->id, 15, 1 );

        $this->actingAsStoreAdmin();

        $response = $this->getJson( '/api/categories/pos/' . $child->id );
        $response->assertOk();

        $payload = $response->json();
        $this->assertEquals( $root->id, $payload[ 'currentCategory' ][ 'id' ] );
        $this->assertEquals( $child->id, $payload[ 'selectedCategory' ][ 'id' ] );
        $this->assertContains( $child->id, collect( $payload[ 'level2Categories' ] )->pluck( 'id' )->all() );
        $this->assertContains( $product->id, collect( $payload[ 'products' ] )->pluck( 'id' )->map( fn ( $id ) => (int) $id )->all() );
    }

    public function test_pos_level2_selection_keeps_products_when_hide_empty_categories_is_on(): void
    {
        $root = $this->makeCategory( 'POS Hide L1 ' . uniqid(), null, null, 1 );
        $child = $this->makeCategory( 'POS Hide L2 ' . uniqid(), null, $root->id, 1 );
        $product = $this->makeProduct( 'POS Hide L2 Product ' . uniqid(), $child->id, $this->storeA->id, 12, 1 );

        /**
         * Reproduce the production-shaped case: the L2 tab is visible, but the
         * hide-empty rule considers it empty because the product has no stock.
         */
        Product::withoutGlobalScopes()->whereKey( $product->id )->update( [
            'stock_management' => Product::STOCK_MANAGEMENT_ENABLED,
        ] );
        ProductUnitQuantity::withoutGlobalScopes()->where( 'product_id', $product->id )->update( [
            'quantity' => 0,
        ] );
        ns()->option->set( 'ns_pos_hide_empty_categories', 'yes' );

        $this->actingAsStoreAdmin();

        $response = $this->getJson( '/api/categories/pos/' . $child->id );
        $response->assertOk();

        $payload = $response->json();
        $productIds = collect( $payload[ 'products' ] )->pluck( 'id' )->map( fn ( $id ) => (int) $id )->all();

        $this->assertEquals( $root->id, $payload[ 'currentCategory' ][ 'id' ] );
        $this->assertEquals( $child->id, $payload[ 'selectedCategory' ][ 'id' ] );
        $this->assertContains( $product->id, $productIds );
    }

    public function test_store_admin_can_reorder_own_store_items(): void
    {
        $category = $this->makeCategory( 'Own Category ' . uniqid(), $this->storeA->id, null, 0 );
        $product = $this->makeProduct( 'Own Product ' . uniqid(), $category->id, $this->storeA->id, 10, 0 );

        $this->actingAsStoreAdmin();

        $this->postJson( '/api/categories/reorder', [
            'items' => [ [ 'id' => $category->id, 'position' => 7 ] ],
        ] )->assertOk();
        $this->postJson( '/api/products/reorder', [
            'items' => [ [ 'id' => $product->id, 'position' => 9 ] ],
        ] )->assertOk();

        $this->assertSame( 0, (int) ProductCategory::withoutGlobalScopes()->find( $category->id )->position );
        $this->assertSame( 0, (int) Product::withoutGlobalScopes()->find( $product->id )->position );
    }

    public function test_store_admin_cannot_reorder_other_store_or_public_items(): void
    {
        $ownCategory = $this->makeCategory( 'Own Category ' . uniqid(), $this->storeA->id, null, 0 );
        $otherCategory = $this->makeCategory( 'Other Category ' . uniqid(), $this->storeB->id, null, 0 );
        $publicCategory = $this->makeCategory( 'Public Category ' . uniqid(), null, null, 0 );
        $ownProduct = $this->makeProduct( 'Own Product ' . uniqid(), $ownCategory->id, $this->storeA->id, 10, 0 );
        $otherProduct = $this->makeProduct( 'Other Product ' . uniqid(), $otherCategory->id, $this->storeB->id, 10, 0 );
        $publicProduct = $this->makeProduct( 'Public Product ' . uniqid(), $publicCategory->id, null, 10, 0 );

        $this->actingAsStoreAdmin();

        $this->postJson( '/api/categories/reorder', [
            'items' => [
                [ 'id' => $otherCategory->id, 'position' => 0 ],
                [ 'id' => $ownCategory->id, 'position' => 1 ],
            ],
        ] )->assertStatus( 403 );
        $this->postJson( '/api/categories/reorder', [
            'items' => [ [ 'id' => $publicCategory->id, 'position' => 0 ] ],
        ] )->assertStatus( 403 );

        $this->postJson( '/api/products/reorder', [
            'items' => [
                [ 'id' => $otherProduct->id, 'position' => 0 ],
                [ 'id' => $ownProduct->id, 'position' => 1 ],
            ],
        ] )->assertStatus( 403 );
        $this->postJson( '/api/products/reorder', [
            'items' => [ [ 'id' => $publicProduct->id, 'position' => 0 ] ],
        ] )->assertStatus( 403 );
    }

    public function test_super_admin_can_reorder_platform_items(): void
    {
        $category = $this->makeCategory( 'Platform Category ' . uniqid(), null, null, 3 );
        $product = $this->makeProduct( 'Platform Product ' . uniqid(), $category->id, null, 10, 3 );

        $this->actingAs( $this->admin );
        app( StoreService::class )->defineCurrentStore( null );

        $this->postJson( '/api/categories/reorder', [
            'items' => [ [ 'id' => $category->id, 'position' => 0 ] ],
        ] )->assertOk();
        $this->postJson( '/api/products/reorder', [
            'items' => [ [ 'id' => $product->id, 'position' => 0 ] ],
        ] )->assertOk();

        $this->assertSame( 0, (int) ProductCategory::withoutGlobalScopes()->find( $category->id )->position );
        $this->assertSame( 0, (int) Product::withoutGlobalScopes()->find( $product->id )->position );
    }

    public function test_reorder_reset_flag_resets_positions_to_zero(): void
    {
        $categoryA = $this->makeCategory( 'Reset Cat A ' . uniqid(), $this->storeA->id, null, 3 );
        $categoryB = $this->makeCategory( 'Reset Cat B ' . uniqid(), $this->storeA->id, null, 7 );
        $productA = $this->makeProduct( 'Reset Product A ' . uniqid(), $categoryA->id, $this->storeA->id, 10, 4 );
        $productB = $this->makeProduct( 'Reset Product B ' . uniqid(), $categoryA->id, $this->storeA->id, 12, 9 );

        $this->actingAsStoreAdmin();

        $this->postJson( '/api/categories/reorder', [
            'items' => [ [ 'id' => $categoryA->id ], [ 'id' => $categoryB->id ] ],
        ] )->assertOk();
        $this->postJson( '/api/products/reorder', [
            'items' => [ [ 'id' => $productA->id ], [ 'id' => $productB->id ] ],
        ] )->assertOk();

        $this->assertSame( 1, (int) ProductCategory::withoutGlobalScopes()->find( $categoryB->id )->position );
        $this->assertSame( 1, (int) Product::withoutGlobalScopes()->find( $productB->id )->position );

        $this->postJson( '/api/categories/reorder', [
            'reset' => true,
            'items' => [ [ 'id' => $categoryA->id ], [ 'id' => $categoryB->id ] ],
        ] )->assertOk();
        $this->postJson( '/api/products/reorder', [
            'reset' => true,
            'items' => [ [ 'id' => $productA->id ], [ 'id' => $productB->id ] ],
        ] )->assertOk();

        $this->assertSame( 0, (int) ProductCategory::withoutGlobalScopes()->find( $categoryA->id )->position );
        $this->assertSame( 0, (int) ProductCategory::withoutGlobalScopes()->find( $categoryB->id )->position );
        $this->assertSame( 0, (int) Product::withoutGlobalScopes()->find( $productA->id )->position );
        $this->assertSame( 0, (int) Product::withoutGlobalScopes()->find( $productB->id )->position );
    }

    public function test_pos_categories_api_exposes_can_reorder_platform_flag(): void
    {
        $this->actingAsStoreAdmin();

        $this->getJson( '/api/categories/pos' )
            ->assertOk()
            ->assertJsonPath( 'can_reorder_platform', false );

        $this->actingAs( $this->admin );
        app( StoreService::class )->defineCurrentStore( null );

        $this->getJson( '/api/categories/pos' )
            ->assertOk()
            ->assertJsonPath( 'can_reorder_platform', true );
    }

    public function test_pos_default_order_falls_back_to_id_asc_when_positions_tie(): void
    {
        $categoryA = $this->makeCategory( 'Tie Cat A ' . uniqid(), null, null, 0 );
        $categoryB = $this->makeCategory( 'Tie Cat B ' . uniqid(), null, null, 0 );
        $productA = $this->makeProduct( 'Tie Product A ' . uniqid(), $categoryA->id, null, 10, 0 );
        $productB = $this->makeProduct( 'Tie Product B ' . uniqid(), $categoryA->id, null, 12, 0 );

        $this->actingAs( $this->admin );
        app( StoreService::class )->defineCurrentStore( null );

        $payload = $this->getJson( '/api/categories/pos' )->assertOk()->json();
        $level1Ids = collect( $payload[ 'level1Categories' ] )->pluck( 'id' )->all();
        $aIndex = array_search( $categoryA->id, $level1Ids, true );
        $bIndex = array_search( $categoryB->id, $level1Ids, true );
        $this->assertNotFalse( $aIndex );
        $this->assertNotFalse( $bIndex );
        $this->assertLessThan( $bIndex, $aIndex );

        $products = $this->getJson( '/api/categories/pos/' . $categoryA->id )->assertOk()->json( 'products' );
        $productIds = collect( $products )->pluck( 'id' )->all();
        $this->assertLessThan(
            array_search( $productB->id, $productIds, true ),
            array_search( $productA->id, $productIds, true )
        );
    }

    private function actingAsStoreAdmin(): void
    {
        $this->actingAs( $this->storeAdmin );
        app( StoreService::class )->defineCurrentStore( $this->storeA );
    }

    private function makeCategory( string $name, ?int $storeId, ?int $parentId, int $position ): ProductCategory
    {
        $category = ProductCategory::forceCreate( [
            'name' => $name,
            'author_id' => $this->admin->id,
            'store_id' => $storeId,
            'parent_id' => $parentId,
            'displays_on_pos' => 1,
            'position' => $position,
        ] );
        $this->createdCategoryIds[] = $category->id;

        return $category;
    }

    private function makeProduct( string $name, int $categoryId, ?int $storeId, float $price, int $position ): Product
    {
        $product = Product::forceCreate( Product::factory()->raw( [
            'name' => $name,
            'category_id' => $categoryId,
            'store_id' => $storeId,
            'scope' => $storeId === null ? 'platform' : 'store',
            'status' => Product::STATUS_AVAILABLE,
            'stock_management' => Product::STOCK_MANAGEMENT_DISABLED,
            'accurate_tracking' => false,
            'position' => $position,
        ] ) );
        $this->createdProductIds[] = $product->id;

        $unitQuantity = ProductUnitQuantity::forceCreate( array_merge( ProductUnitQuantity::factory()->raw(), [
            'product_id' => $product->id,
            'unit_id' => $this->unit->id,
            'type' => 'product',
            'visible' => true,
            'quantity' => 10,
            'sale_price' => $price,
            'sale_price_edit' => $price,
            'sale_price_net' => $price,
            'sale_price_gross' => $price,
        ] ) );
        $this->createdUnitQuantityIds[] = $unitQuantity->id;

        return $product;
    }
}
