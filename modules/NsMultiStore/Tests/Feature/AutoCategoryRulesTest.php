<?php

namespace Modules\NsMultiStore\Tests\Feature;

use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Role;
use App\Models\TaxGroup;
use App\Models\Unit;
use App\Models\UnitGroup;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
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

        $this->postJson( '/api/products/category-auto-rules/execute', $payload )
            ->assertStatus( 200 )
            ->assertJsonPath( 'status', 'success' )
            ->assertJsonPath( 'data.success', 1 );
    }
}
