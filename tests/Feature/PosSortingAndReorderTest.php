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
use Illuminate\Support\Facades\Schema;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Models\StoreProduct;
use Modules\NsMultiStore\Models\UserStoreRelation;
use Modules\NsMultiStore\Providers\NsMultiStoreServiceProvider;
use Modules\NsMultiStore\Services\StoreOptionService;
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

        /**
         * The suite rebuilds its SQLite file without the update migrations, so
         * the product sales stats table must be ensured before the sales
         * sorting tests run.
         */
        if ( ! Schema::hasTable( 'nexopos_product_sales_stats' ) ) {
            DB::table( 'migrations' )
                ->where( 'migration', 'like', '%create_product_sales_stats%' )
                ->delete();

            Artisan::call( 'migrate', [
                '--path' => 'database/migrations/update/2026_12_13_000000_create_product_sales_stats_and_add_sales_indexes.php',
                '--force' => true,
            ] );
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
            if ( Schema::hasTable( 'nexopos_product_sales_stats' ) ) {
                DB::table( 'nexopos_product_sales_stats' )->whereIn( 'product_id', $this->createdProductIds )->delete();
            }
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
            DB::table( 'nsmultistore_store_options' )->whereIn( 'store_id', $this->createdStoreIds )->delete();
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

    public function test_store_admin_can_reorder_platform_and_own_categories_for_own_store(): void
    {
        $platformCategory = $this->makeCategory( 'Platform L1 ' . uniqid(), null, null, 1 );
        $ownCategory = $this->makeCategory( 'Own L1 ' . uniqid(), $this->storeA->id, null, 2 );

        $this->actingAsStoreAdmin();

        $this->postJson( '/api/categories/reorder', [
            'items' => [
                [ 'id' => $ownCategory->id, 'position' => 99 ],
                [ 'id' => $platformCategory->id, 'position' => 42 ],
            ],
        ] )->assertOk();

        $this->assertSame( 1, (int) ProductCategory::withoutGlobalScopes()->find( $platformCategory->id )->position );
        $this->assertSame( 2, (int) ProductCategory::withoutGlobalScopes()->find( $ownCategory->id )->position );

        $map = json_decode( (string) $this->storeOption( $this->storeA->id, StoreOptionService::KEY_POS_CATEGORY_ORDER ), true );
        $this->assertSame(
            [ $ownCategory->id, $platformCategory->id ],
            array_map( 'intval', $map[ 'root' ] )
        );
    }

    public function test_store_admin_can_reorder_platform_and_own_products_for_own_store(): void
    {
        $category = $this->makeCategory( 'Product Order Category ' . uniqid(), null, null, 1 );
        $platformProduct = $this->makeProduct( 'Platform Product ' . uniqid(), $category->id, null, 10, 3 );
        $ownProduct = $this->makeProduct( 'Own Product ' . uniqid(), $category->id, $this->storeA->id, 12, 4 );

        $this->actingAsStoreAdmin();

        $this->postJson( '/api/products/reorder', [
            'items' => [
                [ 'id' => $ownProduct->id, 'position' => 9 ],
                [ 'id' => $platformProduct->id, 'position' => 8 ],
            ],
        ] )->assertOk();

        $this->assertSame( 3, (int) Product::withoutGlobalScopes()->find( $platformProduct->id )->position );
        $this->assertSame( 4, (int) Product::withoutGlobalScopes()->find( $ownProduct->id )->position );

        $map = json_decode( (string) $this->storeOption( $this->storeA->id, StoreOptionService::KEY_POS_PRODUCT_ORDER ), true );
        $this->assertSame(
            [ $ownProduct->id, $platformProduct->id ],
            array_map( 'intval', $map[ (string) $category->id ] )
        );
    }

    public function test_store_admin_cannot_reorder_other_store_private_items(): void
    {
        $ownCategory = $this->makeCategory( 'Own Category ' . uniqid(), $this->storeA->id, null, 0 );
        $otherCategory = $this->makeCategory( 'Other Category ' . uniqid(), $this->storeB->id, null, 0 );
        $ownProduct = $this->makeProduct( 'Own Product ' . uniqid(), $ownCategory->id, $this->storeA->id, 10, 0 );
        $otherProduct = $this->makeProduct( 'Other Product ' . uniqid(), $otherCategory->id, $this->storeB->id, 10, 0 );

        $this->actingAsStoreAdmin();

        $this->postJson( '/api/categories/reorder', [
            'items' => [
                [ 'id' => $otherCategory->id, 'position' => 0 ],
                [ 'id' => $ownCategory->id, 'position' => 1 ],
            ],
        ] )->assertStatus( 403 );
        $this->postJson( '/api/products/reorder', [
            'items' => [
                [ 'id' => $otherProduct->id, 'position' => 0 ],
                [ 'id' => $ownProduct->id, 'position' => 1 ],
            ],
        ] )->assertStatus( 403 );

        $this->assertNull( $this->storeOption( $this->storeA->id, StoreOptionService::KEY_POS_CATEGORY_ORDER ) );
        $this->assertNull( $this->storeOption( $this->storeA->id, StoreOptionService::KEY_POS_PRODUCT_ORDER ) );
    }

    public function test_pos_categories_and_products_follow_store_order_override(): void
    {
        $rootA = $this->makeCategory( 'Order Root A ' . uniqid(), null, null, 1 );
        $rootB = $this->makeCategory( 'Order Root B ' . uniqid(), null, null, 2 );
        $childA = $this->makeCategory( 'Order Child A ' . uniqid(), null, $rootA->id, 1 );
        $childB = $this->makeCategory( 'Order Child B ' . uniqid(), null, $rootA->id, 2 );
        $productA = $this->makeProduct( 'Order Product A ' . uniqid(), $childB->id, null, 10, 1 );
        $productB = $this->makeProduct( 'Order Product B ' . uniqid(), $childB->id, null, 12, 2 );

        $this->actingAsStoreAdmin();

        $this->postJson( '/api/categories/reorder', [
            'items' => [ [ 'id' => $rootB->id ], [ 'id' => $rootA->id ] ],
        ] )->assertOk();
        $this->postJson( '/api/categories/reorder', [
            'items' => [ [ 'id' => $childB->id ], [ 'id' => $childA->id ] ],
        ] )->assertOk();
        $this->postJson( '/api/products/reorder', [
            'items' => [ [ 'id' => $productB->id ], [ 'id' => $productA->id ] ],
        ] )->assertOk();

        $level1Ids = collect( $this->getJson( '/api/categories/pos' )->assertOk()->json( 'level1Categories' ) )
            ->pluck( 'id' )->map( fn ( $id ) => (int) $id )->all();
        $this->assertLessThan(
            array_search( $rootA->id, $level1Ids, true ),
            array_search( $rootB->id, $level1Ids, true )
        );

        $rootPayload = $this->getJson( '/api/categories/pos/' . $rootA->id )->assertOk()->json();
        $level2Ids = collect( $rootPayload[ 'level2Categories' ] )->pluck( 'id' )->map( fn ( $id ) => (int) $id )->all();
        $this->assertLessThan(
            array_search( $childA->id, $level2Ids, true ),
            array_search( $childB->id, $level2Ids, true )
        );

        $childPayload = $this->getJson( '/api/categories/pos/' . $childB->id )->assertOk()->json();
        $productIds = collect( $childPayload[ 'products' ] )->pluck( 'id' )->map( fn ( $id ) => (int) $id )->all();
        $this->assertLessThan(
            array_search( $productA->id, $productIds, true ),
            array_search( $productB->id, $productIds, true )
        );

        $this->assertSame( 1, (int) ProductCategory::withoutGlobalScopes()->find( $rootA->id )->position );
        $this->assertSame( 2, (int) ProductCategory::withoutGlobalScopes()->find( $rootB->id )->position );
        $this->assertSame( 1, (int) Product::withoutGlobalScopes()->find( $productA->id )->position );
        $this->assertSame( 2, (int) Product::withoutGlobalScopes()->find( $productB->id )->position );
    }

    public function test_store_order_is_isolated_between_stores(): void
    {
        $rootA = $this->makeCategory( 'Iso Root A ' . uniqid(), null, null, 1 );
        $rootB = $this->makeCategory( 'Iso Root B ' . uniqid(), null, null, 2 );
        $childA = $this->makeCategory( 'Iso Child A ' . uniqid(), null, $rootA->id, 1 );
        $childB = $this->makeCategory( 'Iso Child B ' . uniqid(), null, $rootA->id, 2 );
        $productA = $this->makeProduct( 'Iso Product A ' . uniqid(), $childA->id, null, 10, 1 );
        $productB = $this->makeProduct( 'Iso Product B ' . uniqid(), $childA->id, null, 12, 2 );

        $this->actingAsStoreAdmin();

        $this->postJson( '/api/categories/reorder', [
            'items' => [ [ 'id' => $rootB->id ], [ 'id' => $rootA->id ] ],
        ] )->assertOk();
        $this->postJson( '/api/categories/reorder', [
            'items' => [ [ 'id' => $childB->id ], [ 'id' => $childA->id ] ],
        ] )->assertOk();
        $this->postJson( '/api/products/reorder', [
            'items' => [ [ 'id' => $productB->id ], [ 'id' => $productA->id ] ],
        ] )->assertOk();

        $storeAL1 = collect( $this->getJson( '/api/categories/pos' )->assertOk()->json( 'level1Categories' ) )
            ->pluck( 'id' )->map( fn ( $id ) => (int) $id )->all();
        $this->assertLessThan(
            array_search( $rootA->id, $storeAL1, true ),
            array_search( $rootB->id, $storeAL1, true )
        );

        $this->actingAsInStore( $this->storeB );

        $storeBL1 = collect( $this->getJson( '/api/categories/pos' )->assertOk()->json( 'level1Categories' ) )
            ->pluck( 'id' )->map( fn ( $id ) => (int) $id )->all();
        $this->assertLessThan(
            array_search( $rootB->id, $storeBL1, true ),
            array_search( $rootA->id, $storeBL1, true )
        );

        $rootPayload = $this->getJson( '/api/categories/pos/' . $rootA->id )->assertOk()->json();
        $storeBL2 = collect( $rootPayload[ 'level2Categories' ] )->pluck( 'id' )->map( fn ( $id ) => (int) $id )->all();
        $this->assertLessThan(
            array_search( $childB->id, $storeBL2, true ),
            array_search( $childA->id, $storeBL2, true )
        );

        $childPayload = $this->getJson( '/api/categories/pos/' . $childA->id )->assertOk()->json();
        $storeBProducts = collect( $childPayload[ 'products' ] )->pluck( 'id' )->map( fn ( $id ) => (int) $id )->all();
        $this->assertLessThan(
            array_search( $productB->id, $storeBProducts, true ),
            array_search( $productA->id, $storeBProducts, true )
        );

        $this->assertSame( 0, DB::table( 'nsmultistore_store_options' )->where( 'store_id', $this->storeB->id )->count() );
    }

    public function test_reorder_requires_store_context_even_for_super_admin(): void
    {
        $category = $this->makeCategory( 'No Store Category ' . uniqid(), null, null, 2 );
        $product = $this->makeProduct( 'No Store Product ' . uniqid(), $category->id, null, 10, 3 );

        $this->actingAs( $this->admin );
        $this->app->bind( 'current_store_id', fn () => null );

        $this->postJson( '/api/categories/reorder', [
            'items' => [ [ 'id' => $category->id ] ],
        ] )->assertStatus( 403 );
        $this->postJson( '/api/products/reorder', [
            'items' => [ [ 'id' => $product->id ] ],
        ] )->assertStatus( 403 );

        $this->assertSame( 2, (int) ProductCategory::withoutGlobalScopes()->find( $category->id )->position );
        $this->assertSame( 3, (int) Product::withoutGlobalScopes()->find( $product->id )->position );
    }

    public function test_super_admin_reorder_with_bound_store_writes_store_option_only(): void
    {
        $rootA = $this->makeCategory( 'Admin Root A ' . uniqid(), null, null, 1 );
        $rootB = $this->makeCategory( 'Admin Root B ' . uniqid(), null, null, 2 );
        $productA = $this->makeProduct( 'Admin Product A ' . uniqid(), $rootA->id, null, 10, 1 );
        $productB = $this->makeProduct( 'Admin Product B ' . uniqid(), $rootA->id, null, 12, 2 );

        $this->actingAsInStore( $this->storeB );

        $this->postJson( '/api/categories/reorder', [
            'items' => [ [ 'id' => $rootB->id ], [ 'id' => $rootA->id ] ],
        ] )->assertOk();
        $this->postJson( '/api/products/reorder', [
            'items' => [ [ 'id' => $productB->id ], [ 'id' => $productA->id ] ],
        ] )->assertOk();

        $this->assertSame( 1, (int) ProductCategory::withoutGlobalScopes()->find( $rootA->id )->position );
        $this->assertSame( 2, (int) ProductCategory::withoutGlobalScopes()->find( $rootB->id )->position );
        $this->assertSame( 1, (int) Product::withoutGlobalScopes()->find( $productA->id )->position );
        $this->assertSame( 2, (int) Product::withoutGlobalScopes()->find( $productB->id )->position );

        $this->assertNotNull( $this->storeOption( $this->storeB->id, StoreOptionService::KEY_POS_CATEGORY_ORDER ) );
        $this->assertNotNull( $this->storeOption( $this->storeB->id, StoreOptionService::KEY_POS_PRODUCT_ORDER ) );
        $this->assertNull( $this->storeOption( $this->storeA->id, StoreOptionService::KEY_POS_CATEGORY_ORDER ) );
    }

    public function test_reorder_rejects_items_from_mixed_scopes(): void
    {
        $rootA = $this->makeCategory( 'Mix Root A ' . uniqid(), null, null, 1 );
        $rootB = $this->makeCategory( 'Mix Root B ' . uniqid(), null, null, 2 );
        $childA = $this->makeCategory( 'Mix Child A ' . uniqid(), null, $rootA->id, 1 );
        $childB = $this->makeCategory( 'Mix Child B ' . uniqid(), null, $rootB->id, 1 );
        $productA = $this->makeProduct( 'Mix Product A ' . uniqid(), $childA->id, null, 10, 1 );
        $productB = $this->makeProduct( 'Mix Product B ' . uniqid(), $childB->id, null, 12, 2 );

        $this->actingAsStoreAdmin();

        $this->postJson( '/api/categories/reorder', [
            'items' => [ [ 'id' => $rootA->id ], [ 'id' => $childA->id ] ],
        ] )->assertStatus( 403 );
        $this->postJson( '/api/categories/reorder', [
            'items' => [ [ 'id' => $childA->id ], [ 'id' => $childB->id ] ],
        ] )->assertStatus( 403 );
        $this->postJson( '/api/products/reorder', [
            'items' => [ [ 'id' => $productA->id ], [ 'id' => $productB->id ] ],
        ] )->assertStatus( 403 );

        $this->assertNull( $this->storeOption( $this->storeA->id, StoreOptionService::KEY_POS_CATEGORY_ORDER ) );
        $this->assertNull( $this->storeOption( $this->storeA->id, StoreOptionService::KEY_POS_PRODUCT_ORDER ) );
    }

    public function test_reorder_reset_flag_clears_store_bucket_and_restores_default_order(): void
    {
        $categoryA = $this->makeCategory( 'Reset Cat A ' . uniqid(), null, null, 1 );
        $categoryB = $this->makeCategory( 'Reset Cat B ' . uniqid(), null, null, 2 );
        $productA = $this->makeProduct( 'Reset Product A ' . uniqid(), $categoryA->id, null, 10, 1 );
        $productB = $this->makeProduct( 'Reset Product B ' . uniqid(), $categoryA->id, null, 12, 2 );

        $this->actingAsStoreAdmin();

        $this->postJson( '/api/categories/reorder', [
            'items' => [ [ 'id' => $categoryB->id ], [ 'id' => $categoryA->id ] ],
        ] )->assertOk();
        $this->postJson( '/api/products/reorder', [
            'items' => [ [ 'id' => $productB->id ], [ 'id' => $productA->id ] ],
        ] )->assertOk();

        $this->assertNotNull( $this->storeOption( $this->storeA->id, StoreOptionService::KEY_POS_CATEGORY_ORDER ) );
        $this->assertNotNull( $this->storeOption( $this->storeA->id, StoreOptionService::KEY_POS_PRODUCT_ORDER ) );

        $overriddenProducts = collect( $this->getJson( '/api/categories/pos/' . $categoryA->id )->assertOk()->json( 'products' ) )
            ->pluck( 'id' )->map( fn ( $id ) => (int) $id )->all();
        $this->assertSame( $productB->id, $overriddenProducts[0] );

        $this->postJson( '/api/categories/reorder', [
            'reset' => true,
            'items' => [ [ 'id' => $categoryA->id ], [ 'id' => $categoryB->id ] ],
        ] )->assertOk();
        $this->postJson( '/api/products/reorder', [
            'reset' => true,
            'items' => [ [ 'id' => $productA->id ], [ 'id' => $productB->id ] ],
        ] )->assertOk();

        $this->assertNull( $this->storeOption( $this->storeA->id, StoreOptionService::KEY_POS_CATEGORY_ORDER ) );
        $this->assertNull( $this->storeOption( $this->storeA->id, StoreOptionService::KEY_POS_PRODUCT_ORDER ) );

        $level1Ids = collect( $this->getJson( '/api/categories/pos' )->assertOk()->json( 'level1Categories' ) )
            ->pluck( 'id' )->map( fn ( $id ) => (int) $id )->all();
        $this->assertLessThan(
            array_search( $categoryB->id, $level1Ids, true ),
            array_search( $categoryA->id, $level1Ids, true )
        );

        $defaultProducts = collect( $this->getJson( '/api/categories/pos/' . $categoryA->id )->assertOk()->json( 'products' ) )
            ->pluck( 'id' )->map( fn ( $id ) => (int) $id )->all();
        $this->assertLessThan(
            array_search( $productB->id, $defaultProducts, true ),
            array_search( $productA->id, $defaultProducts, true )
        );

        $this->assertSame( 1, (int) ProductCategory::withoutGlobalScopes()->find( $categoryA->id )->position );
        $this->assertSame( 2, (int) ProductCategory::withoutGlobalScopes()->find( $categoryB->id )->position );
        $this->assertSame( 1, (int) Product::withoutGlobalScopes()->find( $productA->id )->position );
        $this->assertSame( 2, (int) Product::withoutGlobalScopes()->find( $productB->id )->position );
    }

    public function test_price_and_sales_sorting_override_store_product_order(): void
    {
        $category = $this->makeCategory( 'Sort Override Category ' . uniqid(), null, null, 1 );
        $cheap = $this->makeProduct( 'Sort Cheap ' . uniqid(), $category->id, null, 10, 1 );
        $expensive = $this->makeProduct( 'Sort Expensive ' . uniqid(), $category->id, null, 30, 2 );

        DB::table( 'nexopos_product_sales_stats' )->insert( [
            'product_id' => $expensive->id,
            'store_id' => $this->storeA->id,
            'total_sold' => 50,
            'total_sales' => 1500,
            'created_at' => now(),
            'updated_at' => now(),
        ] );
        DB::table( 'nexopos_product_sales_stats' )->insert( [
            'product_id' => $cheap->id,
            'store_id' => $this->storeA->id,
            'total_sold' => 5,
            'total_sales' => 50,
            'created_at' => now(),
            'updated_at' => now(),
        ] );

        $this->actingAsStoreAdmin();

        $this->postJson( '/api/products/reorder', [
            'items' => [ [ 'id' => $expensive->id ], [ 'id' => $cheap->id ] ],
        ] )->assertOk();

        $defaultIds = collect( $this->getJson( '/api/categories/pos/' . $category->id )->assertOk()->json( 'products' ) )
            ->pluck( 'id' )->map( fn ( $id ) => (int) $id )->all();
        $this->assertSame( [ $expensive->id, $cheap->id ], $defaultIds );

        $priceIds = collect( $this->getJson( '/api/categories/pos/' . $category->id . '?sort_by=price_asc' )->assertOk()->json( 'products' ) )
            ->pluck( 'id' )->map( fn ( $id ) => (int) $id )->all();
        $this->assertSame( [ $cheap->id, $expensive->id ], $priceIds );

        $salesVolumeIds = collect( $this->getJson( '/api/categories/pos/' . $category->id . '?sort_by=sales_volume_desc' )->assertOk()->json( 'products' ) )
            ->pluck( 'id' )->map( fn ( $id ) => (int) $id )->all();
        $this->assertSame( [ $expensive->id, $cheap->id ], $salesVolumeIds );

        $salesAmountIds = collect( $this->getJson( '/api/categories/pos/' . $category->id . '?sort_by=sales_amount_desc' )->assertOk()->json( 'products' ) )
            ->pluck( 'id' )->map( fn ( $id ) => (int) $id )->all();
        $this->assertSame( [ $expensive->id, $cheap->id ], $salesAmountIds );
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

    private function actingAsInStore( Store $store ): void
    {
        $this->actingAs( $this->admin );
        $this->withSession( [ StoreService::SESSION_KEY => $store->id ] );
        $this->withHeader( 'X-Store-Id', (string) $store->id );
        app( StoreService::class )->defineCurrentStore( $store );
    }

    private function storeOption( int $storeId, string $key ): ?string
    {
        return DB::table( 'nsmultistore_store_options' )
            ->where( 'store_id', $storeId )
            ->where( 'key', $key )
            ->value( 'value' );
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
