<?php

namespace Modules\NsMultiStore\Tests\Feature;

use App\Crud\ProductCategoryCrud;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Role;
use App\Models\TaxGroup;
use App\Models\Unit;
use App\Models\UnitGroup;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Models\StoreProduct;
use Modules\NsMultiStore\Providers\NsMultiStoreServiceProvider;
use Modules\NsMultiStore\Services\StoreService;
use Modules\NsMultiStore\Tests\Traits\WithEmployees;
use Tests\TestCase;

class ProductCategoryIsolationTest extends TestCase
{
    use WithEmployees;

    protected function setUp(): void
    {
        parent::setUp();

        try {
            Artisan::call( 'modules:migrate', [ 'moduleNamespace' => 'NsMultiStore' ] );
        } catch ( \Throwable $e ) {
            // 表已由外部迁移建好时忽略 ucwords bug
        }

        ns()->registerGatePermissions();

        $this->cleanMultiStoreData();
        StoreProduct::withoutGlobalScopes()->delete();
        Product::withoutGlobalScopes()->delete();

        app()->singleton( StoreService::class );
        app( StoreService::class )->defineCurrentStore( null );

        if ( UnitGroup::count() === 0 ) {
            UnitGroup::factory()->create();
        }
        if ( Unit::count() === 0 ) {
            Unit::factory()->create( [
                'group_id' => UnitGroup::first()->id,
                'base_unit' => true,
            ] );
        }
        if ( TaxGroup::count() === 0 ) {
            TaxGroup::factory()->create();
        }
    }

    protected function tearDown(): void
    {
        NsMultiStoreServiceProvider::resetScopeBeforeUpdate();

        parent::tearDown();
    }

    public function test_store_admin_toggle_only_updates_own_store_products(): void
    {
        $storeA = $this->makeStore();
        $storeB = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $storeA ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $storeA );

        $category = ProductCategory::factory()->create( [ 'displays_on_pos' => 1 ] );
        $own = $this->makeProduct( 'store', $storeA->id, $category->id );
        $other = $this->makeProduct( 'store', $storeB->id, $category->id );
        $platform = $this->makeProduct( 'platform', null, $category->id );
        $chain = $this->makeProduct( 'chain', $storeA->id, $category->id );

        $this->fireAfterPut( $this->toggleCategory( $category, false ) );

        $this->assertSame( 'unavailable', $this->freshStatus( $own ) );
        $this->assertSame( 'available', $this->freshStatus( $other ) );
        $this->assertSame( 'available', $this->freshStatus( $platform ) );
        $this->assertSame( 'available', $this->freshStatus( $chain ) );
    }

    public function test_super_admin_toggle_only_updates_platform_products(): void
    {
        $this->actingAs( $this->platformAdmin() );
        app( StoreService::class )->defineCurrentStore( null );

        $store = $this->makeStore();
        $category = ProductCategory::factory()->create( [ 'displays_on_pos' => 1 ] );
        $platform = $this->makeProduct( 'platform', null, $category->id );
        $local = $this->makeProduct( 'store', $store->id, $category->id );
        $chain = $this->makeProduct( 'chain', $store->id, $category->id );

        $this->fireAfterPut( $this->toggleCategory( $category, false ) );

        $this->assertSame( 'unavailable', $this->freshStatus( $platform ) );
        $this->assertSame( 'available', $this->freshStatus( $local ) );
        $this->assertSame( 'available', $this->freshStatus( $chain ) );
    }

    public function test_other_category_changes_do_not_touch_product_status(): void
    {
        $this->actingAs( $this->platformAdmin() );
        app( StoreService::class )->defineCurrentStore( null );

        $category = ProductCategory::factory()->create( [ 'displays_on_pos' => 1 ] );
        $platform = $this->makeProduct( 'platform', null, $category->id );

        $category->name = 'Renamed Category';
        $category->save();
        $this->fireAfterPut( $category );
        $this->assertSame( 'available', $this->freshStatus( $platform ) );

        $category->save();
        $this->fireAfterPut( $category );
        $this->assertSame( 'available', $this->freshStatus( $platform ) );
    }

    public function test_store_admin_cannot_delete_product_category(): void
    {
        $store = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $store );

        $category = ProductCategory::factory()->create();

        $this->json( 'DELETE', 'api/crud/ns.products-categories/' . $category->id )
            ->assertStatus( 403 );

        $this->assertDatabaseHas( 'nexopos_products_categories', [ 'id' => $category->id ] );
    }

    public function test_store_admin_category_list_has_no_delete_action(): void
    {
        $store = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $store );

        ProductCategory::factory()->create();

        $response = $this->getJson( 'api/crud/ns.products-categories' );
        $response->assertStatus( 200 );

        $identifiers = collect( $response->json( 'data' ) )
            ->flatMap( fn ( $row ) => array_column( $row[ '$actions' ] ?? [], 'identifier' ) )
            ->all();

        $this->assertContains( 'edit', $identifiers );
        $this->assertNotContains( 'delete', $identifiers );
    }

    public function test_platform_admin_can_still_delete_product_category(): void
    {
        $this->actingAs( $this->platformAdmin() );
        app( StoreService::class )->defineCurrentStore( null );

        $category = ProductCategory::factory()->create();

        $this->json( 'DELETE', 'api/crud/ns.products-categories/' . $category->id )
            ->assertStatus( 200 );

        $this->assertDatabaseMissing( 'nexopos_products_categories', [ 'id' => $category->id ] );
    }

    private function makeStore(): Store
    {
        return Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
    }

    private function makeProduct( string $scope, ?int $storeId, int $categoryId, string $status = 'available' ): Product
    {
        return Product::forceCreate( Product::factory()->raw( [
            'scope' => $scope,
            'store_id' => $storeId,
            'category_id' => $categoryId,
            'status' => $status,
        ] ) );
    }

    private function toggleCategory( ProductCategory $category, bool $visible ): ProductCategory
    {
        $category->displays_on_pos = $visible ? 1 : 0;
        $category->save();

        return $category;
    }

    private function fireAfterPut( ProductCategory $category ): void
    {
        ( new ProductCategoryCrud )->afterPut( request(), $category );
    }

    private function freshStatus( Product $product ): string
    {
        return (string) Product::withoutGlobalScopes()->findOrFail( $product->id )->status;
    }

    private function platformAdmin(): User
    {
        $admin = User::whereHas( 'roles', fn ( $query ) => $query->where( 'namespace', Role::ADMIN ) )->first();

        $this->assertNotNull( $admin, 'The platform admin must exist.' );

        if ( ! $admin->attribute ) {
            $admin->attribute()->create();
        }

        return $admin;
    }
}
