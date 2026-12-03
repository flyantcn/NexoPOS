<?php

namespace Modules\NsMultiStore\Tests\Feature;

use App\Crud\ProductCrud;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Role;
use App\Models\TaxGroup;
use App\Models\Unit;
use App\Models\UnitGroup;
use App\Models\User;
use App\Models\UserAttribute;
use Illuminate\Support\Facades\Artisan;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Models\StoreProduct;
use Modules\NsMultiStore\Services\StoreService;
use Tests\TestCase;

class ProductScopeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        try {
            Artisan::call( 'modules:migrate', [ 'moduleNamespace' => 'NsMultiStore' ] );
        } catch ( \Throwable $e ) {
            // 表已由外部迁移建好时忽略 ucwords bug
        }

        ns()->registerGatePermissions();

        $admin = User::whereHas( 'roles', fn ( $query ) => $query->where( 'namespace', Role::ADMIN ) )->first();
        $this->actingAs( $admin );

        if ( $admin && ! $admin->attribute ) {
            UserAttribute::forceCreate( [
                'user_id'  => $admin->id,
                'theme'    => 'light',
                'language' => 'en',
            ] );
            $admin->refresh();
        }

        if ( UnitGroup::count() === 0 ) {
            UnitGroup::factory()->create();
        }
        if ( Unit::count() === 0 ) {
            Unit::factory()->create( [
                'group_id'  => UnitGroup::first()->id,
                'base_unit' => true,
            ] );
        }
        if ( TaxGroup::count() === 0 ) {
            TaxGroup::factory()->create();
        }
        if ( ProductCategory::count() === 0 ) {
            ProductCategory::factory()->create();
        }

        StoreProduct::withoutGlobalScopes()->delete();
        Product::withoutGlobalScopes()->delete();
        Store::query()->delete();

        app()->singleton( StoreService::class );
        app( StoreService::class )->defineCurrentStore( null );

        // Provider 的静态 $hooksRegistered 标记在测试多次刷新应用后会跳过 register()，
        // 这里按 Provider::register() 的同一方式补回容器绑定。
        app()->bind( 'current_store_id', fn ( $app ) => $app->make( StoreService::class )->getCurrentStoreId() );
        app()->bind( 'current_store', fn ( $app ) => $app->make( StoreService::class )->getCurrentStore() );
        app()->bind( 'visible_store_ids', fn ( $app ) => $app->make( StoreService::class )->getVisibleStoreIds() );

        // 同样的静态标记也会跳过 Hook::addAction，这里重置后重新注册一次
        $reflection = new \ReflectionClass( \Modules\NsMultiStore\Providers\NsMultiStoreServiceProvider::class );
        $property = $reflection->getProperty( 'hooksRegistered' );
        $property->setAccessible( true );
        $property->setValue( false );
        ( new \Modules\NsMultiStore\Providers\NsMultiStoreServiceProvider( app() ) )->register();
    }

    protected function tearDown(): void
    {
        \Modules\NsMultiStore\Providers\NsMultiStoreServiceProvider::resetScopeBeforeUpdate();

        parent::tearDown();
    }

    private function makeHeadquarter(): Store
    {
        return Store::factory()->create( [
            'type'     => Store::TYPE_CHAIN,
            'parent_id' => null,
            'status'   => Store::STATUS_ACTIVE,
        ] );
    }

    private function makeBranch( Store $headquarter ): Store
    {
        return Store::factory()->create( [
            'type'      => Store::TYPE_CHAIN,
            'parent_id' => $headquarter->id,
            'status'    => Store::STATUS_ACTIVE,
        ] );
    }

    private function defineCurrentStore( Store $store ): void
    {
        app( StoreService::class )->defineCurrentStore( $store );
    }

    private function makeProduct( string $scope, ?int $storeId, string $status = 'available' ): Product
    {
        return Product::forceCreate( Product::factory()->raw( [
            'scope'    => $scope,
            'store_id' => $storeId,
            'status'   => $status,
        ] ) );
    }

    private function fireAfterPost( Product $product, array $inputs = [] ): void
    {
        \App\Classes\Hook::action( 'App\Crud\ProductCrud@afterPost', $inputs, $product, $inputs );
    }

    private function fireAfterPut( Product $product, array $inputs = [] ): void
    {
        \App\Classes\Hook::action( 'App\Crud\ProductCrud@afterPut', $inputs, $product, $inputs );
    }

    private function publishedCount( Product $product ): int
    {
        return StoreProduct::withoutGlobalScopes()->where( 'product_id', $product->id )->count();
    }

    public function test_hq_product_defaults_to_chain_scope(): void
    {
        $headquarter = $this->makeHeadquarter();
        $this->defineCurrentStore( $headquarter );

        $inputs = ( new ProductCrud )->filterPostInputs( [ 'is_global_product' => false ] );

        $this->assertSame( 'chain', $inputs[ 'scope' ] );
        $this->assertEquals( $headquarter->id, $inputs[ 'store_id' ] );
    }

    public function test_hq_global_product_defaults_to_platform_scope_and_is_published(): void
    {
        $headquarter = $this->makeHeadquarter();
        $branch = $this->makeBranch( $headquarter );
        $this->defineCurrentStore( $headquarter );

        $inputs = ( new ProductCrud )->filterPostInputs( [ 'is_global_product' => true ] );

        $this->assertSame( 'platform', $inputs[ 'scope' ] );
        $this->assertNull( $inputs[ 'store_id' ] );

        $product = $this->makeProduct( $inputs[ 'scope' ], $inputs[ 'store_id' ] );
        $this->fireAfterPost( $product, $inputs );

        $this->assertSame( 2, $this->publishedCount( $product ) );
    }

    public function test_branch_product_defaults_to_store_scope(): void
    {
        $headquarter = $this->makeHeadquarter();
        $branch = $this->makeBranch( $headquarter );
        $this->defineCurrentStore( $branch );

        $inputs = ( new ProductCrud )->filterPostInputs( [ 'is_global_product' => false ] );

        $this->assertSame( 'store', $inputs[ 'scope' ] );
        $this->assertEquals( $branch->id, $inputs[ 'store_id' ] );
    }

    public function test_branch_cannot_see_another_branch_store_product(): void
    {
        $headquarter = $this->makeHeadquarter();
        $branchB = $this->makeBranch( $headquarter );
        $branchC = $this->makeBranch( $headquarter );

        $product = $this->makeProduct( 'store', $branchB->id );

        $this->defineCurrentStore( $branchC );
        $visibleIds = Product::query()->pluck( 'id' )->toArray();

        $this->assertNotContains( $product->id, $visibleIds );
    }

    public function test_branch_can_see_headquarter_chain_product(): void
    {
        $headquarter = $this->makeHeadquarter();
        $branch = $this->makeBranch( $headquarter );

        $product = $this->makeProduct( 'chain', $headquarter->id );

        $this->defineCurrentStore( $branch );
        $visibleIds = Product::query()->pluck( 'id' )->toArray();

        $this->assertContains( $product->id, $visibleIds );
    }

    public function test_switching_platform_product_to_chain_clears_store_products(): void
    {
        $headquarter = $this->makeHeadquarter();
        $this->makeBranch( $headquarter );

        $product = $this->makeProduct( 'platform', null );
        $this->assertSame( 2, $this->publishedCount( $product ) );

        $updated = Product::withoutGlobalScopes()->find( $product->id );
        $updated->forceFill( [ 'scope' => 'chain', 'store_id' => $headquarter->id ] )->save();
        $this->fireAfterPut( $updated );

        $this->assertSame( 0, $this->publishedCount( $product ) );
    }

    public function test_switching_chain_product_to_platform_creates_store_products(): void
    {
        $headquarter = $this->makeHeadquarter();
        $this->makeBranch( $headquarter );

        $product = $this->makeProduct( 'chain', $headquarter->id );
        $this->assertSame( 0, $this->publishedCount( $product ) );

        $updated = Product::withoutGlobalScopes()->find( $product->id );
        $updated->forceFill( [ 'scope' => 'platform', 'store_id' => null ] )->save();
        $this->fireAfterPut( $updated );

        $this->assertSame( 2, $this->publishedCount( $product ) );
    }

    public function test_created_event_publishes_platform_product_to_all_active_stores(): void
    {
        $headquarter = $this->makeHeadquarter();
        $this->makeBranch( $headquarter );

        $product = $this->makeProduct( 'platform', null );

        $this->assertSame( 2, $this->publishedCount( $product ) );
    }
}
