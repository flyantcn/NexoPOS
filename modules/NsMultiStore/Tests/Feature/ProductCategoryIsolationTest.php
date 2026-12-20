<?php

namespace Modules\NsMultiStore\Tests\Feature;

use App\Crud\CouponCrud;
use App\Crud\ProductCategoryCrud;
use App\Crud\ProductCrud;
use App\Mcp\Tools\CreateCategoryTool;
use App\Mcp\Tools\UpdateCategoryTool;
use App\Models\Coupon;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Role;
use App\Models\TaxGroup;
use App\Models\Unit;
use App\Models\UnitGroup;
use App\Models\User;
use App\Services\ProductCategoryService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Models\StoreProduct;
use Modules\NsMultiStore\Providers\NsMultiStoreServiceProvider;
use Modules\NsMultiStore\Services\StoreService;
use Modules\NsMultiStore\Tests\Traits\WithEmployees;
use Tests\TestCase;
use Tests\Traits\TestsMcpTools;

class ProductCategoryIsolationTest extends TestCase
{
    use TestsMcpTools, WithEmployees;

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

    public function test_category_crud_list_exposes_hierarchy_metadata(): void
    {
        $this->actingAs( $this->platformAdmin() );
        app( StoreService::class )->defineCurrentStore( null );

        $token = 'HierarchyMeta' . uniqid();
        $parent = ProductCategory::factory()->create( [ 'store_id' => null, 'parent_id' => null, 'name' => $token . ' Parent' ] );
        $firstChild = ProductCategory::factory()->create( [ 'store_id' => null, 'parent_id' => $parent->id, 'name' => $token . ' First Child', 'position' => 1 ] );
        $lastChild = ProductCategory::factory()->create( [ 'store_id' => null, 'parent_id' => $parent->id, 'name' => $token . ' Last Child', 'position' => 2 ] );
        $lonely = ProductCategory::factory()->create( [ 'store_id' => null, 'parent_id' => null, 'name' => $token . ' Lonely' ] );

        $response = $this->getJson( 'api/crud/ns.products-categories?search=' . urlencode( $token ) );
        $response->assertOk();

        $rows = collect( $response->json( 'data' ) )
            ->keyBy( 'id' );

        $this->assertTrue( (bool) $rows[ $parent->id ][ 'has_children' ] );
        $this->assertSame( 0, (int) $rows[ $parent->id ][ 'level' ] );
        $this->assertFalse( (bool) $rows[ $parent->id ][ 'is_last_sibling' ] );
        $this->assertFalse( (bool) $rows[ $firstChild->id ][ 'has_children' ] );
        $this->assertSame( 1, (int) $rows[ $firstChild->id ][ 'level' ] );
        $this->assertFalse( (bool) $rows[ $firstChild->id ][ 'is_last_sibling' ] );
        $this->assertTrue( (bool) $rows[ $lastChild->id ][ 'is_last_sibling' ] );
        $this->assertFalse( (bool) $rows[ $lonely->id ][ 'has_children' ] );
    }

    public function test_category_crud_list_hides_chevron_for_children_of_other_stores(): void
    {
        $currentStore = $this->makeStore();
        $otherStore = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $currentStore ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $currentStore );

        $token = 'HiddenChild' . uniqid();
        $publicParent = ProductCategory::factory()->create( [
            'store_id' => null, 'parent_id' => null, 'name' => $token . ' Parent',
        ] );
        $otherStoreChild = ProductCategory::factory()->create( [
            'store_id' => $otherStore->id, 'parent_id' => $publicParent->id, 'name' => $token . ' Other Child',
        ] );

        $response = $this->getJson( 'api/crud/ns.products-categories?search=' . urlencode( $token ) );
        $response->assertOk();

        $rows = collect( $response->json( 'data' ) )->keyBy( 'id' );

        $this->assertTrue( $rows->has( $publicParent->id ) );
        $this->assertFalse( $rows->has( $otherStoreChild->id ) );
        $this->assertFalse( (bool) $rows[ $publicParent->id ][ 'has_children' ] );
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

    public function test_store_admin_category_list_has_no_edit_or_delete_action_for_public_category(): void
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

        $this->assertNotContains( 'edit', $identifiers );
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

    public function test_product_form_search_finds_visible_second_level_categories(): void
    {
        $storeA = $this->makeStore();
        $storeB = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $storeA ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $storeA );

        $token = 'Search L2 ' . uniqid();
        $publicParent = $this->makeCategory( [
            'name' => $token . ' Public Parent',
            'store_id' => null,
            'parent_id' => null,
        ] );
        $publicChild = $this->makeCategory( [
            'name' => $token . ' Public Child',
            'store_id' => null,
            'parent_id' => $publicParent->id,
        ] );
        $ownChild = $this->makeCategory( [
            'name' => $token . ' Own Child',
            'store_id' => $storeA->id,
            'parent_id' => $publicParent->id,
        ] );
        $otherChild = $this->makeCategory( [
            'name' => $token . ' Other Child',
            'store_id' => $storeB->id,
            'parent_id' => $publicParent->id,
        ] );

        $response = $this->getJson( 'api/crud/ns.products-categories?category_context=store&search=' . urlencode( $token ) );
        $response->assertStatus( 200 );

        $ids = collect( $response->json( 'data' ) )->pluck( 'id' )->all();

        $this->assertContains( $publicChild->id, $ids );
        $this->assertContains( $ownChild->id, $ids );
        $this->assertNotContains( $otherChild->id, $ids );
    }

    public function test_store_admin_editing_platform_product_searches_store_categories(): void
    {
        $storeA = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $storeA ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $storeA );

        $parent = $this->makeCategory( [
            'name' => 'Platform Parent ' . uniqid(),
            'store_id' => null,
            'parent_id' => null,
        ] );
        $child = $this->makeCategory( [
            'name' => 'Platform Child ' . uniqid(),
            'store_id' => $storeA->id,
            'parent_id' => $parent->id,
        ] );
        $product = $this->makeProduct( 'platform', null, $parent->id );

        $form = ( new ProductCrud )->getForm( $product );
        $categoryField = collect( $form[ 'variations' ][ 0 ][ 'tabs' ][ 'identification' ][ 'fields' ] )
            ->firstWhere( 'name', 'category_id' );

        $this->assertNotNull( $categoryField );
        $search = $categoryField[ 'options' ][ 'search' ];
        $this->assertSame( 'store', $search[ 'query' ][ 'category_context' ] );
        $this->assertSame( 50, $search[ 'limit' ] );

        $response = $this->getJson(
            'api/crud/ns.products-categories?search=' . urlencode( $child->name ) .
            '&category_context=' . $search[ 'query' ][ 'category_context' ] .
            '&per_page=' . $search[ 'limit' ]
        );
        $response->assertStatus( 200 );

        $ids = collect( $response->json( 'data' ) )->pluck( 'id' )->all();
        $this->assertContains( $child->id, $ids );
    }

    public function test_product_form_category_picker_requests_tree_with_parent_fields(): void
    {
        $storeA = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $storeA ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $storeA );

        $parent = $this->makeCategory( [
            'name' => 'Tree Parent ' . uniqid(),
            'store_id' => null,
            'parent_id' => null,
        ] );
        $child = $this->makeCategory( [
            'name' => 'Tree Child ' . uniqid(),
            'store_id' => $storeA->id,
            'parent_id' => $parent->id,
        ] );
        $product = $this->makeProduct( 'platform', null, $parent->id );

        $form = ( new ProductCrud )->getForm( $product );
        $categoryField = collect( $form[ 'variations' ][ 0 ][ 'tabs' ][ 'identification' ][ 'fields' ] )
            ->firstWhere( 'name', 'category_id' );

        $this->assertNotNull( $categoryField );
        $search = $categoryField[ 'options' ][ 'search' ];
        $this->assertTrue( $search[ 'tree' ] );
        $this->assertSame( 'parent_id', $search[ 'parentAttribute' ] );
        $this->assertSame( 'parent_name', $search[ 'parentLabelAttribute' ] );

        $response = $this->getJson(
            'api/crud/ns.products-categories?search=' . urlencode( $child->name ) .
            '&category_context=' . $search[ 'query' ][ 'category_context' ] .
            '&per_page=' . $search[ 'limit' ]
        );
        $response->assertStatus( 200 );

        $result = collect( $response->json( 'data' ) )->firstWhere( 'id', $child->id );
        $this->assertNotNull( $result );
        $this->assertEquals( $parent->id, $result[ 'parent_id' ] );
        $this->assertSame( $parent->name, $result[ 'parent_name' ] );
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

    public function test_super_admin_sees_public_and_current_store_categories(): void
    {
        $this->actingAs( $this->platformAdmin() );
        $storeA = $this->makeStore();
        $storeB = $this->makeStore();
        app( StoreService::class )->defineCurrentStore( $storeA );

        $token = 'Admin Scope ' . uniqid();
        $public = $this->makeCategory( [ 'name' => $token . 'Public', 'store_id' => null ] );
        $own = $this->makeCategory( [ 'name' => $token . 'Own', 'store_id' => $storeA->id ] );
        $other = $this->makeCategory( [ 'name' => $token . 'Other', 'store_id' => $storeB->id ] );

        $response = $this->getJson( 'api/crud/ns.products-categories?search=' . $token );
        $response->assertStatus( 200 );

        $ids = collect( $response->json( 'data' ) )->pluck( 'id' )->all();

        $this->assertContains( $public->id, $ids );
        $this->assertContains( $own->id, $ids );
        $this->assertNotContains( $other->id, $ids );
    }

    public function test_coupon_category_options_only_include_public_categories(): void
    {
        $store = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $store );

        $public = $this->makeCategory( [ 'name' => 'Coupon Public ' . uniqid(), 'store_id' => null ] );
        $own = $this->makeCategory( [ 'name' => 'Coupon Own ' . uniqid(), 'store_id' => $store->id ] );
        $other = $this->makeCategory( [ 'name' => 'Coupon Other ' . uniqid(), 'store_id' => $this->makeStore()->id ] );

        $form = ( new CouponCrud )->getForm();
        $options = $form[ 'tabs' ][ 'selected_categories' ][ 'fields' ][ 0 ][ 'options' ];
        $ids = collect( $options )->pluck( 'value' )->all();

        $this->assertContains( $public->id, $ids );
        $this->assertNotContains( $own->id, $ids );
        $this->assertNotContains( $other->id, $ids );
    }

    public function test_bulk_editor_category_options_use_visible_scope(): void
    {
        $source = file_get_contents( base_path( 'app/BulkEditor/ProductCrudBulkConfig.php' ) );

        $this->assertStringContainsString( 'ProductCategory::visibleToCurrentStore()->get()', $source );
    }

    public function test_get_using_name_respects_store_visibility(): void
    {
        $store = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $store );

        $public = $this->makeCategory( [ 'name' => 'Lookup Public ' . uniqid(), 'store_id' => null ] );
        $own = $this->makeCategory( [ 'name' => 'Lookup Own ' . uniqid(), 'store_id' => $store->id ] );
        $other = $this->makeCategory( [ 'name' => 'Lookup Other ' . uniqid(), 'store_id' => $this->makeStore()->id ] );

        $service = app( ProductCategoryService::class );

        $this->assertSame( $public->id, (int) $service->getUsingName( $public->name )->id );
        $this->assertSame( $own->id, (int) $service->getUsingName( $own->name )->id );
        $this->assertNull( $service->getUsingName( $other->name ) );
    }

    public function test_mcp_update_category_tool_rejects_other_store_category(): void
    {
        $storeA = $this->makeStore();
        $storeB = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $storeA ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $storeA );

        $own = $this->makeCategory( [ 'name' => 'MCP Own ' . uniqid(), 'store_id' => $storeA->id ] );
        $other = $this->makeCategory( [ 'name' => 'MCP Other ' . uniqid(), 'store_id' => $storeB->id ] );

        $rejected = $this->runMcpTool( UpdateCategoryTool::class, [
            'id' => $other->id,
            'name' => 'Should Not Change',
        ] );

        $this->assertTrue( $rejected[ 'error' ] ?? false );
        $this->assertNotSame( 'Should Not Change', $other->fresh()->name );

        $accepted = $this->runMcpTool( UpdateCategoryTool::class, [
            'id' => $own->id,
            'name' => 'MCP Own Renamed',
        ] );

        $this->assertArrayNotHasKey( 'error', $accepted );
        $this->assertSame( 'MCP Own Renamed', $own->fresh()->name );
    }

    public function test_mcp_create_category_tool_rejects_other_store_parent(): void
    {
        $storeA = $this->makeStore();
        $storeB = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $storeA ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $storeA );

        $otherParent = $this->makeCategory( [ 'name' => 'MCP Parent Other ' . uniqid(), 'store_id' => $storeB->id ] );
        $ownParent = $this->makeCategory( [ 'name' => 'MCP Parent Own ' . uniqid(), 'store_id' => $storeA->id ] );

        $rejected = $this->runMcpTool( CreateCategoryTool::class, [
            'name' => 'MCP Rejected Child',
            'parent_id' => $otherParent->id,
        ] );

        $this->assertTrue( $rejected[ 'error' ] ?? false );

        $accepted = $this->runMcpTool( CreateCategoryTool::class, [
            'name' => 'MCP Accepted Child',
            'parent_id' => $ownParent->id,
        ] );

        $this->assertArrayNotHasKey( 'error', $accepted );

        $created = ProductCategory::find( $accepted[ 'id' ] );
        $this->assertSame( $storeA->id, (int) $created->store_id );
        $this->assertSame( $ownParent->id, (int) $created->parent_id );
    }

    public function test_store_admin_cannot_put_public_category(): void
    {
        $store = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $store );

        $category = $this->makeCategory( [ 'name' => 'Put Public ' . uniqid(), 'store_id' => null ] );

        $this->json( 'PUT', 'api/crud/ns.products-categories/' . $category->id, [
            'name' => 'Should Not Change',
            'general' => [ 'displays_on_pos' => 1 ],
        ] )->assertStatus( 403 );

        $this->assertNotSame( 'Should Not Change', $category->fresh()->name );
    }

    public function test_store_admin_cannot_put_other_store_category(): void
    {
        $storeA = $this->makeStore();
        $storeB = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $storeA ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $storeA );

        $category = $this->makeCategory( [ 'name' => 'Put Other ' . uniqid(), 'store_id' => $storeB->id ] );

        $this->json( 'PUT', 'api/crud/ns.products-categories/' . $category->id, [
            'name' => 'Should Not Change',
            'general' => [ 'displays_on_pos' => 1 ],
        ] )->assertStatus( 403 );

        $this->assertNotSame( 'Should Not Change', $category->fresh()->name );
    }

    public function test_store_admin_can_put_own_category(): void
    {
        $store = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $store );

        $category = $this->makeCategory( [ 'name' => 'Put Own ' . uniqid(), 'store_id' => $store->id ] );

        $this->json( 'PUT', 'api/crud/ns.products-categories/' . $category->id, [
            'name' => 'Put Own Renamed',
            'general' => [ 'displays_on_pos' => 1 ],
            'store_id' => null,
        ] )->assertStatus( 200 );

        $fresh = $category->fresh();
        $this->assertSame( 'Put Own Renamed', $fresh->name );
        $this->assertSame( $store->id, (int) $fresh->store_id );
    }

    public function test_super_admin_can_put_any_category(): void
    {
        $this->actingAs( $this->platformAdmin() );
        app( StoreService::class )->defineCurrentStore( null );

        $store = $this->makeStore();
        $category = $this->makeCategory( [ 'name' => 'Put Admin ' . uniqid(), 'store_id' => $store->id ] );

        $this->json( 'PUT', 'api/crud/ns.products-categories/' . $category->id, [
            'name' => 'Put Admin Renamed',
            'general' => [ 'displays_on_pos' => 1 ],
        ] )->assertStatus( 200 );

        $this->assertSame( 'Put Admin Renamed', $category->fresh()->name );
    }

    public function test_mcp_update_category_tool_rejects_public_category(): void
    {
        $store = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $store );

        $public = $this->makeCategory( [ 'name' => 'MCP Public ' . uniqid(), 'store_id' => null ] );

        $rejected = $this->runMcpTool( UpdateCategoryTool::class, [
            'id' => $public->id,
            'name' => 'Should Not Change',
        ] );

        $this->assertTrue( $rejected[ 'error' ] ?? false );
        $this->assertNotSame( 'Should Not Change', $public->fresh()->name );
    }

    public function test_coupon_filters_reject_private_categories(): void
    {
        $store = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $store );

        $public = $this->makeCategory( [ 'name' => 'Coupon Filter Public ' . uniqid(), 'store_id' => null ] );
        $private = $this->makeCategory( [ 'name' => 'Coupon Filter Private ' . uniqid(), 'store_id' => $store->id ] );

        $crud = new CouponCrud;

        $this->assertIsArray(
            $crud->filterPostInputs( [ 'categories' => [ $public->id ] ] )
        );

        try {
            $crud->filterPostInputs( [ 'categories' => [ $private->id ] ] );
            $this->fail( 'A private category must not be accepted by CouponCrud.' );
        } catch ( \Exception $exception ) {
            $this->assertStringContainsString( 'public categories', $exception->getMessage() );
        }
    }

    public function test_cli_reads_only_public_categories(): void
    {
        $public = $this->makeCategory( [ 'name' => 'CLI Read Public ' . uniqid(), 'store_id' => null ] );
        $store = $this->makeStore();
        $own = $this->makeCategory( [ 'name' => 'CLI Read Store ' . uniqid(), 'store_id' => $store->id ] );
        $other = $this->makeCategory( [ 'name' => 'CLI Read Other ' . uniqid(), 'store_id' => $this->makeStore()->id ] );

        $ids = ProductCategory::visibleToCurrentStore()->pluck( 'id' )->all();

        $this->assertContains( $public->id, $ids );
        $this->assertNotContains( $own->id, $ids );
        $this->assertNotContains( $other->id, $ids );
    }

    public function test_authenticated_context_without_store_sees_no_categories(): void
    {
        $store = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( null );

        $token = 'NoStore' . uniqid();
        $public = $this->makeCategory( [ 'name' => $token . 'Public', 'store_id' => null ] );
        $own = $this->makeCategory( [ 'name' => $token . 'Own', 'store_id' => $store->id ] );
        $other = $this->makeCategory( [ 'name' => $token . 'Other', 'store_id' => $this->makeStore()->id ] );

        $scopeIds = ProductCategory::visibleToCurrentStore()->pluck( 'id' )->all();
        $query = ProductCategory::query();
        ( new ProductCategoryCrud )->hook( $query );
        $hookIds = $query->pluck( 'id' )->all();

        foreach ( [ $scopeIds, $hookIds ] as $ids ) {
            $this->assertCount( 0, $ids );
            $this->assertNotContains( $public->id, $ids );
            $this->assertNotContains( $own->id, $ids );
            $this->assertNotContains( $other->id, $ids );
        }
    }

    public function test_super_admin_without_store_context_sees_all_categories(): void
    {
        $this->actingAs( $this->platformAdmin() );
        app( StoreService::class )->defineCurrentStore( null );

        $storeA = $this->makeStore();
        $storeB = $this->makeStore();
        $token = 'AdminMatrix' . uniqid();
        $public = $this->makeCategory( [ 'name' => $token . 'Public', 'store_id' => null ] );
        $storeACategory = $this->makeCategory( [ 'name' => $token . 'A', 'store_id' => $storeA->id ] );
        $storeBCategory = $this->makeCategory( [ 'name' => $token . 'B', 'store_id' => $storeB->id ] );

        $scopeQuery = ProductCategory::query()->whereIn( 'id', [
            $public->id,
            $storeACategory->id,
            $storeBCategory->id,
        ] );
        $scopeIds = $scopeQuery->visibleToCurrentStore()->pluck( 'id' )->all();

        $hookQuery = ProductCategory::query()->whereIn( 'id', [
            $public->id,
            $storeACategory->id,
            $storeBCategory->id,
        ] );
        ( new ProductCategoryCrud )->hook( $hookQuery );
        $hookIds = $hookQuery->pluck( 'id' )->all();

        foreach ( [ $scopeIds, $hookIds ] as $ids ) {
            $this->assertContains( $public->id, $ids );
            $this->assertContains( $storeACategory->id, $ids );
            $this->assertContains( $storeBCategory->id, $ids );
        }
    }

    public function test_super_admin_can_put_and_delete_public_and_other_store_categories(): void
    {
        $this->actingAs( $this->platformAdmin() );
        app( StoreService::class )->defineCurrentStore( null );

        $store = $this->makeStore();
        $public = $this->makeCategory( [ 'name' => 'Admin Write Public ' . uniqid(), 'store_id' => null ] );
        $other = $this->makeCategory( [ 'name' => 'Admin Write Other ' . uniqid(), 'store_id' => $store->id ] );

        foreach ( [ $public, $other ] as $category ) {
            $renamed = $category->name . ' Renamed';

            $this->json( 'PUT', 'api/crud/ns.products-categories/' . $category->id, [
                'name' => $renamed,
                'general' => [ 'displays_on_pos' => 1 ],
            ] )->assertStatus( 200 );

            $this->assertSame( $renamed, $category->fresh()->name );
        }

        foreach ( [ $public, $other ] as $category ) {
            $this->json( 'DELETE', 'api/crud/ns.products-categories/' . $category->id )
                ->assertStatus( 200 );

            $this->assertDatabaseMissing( 'nexopos_products_categories', [ 'id' => $category->id ] );
        }
    }

    public function test_coupon_filters_reject_other_store_and_put_private_categories(): void
    {
        $store = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $store );

        $public = $this->makeCategory( [ 'name' => 'Coupon Matrix Public ' . uniqid(), 'store_id' => null ] );
        $own = $this->makeCategory( [ 'name' => 'Coupon Matrix Own ' . uniqid(), 'store_id' => $store->id ] );
        $other = $this->makeCategory( [ 'name' => 'Coupon Matrix Other ' . uniqid(), 'store_id' => $this->makeStore()->id ] );

        $crud = new CouponCrud;

        $this->assertIsArray( $crud->filterPostInputs( [ 'categories' => [ $public->id ] ] ) );
        $this->assertIsArray( $crud->filterPutInputs( [ 'categories' => [ $public->id ] ], new Coupon ) );

        foreach ( [ $own, $other ] as $privateCategory ) {
            try {
                $crud->filterPostInputs( [ 'categories' => [ $privateCategory->id ] ] );
                $this->fail( 'A private category must not be accepted by CouponCrud POST.' );
            } catch ( \Exception $exception ) {
                $this->assertStringContainsString( 'public categories', $exception->getMessage() );
            }

            try {
                $crud->filterPutInputs( [ 'categories' => [ $privateCategory->id ] ], new Coupon );
                $this->fail( 'A private category must not be accepted by CouponCrud PUT.' );
            } catch ( \Exception $exception ) {
                $this->assertStringContainsString( 'public categories', $exception->getMessage() );
            }
        }
    }

    public function test_category_crud_list_with_exclude_id_uses_base_table(): void
    {
        $store = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $store );

        $token = 'ExcludeId' . uniqid();
        $excluded = $this->makeCategory( [ 'name' => $token . 'Excluded', 'store_id' => null ] );
        $visible = $this->makeCategory( [ 'name' => $token . 'Visible', 'store_id' => $store->id ] );

        $response = $this->getJson(
            'api/crud/ns.products-categories?exclude_id=' . $excluded->id . '&search=' . $token
        );
        $response->assertStatus( 200 );

        $ids = collect( $response->json( 'data' ) )->pluck( 'id' )->all();

        $this->assertContains( $visible->id, $ids );
        $this->assertNotContains( $excluded->id, $ids );
    }

    public function test_store_admin_cannot_open_inaccessible_category_edit_pages(): void
    {
        $storeA = $this->makeStore();
        $storeB = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $storeA ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $storeA );

        $public = $this->makeCategory( [ 'name' => 'Edit Page Public ' . uniqid(), 'store_id' => null ] );
        $other = $this->makeCategory( [ 'name' => 'Edit Page Other ' . uniqid(), 'store_id' => $storeB->id ] );

        foreach ( [ $public, $other ] as $category ) {
            $this->get( '/dashboard/products/categories/edit/' . $category->id )
                ->assertStatus( 403 );
        }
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
