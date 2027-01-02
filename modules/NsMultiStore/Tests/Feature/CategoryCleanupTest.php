<?php

namespace Modules\NsMultiStore\Tests\Feature;

use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\TaxGroup;
use App\Models\Unit;
use App\Models\UnitGroup;
use App\Models\User;
use App\Models\UserRoleRelation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Models\StoreOption;
use Modules\NsMultiStore\Providers\NsMultiStoreServiceProvider;
use Modules\NsMultiStore\Services\CategoryCleanupService;
use Modules\NsMultiStore\Services\StoreService;
use Modules\NsMultiStore\Tests\Traits\WithEmployees;
use Tests\TestCase;

class CategoryCleanupTest extends TestCase
{
    use WithEmployees;

    protected array $createdCategoryIds = [];

    protected array $createdProductIds = [];

    protected array $createdRoleIds = [];

    protected array $createdUserIds = [];

    protected array $createdOrderProductIds = [];

    protected array $createdCouponCategoryIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call( 'modules:migrate', [ 'moduleNamespace' => 'NsMultiStore' ] );
        ns()->registerGatePermissions();
        $this->cleanMultiStoreData();
        StoreOption::query()->delete();

        app()->singleton( StoreService::class );
        app( StoreService::class )->defineCurrentStore( null );
        app()->instance( 'current_store_id', null );
        app()->instance( 'current_store', null );
        app()->instance( 'visible_store_ids', [] );
        NsMultiStoreServiceProvider::resetScopeBeforeUpdate();

        if ( UnitGroup::count() === 0 ) {
            UnitGroup::factory()->create();
        }
        if ( Unit::count() === 0 ) {
            Unit::factory()->create( [ 'group_id' => UnitGroup::first()->id, 'base_unit' => true ] );
        }
        if ( TaxGroup::count() === 0 ) {
            TaxGroup::factory()->create();
        }

        $now = now();
        $authorId = (int) ( User::query()->min( 'id' ) ?: 1 );
        $tree = [
            268 => [ '饮料', null ], 269 => [ '碳酸饮料', 268 ], 275 => [ '零食', null ],
            276 => [ '膨化食品', 275 ], 277 => [ '饼干', 275 ], 278 => [ '糖果', 275 ],
            286 => [ '烟酒', null ], 287 => [ '香烟', 286 ],
            298 => [ '速食', null ], 299 => [ '方便面', 298 ],
            315 => [ '计生用品', null ], 316 => [ '避孕套', 315 ],
        ];

        $rows = [];
        foreach ( $tree as $id => [ $name, $parentId ] ) {
            $rows[] = [
                'id' => $id, 'name' => $name, 'parent_id' => $parentId, 'store_id' => null,
                'displays_on_pos' => 1, 'total_items' => 0, 'author_id' => $authorId,
                'created_at' => $now, 'updated_at' => $now,
            ];
        }
        ProductCategory::insert( $rows );
    }

    protected function tearDown(): void
    {
        DB::table( 'nexopos_orders_products' )->whereIn( 'id', $this->createdOrderProductIds )->delete();
        DB::table( 'nexopos_coupons_categories' )->whereIn( 'id', $this->createdCouponCategoryIds )->delete();
        Product::withoutGlobalScopes()->whereIn( 'id', $this->createdProductIds )->delete();
        ProductCategory::withoutGlobalScopes()->whereIn( 'id', $this->createdCategoryIds )->delete();
        ProductCategory::withoutGlobalScopes()->whereIn( 'id', [ 268, 269, 275, 276, 277, 278, 286, 287, 298, 299, 315, 316 ] )->delete();

        if ( ! empty( $this->createdUserIds ) ) {
            UserRoleRelation::whereIn( 'user_id', $this->createdUserIds )->delete();
            User::whereIn( 'id', $this->createdUserIds )->delete();
            foreach ( $this->createdUserIds as $userId ) {
                Cache::forget( 'ns-all-permissions-' . $userId );
            }
        }
        if ( ! empty( $this->createdRoleIds ) ) {
            RolePermission::whereIn( 'role_id', $this->createdRoleIds )->delete();
            Role::whereIn( 'id', $this->createdRoleIds )->delete();
        }

        $this->cleanMultiStoreData();
        StoreOption::query()->delete();

        app()->instance( 'current_store_id', null );
        app()->instance( 'current_store', null );
        app()->instance( 'visible_store_ids', [] );
        NsMultiStoreServiceProvider::resetScopeBeforeUpdate();

        parent::tearDown();
    }

    protected function makeStore(): Store
    {
        return Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
    }

    protected function bindStore( Store $store ): void
    {
        app()->instance( 'current_store_id', $store->id );
        app( StoreService::class )->defineCurrentStore( $store );
    }

    protected function makeCategory( ?int $storeId, string $name ): ProductCategory
    {
        $category = ProductCategory::factory()->create( [
            'name' => $name, 'store_id' => $storeId, 'parent_id' => null, 'displays_on_pos' => 1,
        ] );
        $this->createdCategoryIds[] = $category->id;

        return $category;
    }

    protected function makeProduct( Store $store, int $categoryId, string $name ): Product
    {
        $product = Product::forceCreate( Product::factory()->raw( [
            'scope' => 'store', 'store_id' => $store->id, 'category_id' => $categoryId,
            'status' => 'available', 'name' => $name,
        ] ) );
        $this->createdProductIds[] = $product->id;

        return $product;
    }

    protected function makeEmployeeWithPermissions( Store $store, array $permissions ): User
    {
        foreach ( $permissions as $namespace ) {
            Permission::firstOrCreate(
                [ 'namespace' => $namespace ],
                [ 'name' => $namespace, 'description' => $namespace ]
            );
        }
        ns()->registerGatePermissions();

        $suffix = Str::lower( Str::random( 10 ) );
        $role = Role::create( [
            'namespace' => 'nexopos.test.cleanup.' . $suffix,
            'name' => 'Cleanup Test Role ' . $suffix,
            'description' => 'Temporary role for cleanup permission tests.',
        ] );
        $role->addPermissions( $permissions );
        $this->createdRoleIds[] = $role->id;

        $user = $this->createEmployee( [ $store ], $role->namespace );
        $this->createdUserIds[] = $user->id;
        Cache::forget( 'ns-all-permissions-' . $user->id );

        return $user;
    }

    public function test_analyze_classifies_platform_noise_empty_duplicate_and_in_use(): void
    {
        $store = $this->makeStore();
        $user = $this->makeEmployeeWithPermissions( $store, [ 'nexopos.read.categories' ] );
        $this->bindStore( $store );
        $this->actingAs( $user );

        $noiseEmpty = $this->makeCategory( $store->id, '测试分类' );
        $noiseUsed = $this->makeCategory( $store->id, '1-5元' );
        $empty = $this->makeCategory( $store->id, '低温奶酪' );
        $duplicate = $this->makeCategory( $store->id, '饼干' );
        $inUse = $this->makeCategory( $store->id, '特色零食' );
        $this->makeProduct( $store, $noiseUsed->id, '测试商品' );
        $this->makeProduct( $store, $duplicate->id, '奥利奥' );
        $this->makeProduct( $store, $inUse->id, '特色零食' );
        $this->makeProduct( $store, 2, '默认分类商品' );

        $result = app( CategoryCleanupService::class )->analyze();
        $items = collect( $result[ 'items' ] )->keyBy( 'id' );

        $this->assertSame( CategoryCleanupService::KIND_PLATFORM, $items[ 268 ][ 'analysis_kind' ] );
        $this->assertTrue( $items[ 268 ][ 'is_platform' ] );
        $this->assertFalse( $items[ 268 ][ 'can_disable' ] );
        $this->assertFalse( $items[ 268 ][ 'can_delete' ] );
        $this->assertSame( CategoryCleanupService::KIND_PLATFORM, $items[ 316 ][ 'analysis_kind' ] );

        $this->assertSame( CategoryCleanupService::KIND_NOISE_EMPTY, $items[ $noiseEmpty->id ][ 'analysis_kind' ] );
        $this->assertSame( CategoryCleanupService::ACTION_DISABLE, $items[ $noiseEmpty->id ][ 'recommended_action' ] );
        $this->assertSame( CategoryCleanupService::KIND_NOISE_HAS_PRODUCTS, $items[ $noiseUsed->id ][ 'analysis_kind' ] );
        $this->assertSame( 'none', $items[ $noiseUsed->id ][ 'recommended_action' ] );
        $this->assertStringContainsString( 'POS 分类筛选不可见', $items[ $noiseUsed->id ][ 'reason' ] );

        $this->assertSame( CategoryCleanupService::KIND_EMPTY, $items[ $empty->id ][ 'analysis_kind' ] );
        $this->assertSame( CategoryCleanupService::ACTION_DISABLE, $items[ $empty->id ][ 'recommended_action' ] );

        $this->assertSame( CategoryCleanupService::KIND_DUPLICATE, $items[ $duplicate->id ][ 'analysis_kind' ] );
        $this->assertStringContainsString( '277 饼干', $items[ $duplicate->id ][ 'reason' ] );

        $this->assertSame( CategoryCleanupService::KIND_IN_USE, $items[ $inUse->id ][ 'analysis_kind' ] );
        $this->assertSame( 'keep', $items[ $inUse->id ][ 'recommended_action' ] );
        $this->assertGreaterThanOrEqual( 2, $result[ 'summary' ][ 'cleanable' ] );
    }

    public function test_execute_disable_and_delete_enforce_all_references_and_log(): void
    {
        $store = $this->makeStore();
        $admin = $this->makeEmployeeWithPermissions( $store, [
            'nexopos.update.categories', 'nexopos.delete.categories',
        ] );
        $this->bindStore( $store );
        $this->actingAs( $admin );

        $plainEmpty = $this->makeCategory( $store->id, '空分类甲' );
        $withProduct = $this->makeCategory( $store->id, '有商品分类' );
        $this->makeProduct( $store, $withProduct->id, '商品' );

        $orderRef = $this->makeCategory( $store->id, '订单引用分类' );
        $this->createdOrderProductIds[] = DB::table( 'nexopos_orders_products' )->insertGetId( [
            'name' => '快照商品', 'product_id' => 1, 'order_id' => 1, 'unit_id' => 1,
            'unit_quantity_id' => 1, 'product_category_id' => $orderRef->id, 'quantity' => 1,
        ] );

        $couponRef = $this->makeCategory( $store->id, '优惠券引用分类' );
        $this->createdCouponCategoryIds[] = DB::table( 'nexopos_coupons_categories' )->insertGetId( [
            'coupon_id' => 1, 'category_id' => $couponRef->id,
        ] );

        $parentRef = $this->makeCategory( $store->id, '父分类' );
        ProductCategory::factory()->create( [
            'name' => '子分类', 'store_id' => $store->id, 'parent_id' => $parentRef->id,
        ] );
        $this->createdCategoryIds[] = (int) ProductCategory::where( 'parent_id', $parentRef->id )->value( 'id' );

        $scaleRef = $this->makeCategory( $store->id, '量程分类' );
        $scaleRef->update( [ 'scale_range_id' => 1 ] );

        $service = app( CategoryCleanupService::class );
        $logs = [];
        Log::listen( function ( $entry ) use ( &$logs ): void {
            if ( $entry->message === 'category_cleanup' ) {
                $logs[] = $entry->context;
            }
        } );

        $disable = $service->execute( [ 268, 316, $withProduct->id, $plainEmpty->id ], CategoryCleanupService::ACTION_DISABLE, $admin->id );
        $this->assertSame( 2, $disable[ 'success' ] );
        $this->assertSame( 2, $disable[ 'failed' ] );
        $this->assertSame( 0, (int) ProductCategory::find( $withProduct->id )->displays_on_pos );
        $this->assertSame( 1, (int) ProductCategory::find( 268 )->displays_on_pos );
        $this->assertSame( 1, (int) ProductCategory::find( 316 )->displays_on_pos );

        $delete = $service->execute(
            [ 268, 316, $withProduct->id, $orderRef->id, $couponRef->id, $parentRef->id, $scaleRef->id, $plainEmpty->id ],
            CategoryCleanupService::ACTION_DELETE,
            $admin->id
        );
        $this->assertSame( 1, $delete[ 'success' ] );
        $this->assertSame( 7, $delete[ 'failed' ] );
        $this->assertSame( 'delete', $delete[ 'action' ] );
        $this->assertNull( ProductCategory::find( $plainEmpty->id ) );
        $this->assertNotNull( ProductCategory::find( 268 ) );
        $this->assertNotNull( ProductCategory::find( 316 ) );
        $this->assertNotNull( ProductCategory::find( $orderRef->id ) );

        $reasons = collect( $delete[ 'details' ] )->keyBy( 'id' );
        $this->assertStringContainsString( '平台级', $reasons[ 268 ][ 'reason' ] );
        $this->assertStringContainsString( '商品', $reasons[ $withProduct->id ][ 'reason' ] );
        $this->assertStringContainsString( '订单快照', $reasons[ $orderRef->id ][ 'reason' ] );
        $this->assertStringContainsString( '优惠券', $reasons[ $couponRef->id ][ 'reason' ] );
        $this->assertStringContainsString( '子分类', $reasons[ $parentRef->id ][ 'reason' ] );
        $this->assertStringContainsString( '量程', $reasons[ $scaleRef->id ][ 'reason' ] );

        $this->assertCount( 2, $logs );
        $this->assertSame( $admin->id, $logs[ 0 ][ 'operator_id' ] );
        $this->assertSame( 'delete', $logs[ 1 ][ 'action' ] );
    }

    public function test_api_permissions_analyze_and_execute(): void
    {
        $store = $this->makeStore();
        $admin = $this->makeEmployeeWithPermissions( $store, [
            'nexopos.update.categories', 'nexopos.delete.categories',
        ] );
        $readOnly = $this->makeEmployeeWithPermissions( $store, [ 'nexopos.read.categories' ] );
        $this->bindStore( $store );
        $this->actingAs( $admin );

        $empty = $this->makeCategory( $store->id, '待停用分类' );

        $this->postJson( '/api/products/categories/cleanup/analyze', [] )
            ->assertStatus( 200 )
            ->assertJsonPath( 'status', 'success' )
            ->assertJsonStructure( [ 'data' => [ 'items', 'summary' ] ] );

        $this->postJson( '/api/products/categories/cleanup/execute', [
            'ids' => [ $empty->id ], 'action' => 'disable',
        ] )->assertStatus( 200 )->assertJsonPath( 'data.success', 1 );
        $this->assertSame( 0, (int) ProductCategory::find( $empty->id )->displays_on_pos );

        $this->actingAs( $readOnly );
        $this->postJson( '/api/products/categories/cleanup/analyze', [] )->assertStatus( 403 );
        $this->postJson( '/api/products/categories/cleanup/execute', [
            'ids' => [ $empty->id ], 'action' => 'disable',
        ] )->assertStatus( 403 );
    }

    public function test_legacy_null_store_categories_are_platform_locked(): void
    {
        $store = $this->makeStore();
        $user = $this->makeEmployeeWithPermissions( $store, [ 'nexopos.read.categories' ] );
        $this->bindStore( $store );
        $this->actingAs( $user );

        $now = now();
        ProductCategory::insert( [
            'id' => 50, 'name' => '旧版共享分类', 'parent_id' => null, 'store_id' => null,
            'displays_on_pos' => 1, 'total_items' => 0, 'author_id' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ] );
        $this->createdCategoryIds[] = 50;

        $service = app( CategoryCleanupService::class );

        $items = collect( $service->analyze()[ 'items' ] )->keyBy( 'id' );
        $this->assertSame( CategoryCleanupService::KIND_PLATFORM, $items[ 50 ][ 'analysis_kind' ] );
        $this->assertTrue( $items[ 50 ][ 'is_platform' ] );
        $this->assertFalse( $items[ 50 ][ 'can_disable' ] );
        $this->assertFalse( $items[ 50 ][ 'can_delete' ] );

        $disable = $service->execute( [ 50 ], CategoryCleanupService::ACTION_DISABLE, $user->id );
        $this->assertSame( 0, $disable[ 'success' ] );
        $this->assertSame( 1, $disable[ 'failed' ] );
        $this->assertSame( 'disable', $disable[ 'action' ] );
        $this->assertSame( 1, (int) ProductCategory::find( 50 )->displays_on_pos );
        $this->assertStringContainsString( '平台级', $disable[ 'details' ][ 0 ][ 'reason' ] );

        $delete = $service->execute( [ 50 ], CategoryCleanupService::ACTION_DELETE, $user->id );
        $this->assertSame( 0, $delete[ 'success' ] );
        $this->assertSame( 1, $delete[ 'failed' ] );
        $this->assertSame( 'delete', $delete[ 'action' ] );
        $this->assertNotNull( ProductCategory::find( 50 ) );
    }

    public function test_delete_requires_delete_permission_even_with_update_permission(): void
    {
        $store = $this->makeStore();
        $user = $this->makeEmployeeWithPermissions( $store, [ 'nexopos.update.categories' ] );
        $this->bindStore( $store );
        $this->actingAs( $user );
        $empty = $this->makeCategory( $store->id, '仅停用分类' );

        $this->postJson( '/api/products/categories/cleanup/execute', [
            'ids' => [ $empty->id ], 'action' => 'delete',
        ] )->assertStatus( 403 );
        $this->assertNotNull( ProductCategory::find( $empty->id ) );
    }
}
