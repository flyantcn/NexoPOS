<?php

namespace Modules\NsMultiStore\Tests\Feature;

use App\Models\Permission;
use App\Models\ProductCategory;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Providers\NsMultiStoreServiceProvider;
use Modules\NsMultiStore\Services\ProductImportService;
use Modules\NsMultiStore\Services\CategoryTemplateService;
use Modules\NsMultiStore\Services\StoreService;
use Modules\NsMultiStore\Tests\Traits\WithEmployees;
use Tests\TestCase;

class ProductCategoryTemplateTest extends TestCase
{
    use WithEmployees;

    private const PERMISSION = 'nexopos.import.category-templates';

    protected array $existingCategoryIds = [];

    protected array $existingStoreIds = [];

    protected array $createdUserIds = [];

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        try {
            Artisan::call( 'modules:migrate', [ 'moduleNamespace' => 'NsMultiStore' ] );
        } catch ( \Throwable $e ) {
            // static test database may already hold the module tables
        }

        Permission::firstOrCreate(
            [ 'namespace' => self::PERMISSION ],
            [ 'name' => 'Import Category Templates', 'description' => 'Test permission.' ]
        );

        foreach ( [ Role::ADMIN, Role::STOREADMIN ] as $roleNamespace ) {
            $role = Role::namespace( $roleNamespace );

            if ( $role instanceof Role && ! $role->permissions()->pluck( 'nexopos_permissions.namespace' )->contains( self::PERMISSION ) ) {
                $role->addPermissions( self::PERMISSION );
            }
        }

        ns()->registerGatePermissions();

        $admin = User::whereHas( 'roles', fn ( $query ) => $query->where( 'namespace', Role::ADMIN ) )->first();

        if ( ! $admin instanceof User ) {
            $attributes = User::factory()->raw();
            unset( $attributes[ 'email_verified_at' ] );
            $attributes[ 'username' ] = 'template-admin-' . uniqid();
            $admin = User::forceCreate( $attributes );

            $relation = new \Modules\NsMultiStore\Models\UserRoleRelation;
            $relation->user_id = $admin->id;
            $relation->role_id = Role::namespace( Role::ADMIN )->id;
            $relation->save();
        }

        $this->admin = $admin;
        Cache::forget( 'ns-all-permissions-' . $admin->id );

        $this->existingCategoryIds = ProductCategory::withoutGlobalScopes()->pluck( 'id' )->all();
        $this->existingStoreIds = Store::query()->pluck( 'id' )->all();

        app()->singleton( StoreService::class );
        app( StoreService::class )->defineCurrentStore( null );
    }

    protected function tearDown(): void
    {
        $newCategoryIds = array_diff( ProductCategory::withoutGlobalScopes()->pluck( 'id' )->all(), $this->existingCategoryIds );

        if ( ! empty( $newCategoryIds ) ) {
            ProductCategory::withoutGlobalScopes()->whereIn( 'id', $newCategoryIds )->delete();
        }

        $newStoreIds = array_diff( Store::query()->pluck( 'id' )->all(), $this->existingStoreIds );
        $userIds = array_unique( $this->createdUserIds );

        // 先删用户-店铺关联，再删店铺：nsmultistore_users_stores_relations.store_id 有外键约束。
        if ( ! empty( $newStoreIds ) || ! empty( $userIds ) ) {
            $relationQuery = \Modules\NsMultiStore\Models\UserStoreRelation::query();

            if ( ! empty( $newStoreIds ) ) {
                $relationQuery->orWhereIn( 'store_id', $newStoreIds );
            }

            if ( ! empty( $userIds ) ) {
                $relationQuery->orWhereIn( 'user_id', $userIds );
            }

            $relationQuery->delete();
        }

        if ( ! empty( $newStoreIds ) ) {
            \Modules\NsMultiStore\Models\StoreProduct::withoutGlobalScopes()->whereIn( 'store_id', $newStoreIds )->delete();
            Store::query()->whereIn( 'id', $newStoreIds )->delete();
        }

        foreach ( $userIds as $userId ) {
            \App\Models\UserRoleRelation::query()->where( 'user_id', $userId )->delete();
            \App\Models\UserAttribute::query()->where( 'user_id', $userId )->delete();
            User::withoutGlobalScopes()->where( 'id', $userId )->delete();
        }

        NsMultiStoreServiceProvider::resetScopeBeforeUpdate();

        Mockery::close();

        parent::tearDown();
    }

    public function test_template_list_returns_3_templates(): void
    {
        $this->actingAs( $this->admin );
        Cache::forget( 'ns-all-permissions-' . $this->admin->id );

        $response = $this->getJson( '/api/products/category-templates' );

        $response->assertOk();
        $response->assertJsonPath( 'status', 'success' );
        $this->assertCount( 3, $response->json( 'data' ) );
        $this->assertSame(
            [ 'convenience-store', 'supermarket', 'bakery' ],
            array_column( $response->json( 'data' ), 'id' )
        );
        $this->assertSame( 51, $response->json( 'data.0.categoryCount' ) );
    }

    public function test_template_apply_creates_categories_with_correct_ownership(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $storeAdmin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->createdUserIds[] = $storeAdmin->id;
        Cache::forget( 'ns-all-permissions-' . $storeAdmin->id );

        $this->actingAs( $storeAdmin );
        $this->withStoreContext( $store );

        $result = app( CategoryTemplateService::class )->applyTemplate( 'convenience-store', (int) $storeAdmin->id );

        $this->assertSame( 51, $result[ 'createdCount' ] );
        $this->assertSame( 0, $result[ 'skippedCount' ] );

        $parent = ProductCategory::withoutGlobalScopes()->where( 'name', '饮料' )->where( 'store_id', $store->id )->firstOrFail();
        $this->assertSame( $store->id, (int) $parent->store_id );
        $this->assertNull( $parent->parent_id );
    }

    public function test_template_apply_is_idempotent(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $storeAdmin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->createdUserIds[] = $storeAdmin->id;
        Cache::forget( 'ns-all-permissions-' . $storeAdmin->id );

        $this->actingAs( $storeAdmin );
        $this->withStoreContext( $store );

        $service = app( CategoryTemplateService::class );
        $first = $service->applyTemplate( 'bakery', (int) $storeAdmin->id );
        $second = $service->applyTemplate( 'bakery', (int) $storeAdmin->id );

        $this->assertSame( 43, $first[ 'createdCount' ] );
        $this->assertSame( 0, $first[ 'skippedCount' ] );
        $this->assertSame( 0, $second[ 'createdCount' ] );
        $this->assertSame( 43, $second[ 'skippedCount' ] );
        $this->assertSame(
            1,
            ProductCategory::withoutGlobalScopes()->where( 'name', '面包' )->where( 'store_id', $store->id )->count(),
            '重复导入不应产生同名一级分类。'
        );
    }

    public function test_template_apply_handles_second_level_parents(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $storeAdmin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->createdUserIds[] = $storeAdmin->id;
        Cache::forget( 'ns-all-permissions-' . $storeAdmin->id );

        $this->actingAs( $storeAdmin );
        $this->withStoreContext( $store );

        app( CategoryTemplateService::class )->applyTemplate( 'convenience-store', (int) $storeAdmin->id );

        $parent = ProductCategory::withoutGlobalScopes()->where( 'name', '饮料' )->where( 'store_id', $store->id )->firstOrFail();
        $child = ProductCategory::withoutGlobalScopes()->where( 'name', '碳酸饮料' )->where( 'store_id', $store->id )->firstOrFail();

        $this->assertSame( (int) $parent->id, (int) $child->parent_id );
    }

    public function test_template_apply_with_super_admin_context(): void
    {
        $this->actingAs( $this->admin );
        Cache::forget( 'ns-all-permissions-' . $this->admin->id );

        app( StoreService::class )->defineCurrentStore( null );
        app()->instance( 'current_store_id', null );
        app()->instance( 'current_store', null );

        $result = app( CategoryTemplateService::class )->applyTemplate( 'bakery', (int) $this->admin->id );

        $this->assertSame( 43, $result[ 'createdCount' ] );

        $parent = ProductCategory::withoutGlobalScopes()->where( 'name', '面包' )->whereNull( 'store_id' )->firstOrFail();
        $this->assertNull( $parent->store_id );
    }

    public function test_template_apply_requires_permission(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $cashier = $this->createEmployee( [ $store ], Role::STORECASHIER );
        $this->createdUserIds[] = $cashier->id;
        Cache::forget( 'ns-all-permissions-' . $cashier->id );

        $this->actingAs( $cashier );
        $this->withStoreContext( $store );

        $this->postJson( '/api/products/category-templates/apply', [ 'templateId' => 'bakery' ] )
            ->assertStatus( 403 );
    }

    public function test_template_apply_transaction_rollback_on_error(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $storeAdmin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->createdUserIds[] = $storeAdmin->id;
        Cache::forget( 'ns-all-permissions-' . $storeAdmin->id );

        $this->actingAs( $storeAdmin );
        $this->withStoreContext( $store );

        $real = app( ProductImportService::class );
        $calls = 0;
        $mock = Mockery::mock( ProductImportService::class )->makePartial();
        $mock->shouldReceive( 'resolveCategoryForTemplate' )
            ->andReturnUsing( function ( ...$args ) use ( $real, &$calls ) {
                $calls++;

                if ( $calls === 3 ) {
                    throw new \RuntimeException( 'forced failure' );
                }

                return $real->resolveCategoryForTemplate( ...$args );
            } );
        app()->instance( ProductImportService::class, $mock );

        $before = ProductCategory::withoutGlobalScopes()->pluck( 'id' )->all();

        try {
            app( CategoryTemplateService::class )->applyTemplate( 'bakery', (int) $storeAdmin->id );
            $this->fail( 'Expected the forced exception to bubble up.' );
        } catch ( \RuntimeException $exception ) {
            $this->assertSame( 'forced failure', $exception->getMessage() );
        }

        $after = ProductCategory::withoutGlobalScopes()->pluck( 'id' )->all();
        $this->assertSame( $before, $after, '事务回滚后不应留下任何新建分类。' );
    }

    private function withStoreContext( Store $store ): void
    {
        $storeService = app( StoreService::class );
        $storeService->defineCurrentStore( $store );

        app()->instance( 'current_store_id', $store->id );
        app()->instance( 'current_store', $store );
        app()->instance( 'visible_store_ids', $storeService->getVisibleStoreIds() );
    }
}
