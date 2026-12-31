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
use App\Models\UserAttribute;
use App\Models\UserRoleRelation;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\NsMultiStore\Jobs\ExecuteAutoCategoryRulesJob;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Models\StoreOption;
use Modules\NsMultiStore\Providers\NsMultiStoreServiceProvider;
use Modules\NsMultiStore\Services\AutoCategoryRulesService;
use Modules\NsMultiStore\Services\StoreService;
use Modules\NsMultiStore\Tests\Traits\WithEmployees;
use RuntimeException;
use Tests\TestCase;

class AutoCategoryRulesProgressTest extends TestCase
{
    use WithEmployees;

    protected array $createdCategoryIds = [];

    protected array $createdProductIds = [];

    protected array $createdRoleIds = [];

    protected array $createdUserIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call( 'modules:migrate', [ 'moduleNamespace' => 'NsMultiStore' ] );
        ns()->registerGatePermissions();

        $this->cleanMultiStoreData();
        StoreOption::query()->delete();

        app()->singleton( StoreService::class );
        app( StoreService::class )->defineCurrentStore( null );

        if ( UnitGroup::count() === 0 ) {
            UnitGroup::factory()->create();
        }
        if ( Unit::count() === 0 ) {
            Unit::factory()->create( [ 'group_id' => UnitGroup::first()->id, 'base_unit' => true ] );
        }
        if ( TaxGroup::count() === 0 ) {
            TaxGroup::factory()->create();
        }

        $this->seedStandardTree();
    }

    protected function tearDown(): void
    {
        Product::withoutGlobalScopes()->whereIn( 'id', $this->createdProductIds )->delete();
        ProductCategory::withoutGlobalScopes()->whereIn( 'id', $this->createdCategoryIds )->delete();
        $this->createdProductIds = [];
        $this->createdCategoryIds = [];

        ProductCategory::withoutGlobalScopes()->whereBetween( 'id', [ 268, 318 ] )->delete();

        if ( ! empty( $this->createdUserIds ) ) {
            UserRoleRelation::whereIn( 'user_id', $this->createdUserIds )->delete();
            UserAttribute::whereIn( 'user_id', $this->createdUserIds )->delete();
            User::whereIn( 'id', $this->createdUserIds )->delete();
            foreach ( $this->createdUserIds as $userId ) {
                Cache::forget( 'ns-all-permissions-' . $userId );
            }
            $this->createdUserIds = [];
        }

        if ( ! empty( $this->createdRoleIds ) ) {
            RolePermission::whereIn( 'role_id', $this->createdRoleIds )->delete();
            Role::whereIn( 'id', $this->createdRoleIds )->delete();
            $this->createdRoleIds = [];
        }

        $this->cleanMultiStoreData();
        StoreOption::query()->delete();

        app( StoreService::class )->defineCurrentStore( null );
        app()->instance( 'current_store_id', null );
        app()->instance( 'current_store', null );
        app()->instance( 'visible_store_ids', [] );
        NsMultiStoreServiceProvider::resetScopeBeforeUpdate();

        parent::tearDown();
    }

    protected function seedStandardTree(): void
    {
        $tree = [
            268 => [ '饮料', null ], 269 => [ '碳酸饮料', 268 ], 270 => [ '果汁', 268 ],
            271 => [ '茶饮', 268 ], 272 => [ '水', 268 ], 273 => [ '功能饮料', 268 ], 274 => [ '咖啡', 268 ],
            275 => [ '零食', null ], 276 => [ '膨化食品', 275 ], 277 => [ '饼干', 275 ],
            278 => [ '糖果', 275 ], 279 => [ '坚果炒货', 275 ], 280 => [ '肉干肉脯', 275 ],
            281 => [ '日用', null ], 282 => [ '洗护用品', 281 ], 283 => [ '纸品', 281 ],
            284 => [ '清洁用品', 281 ], 285 => [ '个人护理', 281 ],
            286 => [ '烟酒', null ], 287 => [ '香烟', 286 ], 288 => [ '白酒', 286 ],
            289 => [ '啤酒', 286 ], 290 => [ '葡萄酒', 286 ], 291 => [ '其他酒类', 286 ],
            292 => [ '熟食', null ], 293 => [ '卤味', 292 ], 294 => [ '面包点心', 292 ],
            295 => [ '即食餐', 292 ], 296 => [ '烤肠', 292 ], 297 => [ '关东煮', 292 ],
            298 => [ '速食', null ], 299 => [ '方便面', 298 ], 300 => [ '自热食品', 298 ],
            301 => [ '速冻水饺', 298 ], 302 => [ '罐头', 298 ], 303 => [ '微波食品', 298 ],
            304 => [ '乳制品', null ], 305 => [ '纯牛奶', 304 ], 306 => [ '酸奶', 304 ],
            307 => [ '奶酪', 304 ], 308 => [ '乳饮料', 304 ], 309 => [ '黄油', 304 ],
            310 => [ '文具', null ], 311 => [ '笔类', 310 ], 312 => [ '本册', 310 ],
            313 => [ '纸张', 310 ], 314 => [ '办公用品', 310 ],
            315 => [ '计生用品', null ], 316 => [ '避孕套', 315 ], 317 => [ '润滑液', 315 ],
            318 => [ '验孕用品', 315 ],
        ];

        $now = now();
        $authorId = (int) ( User::query()->min( 'id' ) ?: 1 );
        $rows = [];

        foreach ( $tree as $id => [ $name, $parentId ] ) {
            $rows[] = [
                'id' => $id,
                'name' => $name,
                'parent_id' => $parentId,
                'store_id' => null,
                'displays_on_pos' => 1,
                'total_items' => 0,
                'author_id' => $authorId,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        ProductCategory::insert( $rows );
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

    protected function makeCategory( ?int $storeId, string $name, ?int $parentId = null ): ProductCategory
    {
        $category = ProductCategory::factory()->create( [
            'name' => $name,
            'store_id' => $storeId,
            'parent_id' => $parentId,
        ] );

        $this->createdCategoryIds[] = $category->id;

        return $category;
    }

    protected function makeProduct( string $scope, ?int $storeId, int $categoryId, ?string $name = null ): Product
    {
        $attributes = [
            'scope' => $scope,
            'store_id' => $storeId,
            'category_id' => $categoryId,
            'status' => 'available',
        ];

        if ( $name !== null ) {
            $attributes[ 'name' ] = $name;
        }

        $product = Product::forceCreate( Product::factory()->raw( $attributes ) );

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

        $suffix = Str::lower( Str::random( 12 ) );
        $role = Role::create( [
            'namespace' => 'nexopos.test.progress.' . $suffix,
            'name' => 'Progress Test Role ' . $suffix,
            'description' => 'Temporary role for progress regression tests.',
        ] );
        $role->addPermissions( $permissions );

        $this->createdRoleIds[] = $role->id;

        $user = $this->createEmployee( [ $store ], $role->namespace );
        $this->createdUserIds[] = $user->id;
        Cache::forget( 'ns-all-permissions-' . $user->id );

        return $user;
    }

    public function test_execute_queues_job_and_progress_endpoint_checks_permissions_and_404(): void
    {
        $store = $this->makeStore();
        $source = $this->makeCategory( $store->id, 'Queued Source' );
        $target = $this->makeCategory( $store->id, 'Queued Target' );
        $product = $this->makeProduct( 'store', $store->id, $source->id );

        $admin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->createdUserIds[] = $admin->id;
        $this->actingAs( $admin );
        $this->bindStore( $store );

        $rule = [
            'mode' => 'include',
            'category_ids' => [ $source->id ],
            'include_children' => true,
            'target_category_id' => $target->id,
        ];

        Queue::fake();

        $response = $this->postJson( '/api/products/category-auto-rules/execute', $rule )
            ->assertStatus( 200 )
            ->assertJsonPath( 'status', 'success' )
            ->assertJsonStructure( [ 'data' => [ 'token', 'total' ] ] )
            ->assertJsonPath( 'data.total', 1 );

        $token = $response->json( 'data.token' );

        // The request did not synchronously move the product.
        $this->assertSame( $source->id, (int) Product::withoutGlobalScopes()->find( $product->id )->category_id );

        Queue::assertPushed( ExecuteAutoCategoryRulesJob::class, function ( ExecuteAutoCategoryRulesJob $job ) use ( $store, $admin, $token ): bool {
            return $job->token === $token
                && $job->storeId === $store->id
                && $job->operatorId === $admin->id
                && $job->rule[ 'target_category_id' ] !== null;
        } );

        $this->getJson( '/api/products/category-auto-rules/progress/' . $token )
            ->assertStatus( 200 )
            ->assertJsonPath( 'data.status', 'queued' )
            ->assertJsonPath( 'data.processed', 0 )
            ->assertJsonPath( 'data.total', 1 );

        $this->getJson( '/api/products/category-auto-rules/progress/unknown-token' )
            ->assertStatus( 404 );

        $readOnly = $this->makeEmployeeWithPermissions( $store, [ 'nexopos.read.categories' ] );
        $this->actingAs( $readOnly );
        $this->getJson( '/api/products/category-auto-rules/progress/' . $token )
            ->assertStatus( 403 );
    }

    public function test_progress_updates_per_chunk_with_store_isolation_logging_and_idempotency(): void
    {
        $store = $this->makeStore();
        $otherStore = $this->makeStore();
        $source = $this->makeCategory( $store->id, 'Chunk Source' );
        $target = $this->makeCategory( $store->id, 'Chunk Target' );
        $otherSource = $this->makeCategory( $otherStore->id, 'Other Source' );

        $template = Product::factory()->raw( [
            'scope' => 'store',
            'store_id' => $store->id,
            'category_id' => $source->id,
            'status' => 'available',
        ] );
        $now = now();
        $rows = [];
        for ( $i = 0; $i < 620; $i++ ) {
            $row = $template;
            $row[ 'name' ] = 'Queued Product ' . $i;
            $row[ 'barcode' ] = 'QUEUED-' . $store->id . '-' . $i;
            $row[ 'created_at' ] = $now;
            $row[ 'updated_at' ] = $now;
            $rows[] = $row;
        }
        $maxIdBefore = (int) Product::withoutGlobalScopes()->max( 'id' );
        DB::table( 'nexopos_products' )->insert( $rows );
        $batchIds = Product::withoutGlobalScopes()
            ->where( 'category_id', $source->id )
            ->where( 'store_id', $store->id )
            ->where( 'id', '>', $maxIdBefore )
            ->pluck( 'id' )
            ->map( fn ( $id ) => (int) $id )
            ->all();
        $this->createdProductIds = array_merge( $this->createdProductIds, $batchIds );
        $this->assertCount( 620, $batchIds );

        $pOther = $this->makeProduct( 'store', $otherStore->id, $otherSource->id );
        $pPlatform = $this->makeProduct( 'platform', null, $source->id );

        $admin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->createdUserIds[] = $admin->id;
        $this->actingAs( $admin );
        $this->bindStore( $store );

        $rule = [
            'mode' => 'include',
            'category_ids' => [ $source->id ],
            'include_children' => true,
            'target_category_id' => $target->id,
        ];

        $service = app( AutoCategoryRulesService::class );
        $prepared = $service->prepareExecution( $rule, $admin->id );
        $token = $prepared[ 'token' ];
        $this->assertSame( 620, $prepared[ 'total' ] );

        $progressSnapshots = [];
        $capturing = true;
        Event::listen( KeyWritten::class, function ( KeyWritten $event ) use ( &$progressSnapshots, &$capturing, $token ): void {
            if ( $capturing && str_contains( (string) $event->key, AutoCategoryRulesService::progressCacheKey( $token ) ) && is_array( $event->value ) ) {
                $progressSnapshots[] = $event->value;
            }
        } );

        $logs = [];
        Log::listen( function ( $entry ) use ( &$logs ): void {
            if ( $entry->message === 'category_auto_rules_execute' ) {
                $logs[] = $entry->context;
            }
        } );

        $job = new ExecuteAutoCategoryRulesJob( $prepared[ 'rule' ], $admin->id, $store->id, $token );
        $job->handle( $service );
        $capturing = false;

        $progress = $service->getProgress( $token );
        $this->assertSame( 'completed', $progress[ 'status' ] );
        $this->assertSame( 620, $progress[ 'total' ] );
        $this->assertSame( 620, $progress[ 'processed' ] );
        $this->assertSame( 620, $progress[ 'success' ] );
        $this->assertSame( 0, $progress[ 'failed' ] );
        $this->assertSame( 2, $progress[ 'updated_chunks' ] );
        $this->assertNotNull( $progress[ 'started_at' ] );
        $this->assertNotEmpty( array_filter( $progressSnapshots, fn ( array $state ): bool => (int) ( $state[ 'processed' ] ?? 0 ) === 500 ) );
        $this->assertCount( 1, $logs );
        $this->assertSame( 620, $logs[ 0 ][ 'success' ] );

        $this->assertSame( 0, Product::withoutGlobalScopes()
            ->whereIn( 'id', $batchIds )
            ->where( 'category_id', '!=', $target->id )
            ->count() );
        $this->assertSame( 620, (int) ProductCategory::find( $target->id )->total_items );
        $this->assertSame( $otherSource->id, (int) Product::withoutGlobalScopes()->find( $pOther->id )->category_id );
        $this->assertSame( $source->id, (int) Product::withoutGlobalScopes()->find( $pPlatform->id )->category_id );

        // Re-running the same snapshot is idempotent.
        $job->handle( $service );
        $this->assertSame( 0, $service->getProgress( $token )[ 'success' ] );
        $this->assertSame( 'completed', $service->getProgress( $token )[ 'status' ] );
    }

    public function test_job_failed_writes_failed_progress_and_error(): void
    {
        $store = $this->makeStore();
        $source = $this->makeCategory( $store->id, 'Fail Source' );
        $target = $this->makeCategory( $store->id, 'Fail Target' );
        $this->makeProduct( 'store', $store->id, $source->id );

        $admin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->createdUserIds[] = $admin->id;
        $this->actingAs( $admin );
        $this->bindStore( $store );

        $service = app( AutoCategoryRulesService::class );
        $prepared = $service->prepareExecution( [
            'mode' => 'include',
            'category_ids' => [ $source->id ],
            'include_children' => true,
            'target_category_id' => $target->id,
        ], $admin->id );

        $errors = [];
        Log::listen( function ( $entry ) use ( &$errors ): void {
            if ( $entry->message === 'category_auto_rules_job_failed' ) {
                $errors[] = $entry->context;
            }
        } );

        $job = new ExecuteAutoCategoryRulesJob( $prepared[ 'rule' ], $admin->id, $store->id, $prepared[ 'token' ] );
        $job->failed( new RuntimeException( 'Simulated worker crash' ) );

        $progress = $service->getProgress( $prepared[ 'token' ] );
        $this->assertSame( 'failed', $progress[ 'status' ] );
        $this->assertSame( 'Simulated worker crash', $progress[ 'error' ] );
        $this->assertSame( $prepared[ 'total' ], $progress[ 'total' ] );
        $this->assertCount( 1, $errors );
        $this->assertSame( 'Simulated worker crash', $errors[ 0 ][ 'error' ] );
    }

    public function test_suggested_snapshot_is_frozen_at_dispatch(): void
    {
        $store = $this->makeStore();
        $source = $this->makeCategory( $store->id, 'Snapshot Source' );
        $targetA = $this->makeCategory( $store->id, '糖果', 275 );
        $targetB = $this->makeCategory( $store->id, '饼干', 275 );
        $product = $this->makeProduct( 'store', $store->id, $source->id, '悠哈软糖50g' );

        $admin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->createdUserIds[] = $admin->id;
        $this->actingAs( $admin );
        $this->bindStore( $store );

        $rule = [
            'mode' => 'include',
            'category_ids' => [ $source->id ],
            'include_children' => true,
            'target_category_id' => null,
            'target_mode' => 'suggested',
            'target_scope' => 'standard',
            'suggestion_snapshot' => [ $product->id => $targetA->id ],
        ];

        $service = app( AutoCategoryRulesService::class );
        $prepared = $service->prepareExecution( $rule, $admin->id );

        // Simulate the user changing the suggestion after dispatch; the queued job
        // must still apply the frozen snapshot.
        $this->putJson( '/api/products/category-auto-rules', array_merge( $rule, [
            'suggestion_snapshot' => [ $product->id => $targetB->id ],
        ] ) )->assertStatus( 200 );

        ( new ExecuteAutoCategoryRulesJob( $prepared[ 'rule' ], $admin->id, $store->id, $prepared[ 'token' ] ) )
            ->handle( $service );

        $this->assertSame( $targetA->id, (int) Product::withoutGlobalScopes()->find( $product->id )->category_id );
        $this->assertSame( 'completed', $service->getProgress( $prepared[ 'token' ] )[ 'status' ] );
        $this->assertSame( 1, $service->getProgress( $prepared[ 'token' ] )[ 'success' ] );
    }
}
