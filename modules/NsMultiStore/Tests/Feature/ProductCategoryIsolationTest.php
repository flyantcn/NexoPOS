<?php

namespace Modules\NsMultiStore\Tests\Feature;

use App\Crud\ProductCategoryCrud;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Role;
use App\Models\TaxGroup;
use App\Models\Unit;
use App\Models\UnitGroup;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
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

        $category = ProductCategory::factory()->create( [ 'store_id' => null ] );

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

        ProductCategory::factory()->create( [ 'store_id' => null ] );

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

    public function test_store_admin_creates_category_with_current_store_id(): void
    {
        $store = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $store );

        $inputs = ( new ProductCategoryCrud )->filterPostInputs( [ 'name' => 'Own Category' ] );
        $category = $this->makeCategory( $inputs );

        $this->assertSame( $store->id, (int) $category->store_id );
        $this->assertDatabaseHas( 'nexopos_products_categories', [
            'id' => $category->id,
            'store_id' => $store->id,
        ] );
    }

    public function test_super_admin_creates_category_with_null_store_id(): void
    {
        $this->actingAs( $this->platformAdmin() );
        app( StoreService::class )->defineCurrentStore( null );

        $inputs = ( new ProductCategoryCrud )->filterPostInputs( [
            'name' => 'Public Category',
            'store_id' => 999,
        ] );

        $this->assertNull( $inputs[ 'store_id' ] );

        $category = $this->makeCategory( $inputs );

        $this->assertNull( $category->store_id );
    }

    public function test_constructed_post_store_id_is_ignored(): void
    {
        $storeA = $this->makeStore();
        $storeB = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $storeA ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $storeA );

        $inputs = ( new ProductCategoryCrud )->filterPostInputs( [
            'name' => 'Ignored Store Id',
            'store_id' => $storeB->id,
        ] );

        $this->assertSame( $storeA->id, (int) $inputs[ 'store_id' ] );

        $category = $this->makeCategory( $inputs );

        $this->assertDatabaseHas( 'nexopos_products_categories', [
            'id' => $category->id,
            'store_id' => $storeA->id,
        ] );
    }

    public function test_put_cannot_change_store_id(): void
    {
        $store = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $store );

        $category = $this->makeCategory( [
            'name' => 'Frozen Owner',
            'store_id' => $store->id,
        ] );

        $filtered = ( new ProductCategoryCrud )->filterPutInputs( [
            'name' => 'Renamed',
            'store_id' => null,
        ], $category );

        $this->assertArrayNotHasKey( 'store_id', $filtered );

        $category->fill( $filtered );
        $category->save();

        $this->assertSame( $store->id, (int) $category->fresh()->store_id );
    }

    public function test_cli_creates_category_with_null_store_id(): void
    {
        app( StoreService::class )->defineCurrentStore( null );

        $category = $this->makeCategory( [ 'name' => 'CLI Category' ] );

        $this->assertNull( $category->store_id );
    }

    public function test_store_admin_can_delete_own_category(): void
    {
        $store = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->grantOwnStoreDelete( $storeAdmin );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $store );

        $category = $this->makeCategory( [
            'name' => 'Deletable Own Category',
            'store_id' => $store->id,
        ] );

        $response = $this->getJson( 'api/crud/ns.products-categories?search=Deletable Own Category' );
        $identifiers = collect( $response->json( 'data' ) )
            ->flatMap( fn ( $row ) => array_column( $row[ '$actions' ] ?? [], 'identifier' ) )
            ->all();
        $this->assertContains( 'delete', $identifiers );

        $this->json( 'DELETE', 'api/crud/ns.products-categories/' . $category->id )
            ->assertStatus( 200 );

        $this->assertDatabaseMissing( 'nexopos_products_categories', [ 'id' => $category->id ] );
    }

    public function test_store_admin_cannot_delete_public_category(): void
    {
        $store = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->grantOwnStoreDelete( $storeAdmin );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $store );

        $category = $this->makeCategory( [
            'name' => 'Public Category',
            'store_id' => null,
        ] );

        $this->json( 'DELETE', 'api/crud/ns.products-categories/' . $category->id )
            ->assertStatus( 403 );

        $this->assertDatabaseHas( 'nexopos_products_categories', [ 'id' => $category->id ] );
    }

    public function test_store_admin_cannot_delete_other_store_category(): void
    {
        $storeA = $this->makeStore();
        $storeB = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $storeA ], Role::STOREADMIN );
        $this->grantOwnStoreDelete( $storeAdmin );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $storeA );

        $category = $this->makeCategory( [
            'name' => 'Other Store Category',
            'store_id' => $storeB->id,
        ] );

        $this->json( 'DELETE', 'api/crud/ns.products-categories/' . $category->id )
            ->assertStatus( 403 );

        $this->assertDatabaseHas( 'nexopos_products_categories', [ 'id' => $category->id ] );
    }

    public function test_delete_category_with_products_is_rejected(): void
    {
        $store = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->grantOwnStoreDelete( $storeAdmin );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $store );

        $category = $this->makeCategory( [
            'name' => 'Category With Products',
            'store_id' => $store->id,
        ] );
        $this->makeProduct( 'store', $store->id, $category->id );

        $response = $this->json( 'DELETE', 'api/crud/ns.products-categories/' . $category->id );
        $response->assertStatus( 403 );
        $message = json_decode( $response->getContent(), true )[ 'message' ] ?? '';
        $this->assertStringContainsString(
            '该分类下有 1 个商品，请先移动商品',
            $message
        );

        $this->assertDatabaseHas( 'nexopos_products_categories', [ 'id' => $category->id ] );
    }

    public function test_super_admin_can_delete_any_category(): void
    {
        $this->actingAs( $this->platformAdmin() );
        app( StoreService::class )->defineCurrentStore( null );

        $store = $this->makeStore();
        $category = $this->makeCategory( [
            'name' => 'Any Category',
            'store_id' => $store->id,
        ] );

        $this->json( 'DELETE', 'api/crud/ns.products-categories/' . $category->id )
            ->assertStatus( 200 );

        $this->assertDatabaseMissing( 'nexopos_products_categories', [ 'id' => $category->id ] );
    }

    public function test_store_admin_sees_public_and_own_categories(): void
    {
        $store = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $store );

        $public = $this->makeCategory( [ 'name' => 'Visible Public Category', 'store_id' => null ] );
        $own = $this->makeCategory( [ 'name' => 'Visible Own Category', 'store_id' => $store->id ] );

        $response = $this->getJson( 'api/crud/ns.products-categories?search=Visible' );
        $response->assertStatus( 200 );

        $ids = collect( $response->json( 'data' ) )->pluck( 'id' )->all();

        $this->assertContains( $public->id, $ids );
        $this->assertContains( $own->id, $ids );
    }

    public function test_store_admin_does_not_see_other_store_categories(): void
    {
        $storeA = $this->makeStore();
        $storeB = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $storeA ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $storeA );

        $other = $this->makeCategory( [ 'name' => 'Hidden Other Store Category', 'store_id' => $storeB->id ] );

        $response = $this->getJson( 'api/crud/ns.products-categories?search=Hidden Other Store Category' );
        $response->assertStatus( 200 );

        $ids = collect( $response->json( 'data' ) )->pluck( 'id' )->all();

        $this->assertNotContains( $other->id, $ids );
    }

    public function test_pos_category_tree_filters_private_categories(): void
    {
        $storeA = $this->makeStore();
        $storeB = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $storeA ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $storeA );

        $previousHideEmptyCategories = ns()->option->get( 'ns_pos_hide_empty_categories' );
        ns()->option->set( 'ns_pos_hide_empty_categories', 'no' );

        $public = $this->makeCategory( [
            'name' => 'POS Public Category',
            'store_id' => null,
            'parent_id' => null,
            'displays_on_pos' => 1,
        ] );
        $own = $this->makeCategory( [
            'name' => 'POS Own Category',
            'store_id' => $storeA->id,
            'parent_id' => null,
            'displays_on_pos' => 1,
        ] );
        $other = $this->makeCategory( [
            'name' => 'POS Other Category',
            'store_id' => $storeB->id,
            'parent_id' => null,
            'displays_on_pos' => 1,
        ] );

        $response = $this->getJson( 'api/categories/pos' );
        $response->assertStatus( 200 );

        $payload = $response->json( 'data' ) ?? $response->json();
        $ids = collect( $payload[ 'categories' ] ?? [] )->pluck( 'id' )->all();

        $this->assertContains( $public->id, $ids );
        $this->assertContains( $own->id, $ids );
        $this->assertNotContains( $other->id, $ids );

        ns()->option->set( 'ns_pos_hide_empty_categories', $previousHideEmptyCategories );
    }

    public function test_product_form_platform_context_shows_only_public(): void
    {
        $store = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $store );

        $public = $this->makeCategory( [ 'name' => 'Context Public Category', 'store_id' => null ] );
        $own = $this->makeCategory( [ 'name' => 'Context Own Category', 'store_id' => $store->id ] );

        $response = $this->getJson( 'api/crud/ns.products-categories?category_context=platform&search=Context' );
        $response->assertStatus( 200 );

        $ids = collect( $response->json( 'data' ) )->pluck( 'id' )->all();

        $this->assertContains( $public->id, $ids );
        $this->assertNotContains( $own->id, $ids );
    }

    public function test_product_form_store_context_shows_public_and_own(): void
    {
        $storeA = $this->makeStore();
        $storeB = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $storeA ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $storeA );

        $public = $this->makeCategory( [ 'name' => 'Store Context Public Category', 'store_id' => null ] );
        $own = $this->makeCategory( [ 'name' => 'Store Context Own Category', 'store_id' => $storeA->id ] );
        $other = $this->makeCategory( [ 'name' => 'Store Context Other Category', 'store_id' => $storeB->id ] );

        $response = $this->getJson( 'api/crud/ns.products-categories?category_context=store&search=Store Context' );
        $response->assertStatus( 200 );

        $ids = collect( $response->json( 'data' ) )->pluck( 'id' )->all();

        $this->assertContains( $public->id, $ids );
        $this->assertContains( $own->id, $ids );
        $this->assertNotContains( $other->id, $ids );
    }

    public function test_subcategories_respect_visibility(): void
    {
        $storeA = $this->makeStore();
        $storeB = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $storeA ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $storeA );

        $previousHideEmptyCategories = ns()->option->get( 'ns_pos_hide_empty_categories' );
        ns()->option->set( 'ns_pos_hide_empty_categories', 'no' );

        $parent = $this->makeCategory( [
            'name' => 'Parent For Subcategory Visibility',
            'store_id' => null,
            'parent_id' => null,
            'displays_on_pos' => 1,
        ] );
        $publicChild = $this->makeCategory( [
            'name' => 'Public Child',
            'store_id' => null,
            'parent_id' => $parent->id,
        ] );
        $ownChild = $this->makeCategory( [
            'name' => 'Own Child',
            'store_id' => $storeA->id,
            'parent_id' => $parent->id,
        ] );
        $otherChild = $this->makeCategory( [
            'name' => 'Other Child',
            'store_id' => $storeB->id,
            'parent_id' => $parent->id,
        ] );

        $response = $this->getJson( 'api/categories/pos/' . $parent->id );
        $response->assertStatus( 200 );

        $payload = $response->json( 'data' ) ?? $response->json();
        $childIds = collect( $payload[ 'currentCategory' ][ 'sub_categories' ] ?? [] )->pluck( 'id' )->all();

        $this->assertContains( $publicChild->id, $childIds );
        $this->assertContains( $ownChild->id, $childIds );
        $this->assertNotContains( $otherChild->id, $childIds );

        ns()->option->set( 'ns_pos_hide_empty_categories', $previousHideEmptyCategories );
    }

    public function test_super_admin_sees_all_categories(): void
    {
        $this->actingAs( $this->platformAdmin() );
        app( StoreService::class )->defineCurrentStore( null );

        $store = $this->makeStore();
        $public = $this->makeCategory( [ 'name' => 'Admin Scope Public Category', 'store_id' => null ] );
        $own = $this->makeCategory( [ 'name' => 'Admin Scope Store Category', 'store_id' => $store->id ] );

        $response = $this->getJson( 'api/crud/ns.products-categories?search=Admin Scope' );
        $response->assertStatus( 200 );

        $ids = collect( $response->json( 'data' ) )->pluck( 'id' )->all();

        $this->assertContains( $public->id, $ids );
        $this->assertContains( $own->id, $ids );
    }

    private function makeCategory( array $attributes = [] ): ProductCategory
    {
        return ProductCategory::forceCreate( array_merge( [
            'author_id' => Auth::id() ?? User::query()->first()->id,
        ], $attributes ) );
    }

    private function grantOwnStoreDelete( User $user ): void
    {
        $permission = Permission::firstOrCreate(
            [ 'namespace' => 'nexopos.delete.own-store.categories' ],
            [
                'name' => 'Delete Own Store Categories',
                'description' => '允许店长删除本店私有分类',
            ]
        );

        $role = Role::namespace( Role::STOREADMIN );
        $role->addPermissions( [ $permission->namespace ] );

        Cache::forget( 'ns-all-permissions-' . $user->id );
        ns()->registerGatePermissions();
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
