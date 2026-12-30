<?php

namespace Modules\NsMultiStore\Tests\Feature;

use App\Exceptions\NotEnoughPermissionException;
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
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\NsMultiStore\Jobs\ExecuteAutoCategoryRulesJob;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Models\StoreOption;
use Modules\NsMultiStore\Providers\NsMultiStoreServiceProvider;
use Modules\NsMultiStore\Services\AutoCategoryRulesService;
use Modules\NsMultiStore\Services\StoreOptionService;
use Modules\NsMultiStore\Services\StoreService;
use Modules\NsMultiStore\Tests\Traits\WithEmployees;
use Tests\TestCase;

class AutoCategoryRulesTest extends TestCase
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
        Product::withoutGlobalScopes()->whereIn( 'id', $this->createdProductIds )->delete();
        ProductCategory::withoutGlobalScopes()->whereIn( 'id', $this->createdCategoryIds )->delete();
        $this->createdProductIds = [];
        $this->createdCategoryIds = [];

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

        // Leave no store or user-store binding that could leak into POS tests.
        $this->cleanMultiStoreData();
        StoreOption::query()->delete();

        app( StoreService::class )->defineCurrentStore( null );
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

    protected function makeProduct( string $scope, ?int $storeId, int $categoryId ): Product
    {
        $product = Product::forceCreate( Product::factory()->raw( [
            'scope' => $scope,
            'store_id' => $storeId,
            'category_id' => $categoryId,
            'status' => 'available',
        ] ) );

        $this->createdProductIds[] = $product->id;

        return $product;
    }

    /**
     * Create a user bound to $store with a role having exactly $permissions.
     */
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
            'namespace' => 'nexopos.test.auto-rules.' . $suffix,
            'name' => 'Auto Rules Test Role ' . $suffix,
            'description' => 'Temporary role for permission regression tests.',
        ] );
        $role->addPermissions( $permissions );

        $this->createdRoleIds[] = $role->id;

        $user = $this->createEmployee( [ $store ], $role->namespace );
        $this->createdUserIds[] = $user->id;
        Cache::forget( 'ns-all-permissions-' . $user->id );

        return $user;
    }

    public function test_rule_is_persisted_at_store_level_and_whitelisted(): void
    {
        $store = $this->makeStore();
        $source = $this->makeCategory( $store->id, 'Source' );
        $target = $this->makeCategory( $store->id, 'Target' );

        $this->bindStore( $store );
        $this->actingAs( $this->createEmployee( [ $store ], Role::STOREADMIN ) );

        $rule = [
            'mode' => 'include',
            'category_ids' => [ $source->id ],
            'include_children' => true,
            'target_category_id' => $target->id,
        ];

        app( AutoCategoryRulesService::class )->saveRule( $rule );

        $this->assertContains( StoreOptionService::KEY_AUTO_CATEGORY_RULES, StoreOptionService::STORE_LEVEL_KEYS );
        $this->assertSame( $rule, app( AutoCategoryRulesService::class )->getRule() );
        $this->assertSame( 1, StoreOption::where( 'store_id', $store->id )->count() );
    }

    public function test_include_mode_with_children_recursively_moves_only_own_store_products(): void
    {
        $store = $this->makeStore();
        $otherStore = $this->makeStore();
        $root = $this->makeCategory( $store->id, 'Root' );
        $child = $this->makeCategory( $store->id, 'Child', $root->id );
        $grandChild = $this->makeCategory( $store->id, 'Grandchild', $child->id );
        $target = $this->makeCategory( $store->id, 'Target' );
        $outside = $this->makeCategory( $store->id, 'Outside' );

        $pRoot = $this->makeProduct( 'store', $store->id, $root->id );
        $pChild = $this->makeProduct( 'store', $store->id, $child->id );
        $pGrand = $this->makeProduct( 'store', $store->id, $grandChild->id );
        $pAlready = $this->makeProduct( 'store', $store->id, $target->id );
        $pOutside = $this->makeProduct( 'store', $store->id, $outside->id );
        $pPlatform = $this->makeProduct( 'platform', null, $root->id );
        $pOtherStore = $this->makeProduct( 'store', $otherStore->id, $root->id );
        $pChain = $this->makeProduct( 'chain', $store->id, $root->id );

        $this->bindStore( $store );
        $this->actingAs( $this->createEmployee( [ $store ], Role::STOREADMIN ) );

        $service = app( AutoCategoryRulesService::class );
        $rule = [
            'mode' => 'include',
            'category_ids' => [ $root->id ],
            'include_children' => true,
            'target_category_id' => $target->id,
        ];

        $preview = $service->preview( $rule );
        $this->assertSame( 3, $preview[ 'total' ] );
        $this->assertSame( [ $pRoot->id, $pChild->id, $pGrand->id ], array_column( $preview[ 'items' ], 'id' ) );

        $result = $service->execute( $rule, auth()->id() );
        $this->assertSame( 3, $result[ 'success' ] );
        $this->assertSame( 0, $result[ 'failed' ] );
        $this->assertContains( $root->id, $result[ 'affected_categories' ] );
        $this->assertContains( $target->id, $result[ 'affected_categories' ] );

        $this->assertSame( $target->id, (int) Product::withoutGlobalScopes()->find( $pRoot->id )->category_id );
        $this->assertSame( $target->id, (int) Product::withoutGlobalScopes()->find( $pChild->id )->category_id );
        $this->assertSame( $target->id, (int) Product::withoutGlobalScopes()->find( $pGrand->id )->category_id );
        $this->assertSame( $target->id, (int) Product::withoutGlobalScopes()->find( $pAlready->id )->category_id );
        $this->assertSame( $outside->id, (int) Product::withoutGlobalScopes()->find( $pOutside->id )->category_id );
        $this->assertSame( $root->id, (int) Product::withoutGlobalScopes()->find( $pPlatform->id )->category_id );
        $this->assertSame( $root->id, (int) Product::withoutGlobalScopes()->find( $pOtherStore->id )->category_id );
        $this->assertSame( $root->id, (int) Product::withoutGlobalScopes()->find( $pChain->id )->category_id );

        $this->assertSame( 0, $service->execute( $rule, auth()->id() )[ 'success' ] );
        $this->assertSame( 4, ProductCategory::find( $target->id )->total_items );
        $this->assertGreaterThan( 0, ProductCategory::find( $root->id )->total_items );
    }

    public function test_include_children_false_only_moves_direct_category_products(): void
    {
        $store = $this->makeStore();
        $root = $this->makeCategory( $store->id, 'Root' );
        $child = $this->makeCategory( $store->id, 'Child', $root->id );
        $target = $this->makeCategory( $store->id, 'Target' );

        $pRoot = $this->makeProduct( 'store', $store->id, $root->id );
        $pChild = $this->makeProduct( 'store', $store->id, $child->id );

        $this->bindStore( $store );
        $this->actingAs( $this->createEmployee( [ $store ], Role::STOREADMIN ) );

        $rule = [
            'mode' => 'include',
            'category_ids' => [ $root->id ],
            'include_children' => false,
            'target_category_id' => $target->id,
        ];

        $this->assertSame( 1, app( AutoCategoryRulesService::class )->preview( $rule )[ 'total' ] );
        $this->assertSame( 1, app( AutoCategoryRulesService::class )->execute( $rule, auth()->id() )[ 'success' ] );
        $this->assertSame( $target->id, (int) Product::withoutGlobalScopes()->find( $pRoot->id )->category_id );
        $this->assertSame( $child->id, (int) Product::withoutGlobalScopes()->find( $pChild->id )->category_id );
    }

    public function test_exclude_mode_moves_all_other_store_products_except_excluded_and_platform(): void
    {
        $store = $this->makeStore();
        $excluded = $this->makeCategory( $store->id, 'Excluded' );
        $child = $this->makeCategory( $store->id, 'Excluded Child', $excluded->id );
        $other = $this->makeCategory( $store->id, 'Other' );
        $target = $this->makeCategory( $store->id, 'Target' );

        $pExcluded = $this->makeProduct( 'store', $store->id, $excluded->id );
        $pChild = $this->makeProduct( 'store', $store->id, $child->id );
        $pOther = $this->makeProduct( 'store', $store->id, $other->id );
        $pAlready = $this->makeProduct( 'store', $store->id, $target->id );
        $pPlatform = $this->makeProduct( 'platform', null, $other->id );

        $this->bindStore( $store );
        $this->actingAs( $this->createEmployee( [ $store ], Role::STOREADMIN ) );

        $rule = [
            'mode' => 'exclude',
            'category_ids' => [ $excluded->id ],
            'include_children' => true,
            'target_category_id' => $target->id,
        ];

        $service = app( AutoCategoryRulesService::class );
        $this->assertSame( 1, $service->preview( $rule )[ 'total' ] );
        $result = $service->execute( $rule, auth()->id() );
        $this->assertSame( 1, $result[ 'success' ] );
        $this->assertSame( $target->id, (int) Product::withoutGlobalScopes()->find( $pOther->id )->category_id );
        $this->assertSame( $excluded->id, (int) Product::withoutGlobalScopes()->find( $pExcluded->id )->category_id );
        $this->assertSame( $child->id, (int) Product::withoutGlobalScopes()->find( $pChild->id )->category_id );
        $this->assertSame( $target->id, (int) Product::withoutGlobalScopes()->find( $pAlready->id )->category_id );
        $this->assertSame( $other->id, (int) Product::withoutGlobalScopes()->find( $pPlatform->id )->category_id );
    }

    public function test_target_cannot_be_source_or_descendant(): void
    {
        $store = $this->makeStore();
        $root = $this->makeCategory( $store->id, 'Root' );
        $child = $this->makeCategory( $store->id, 'Child', $root->id );
        $grand = $this->makeCategory( $store->id, 'Grandchild', $child->id );
        $target = $this->makeCategory( $store->id, 'Target' );
        $this->makeProduct( 'store', $store->id, $root->id );

        $this->bindStore( $store );
        $this->actingAs( $this->createEmployee( [ $store ], Role::STOREADMIN ) );

        $service = app( AutoCategoryRulesService::class );

        try {
            $service->preview( [
                'mode' => 'include', 'category_ids' => [ $root->id ],
                'include_children' => true, 'target_category_id' => $root->id,
            ] );
            $this->fail( 'Expected target==source to be rejected.' );
        } catch ( InvalidArgumentException $exception ) {
            $this->assertTrue(
                str_contains( $exception->getMessage(), 'target category' ) || str_contains( $exception->getMessage(), '目标分类不能是源分类' )
            );
        }

        try {
            $service->execute( [
                'mode' => 'include', 'category_ids' => [ $root->id ],
                'include_children' => true, 'target_category_id' => $grand->id,
            ], auth()->id() );
            $this->fail( 'Expected target==descendant to be rejected.' );
        } catch ( InvalidArgumentException $exception ) {
            $this->assertTrue(
                str_contains( $exception->getMessage(), 'target category' ) || str_contains( $exception->getMessage(), '目标分类不能是源分类' )
            );
        }

        $this->assertSame( 1, $service->preview( [
            'mode' => 'include', 'category_ids' => [ $root->id ],
            'include_children' => true, 'target_category_id' => $target->id,
        ] )[ 'total' ] );
    }

    public function test_execute_writes_operation_log(): void
    {
        $store = $this->makeStore();
        $source = $this->makeCategory( $store->id, 'Source' );
        $target = $this->makeCategory( $store->id, 'Target' );
        $this->makeProduct( 'store', $store->id, $source->id );

        $this->bindStore( $store );
        $admin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->actingAs( $admin );

        $logs = [];
        Log::listen( function ( $entry ) use ( &$logs ): void {
            if ( $entry->message === 'category_auto_rules_execute' ) {
                $logs[] = $entry->context;
            }
        } );

        $rules = app( AutoCategoryRulesService::class );
        $rule = [
            'mode' => 'include', 'category_ids' => [ $source->id ],
            'include_children' => true, 'target_category_id' => $target->id,
        ];
        $preview = $rules->preview( $rule );
        $result = $rules->execute( $rule, $admin->id );

        $this->assertSame( $preview[ 'total' ], $result[ 'success' ] );
        $this->assertCount( 1, $logs );
        $this->assertSame( $admin->id, $logs[ 0 ][ 'operator_id' ] );
        $this->assertSame( 1, $logs[ 0 ][ 'success' ] );
        $this->assertSame( $source->id, $logs[ 0 ][ 'rule' ][ 'category_ids' ][ 0 ] );
    }

    public function test_api_endpoints_require_permissions_and_return_preview(): void
    {
        $store = $this->makeStore();
        $source = $this->makeCategory( $store->id, 'Source' );
        $target = $this->makeCategory( $store->id, 'Target' );
        $this->makeProduct( 'store', $store->id, $source->id );

        $admin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->actingAs( $admin );
        $this->get( ns()->route( 'ns.dashboard.home' ) )->assertStatus( 200 );
        $this->bindStore( $store );

        $payload = [
            'mode' => 'include', 'category_ids' => [ $source->id ],
            'include_children' => true, 'target_category_id' => $target->id,
        ];

        $this->postJson( '/api/products/category-auto-rules/preview', $payload )
            ->assertStatus( 200 )
            ->assertJsonPath( 'status', 'success' )
            ->assertJsonPath( 'data.total', 1 );

        $this->putJson( '/api/products/category-auto-rules', $payload )
            ->assertStatus( 200 )
            ->assertJsonPath( 'status', 'success' );

        $this->getJson( '/api/products/category-auto-rules' )
            ->assertStatus( 200 )
            ->assertJsonPath( 'data.target_category_id', $target->id );

        Queue::fake();

        $response = $this->postJson( '/api/products/category-auto-rules/execute', $payload )
            ->assertStatus( 200 )
            ->assertJsonPath( 'status', 'success' )
            ->assertJsonStructure( [ 'data' => [ 'token', 'total' ] ] )
            ->assertJsonPath( 'data.total', 1 );

        $token = $response->json( 'data.token' );

        Queue::assertPushed( ExecuteAutoCategoryRulesJob::class, function ( ExecuteAutoCategoryRulesJob $job ) use ( $token ): bool {
            $job->handle( app( AutoCategoryRulesService::class ) );

            return $job->token === $token;
        } );

        $this->getJson( '/api/products/category-auto-rules/progress/' . $token )
            ->assertStatus( 200 )
            ->assertJsonPath( 'data.status', 'completed' )
            ->assertJsonPath( 'data.success', 1 );
    }

    public function test_write_endpoints_return_403_when_permissions_are_missing(): void
    {
        $store = $this->makeStore();
        $source = $this->makeCategory( $store->id, 'Source' );
        $target = $this->makeCategory( $store->id, 'Target' );
        $this->makeProduct( 'store', $store->id, $source->id );

        $payload = [
            'mode' => 'include',
            'category_ids' => [ $source->id ],
            'include_children' => true,
            'target_category_id' => $target->id,
        ];

        $scenarios = [
            [ 'nexopos.update.categories' ],
            [ 'nexopos.read.categories' ],
        ];

        foreach ( $scenarios as $permissions ) {
            $user = $this->makeEmployeeWithPermissions( $store, $permissions );
            $this->actingAs( $user );
            $this->bindStore( $store );

            $this->withoutExceptionHandling();
            try {
                $this->assertThrows(
                    fn () => $this->postJson( '/api/products/category-auto-rules/preview', $payload ),
                    NotEnoughPermissionException::class
                );
            } finally {
                $this->withExceptionHandling();
            }

            $this->postJson( '/api/products/category-auto-rules/preview', $payload )
                ->assertStatus( 403 );
            $this->postJson( '/api/products/category-auto-rules/execute', $payload )
                ->assertStatus( 403 );
            $this->putJson( '/api/products/category-auto-rules', $payload )
                ->assertStatus( 403 );
        }
    }

    public function test_execute_crosses_multiple_chunks_and_is_idempotent(): void
    {
        $store = $this->makeStore();
        $source = $this->makeCategory( $store->id, 'Batch Source' );
        $target = $this->makeCategory( $store->id, 'Batch Target' );
        $pAlready = $this->makeProduct( 'store', $store->id, $target->id );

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
            $row[ 'name' ] = 'Batch Product ' . $i;
            $row[ 'barcode' ] = 'BATCH-' . $store->id . '-' . $i;
            $row[ 'created_at' ] = $now;
            $row[ 'updated_at' ] = $now;
            $rows[] = $row;
        }

        $maxIdBefore = (int) Product::withoutGlobalScopes()->max( 'id' );
        DB::table( 'nexopos_products' )->insert( $rows );

        $batchIds = Product::withoutGlobalScopes()
            ->where( 'category_id', $source->id )
            ->where( 'store_id', $store->id )
            ->where( 'scope', 'store' )
            ->where( 'id', '>', $maxIdBefore )
            ->orderBy( 'id' )
            ->pluck( 'id' )
            ->map( fn ( $id ) => (int) $id )
            ->all();
        $this->createdProductIds = array_merge( $this->createdProductIds, $batchIds );
        $this->assertCount( 620, $batchIds );

        $this->bindStore( $store );
        $admin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->createdUserIds[] = $admin->id;
        $this->actingAs( $admin );

        $rule = [
            'mode' => 'include',
            'category_ids' => [ $source->id ],
            'include_children' => true,
            'target_category_id' => $target->id,
        ];

        $service = app( AutoCategoryRulesService::class );
        $this->assertSame( 620, $service->preview( $rule )[ 'total' ] );

        $chunkCursors = [];
        $capturing = true;
        DB::listen( function ( $query ) use ( &$chunkCursors, &$capturing ): void {
            if ( ! $capturing ) {
                return;
            }
            if ( str_contains( $query->sql, 'nexopos_products' )
                && str_contains( $query->sql, 'limit 500' )
                && str_contains( $query->sql, '"id" > ?' ) ) {
                $chunkCursors[] = $query->bindings;
            }
        } );

        $logs = [];
        Log::listen( function ( $entry ) use ( &$logs ): void {
            if ( $entry->message === 'category_auto_rules_execute' ) {
                $logs[] = $entry->context;
            }
        } );

        $result = $service->execute( $rule, $admin->id );
        $capturing = false;

        $this->assertSame( 620, $result[ 'success' ] );
        $this->assertSame( 0, $result[ 'failed' ] );
        $this->assertSame( 620, $result[ 'total' ] );
        $this->assertCount( 3, $chunkCursors );
        $this->assertSame( 0, (int) end( $chunkCursors[ 0 ] ) );
        $this->assertSame( max( array_slice( $batchIds, 0, 500 ) ), (int) end( $chunkCursors[ 1 ] ) );
        $this->assertSame( max( $batchIds ), (int) end( $chunkCursors[ 2 ] ) );
        $this->assertCount( 1, $logs );
        $this->assertSame( 2, $logs[ 0 ][ 'updated_chunks' ] );

        $this->assertSame( 0, Product::withoutGlobalScopes()
            ->whereIn( 'id', $batchIds )
            ->where( 'category_id', '!=', $target->id )
            ->count() );
        $this->assertSame( $target->id, (int) Product::withoutGlobalScopes()->find( $pAlready->id )->category_id );
        $this->assertSame( 0, (int) ProductCategory::find( $source->id )->total_items );
        $this->assertSame( 621, (int) ProductCategory::find( $target->id )->total_items );

        $again = $service->execute( $rule, $admin->id );
        $this->assertSame( 0, $again[ 'success' ] );
        $this->assertSame( 0, $again[ 'failed' ] );
        $this->assertSame( 0, $again[ 'total' ] );
    }
}
