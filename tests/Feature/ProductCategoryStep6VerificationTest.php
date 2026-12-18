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
use App\Services\ModulesService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Models\StoreProduct;
use Modules\NsMultiStore\Models\UserStoreRelation;
use Modules\NsMultiStore\Providers\NsMultiStoreServiceProvider;
use Modules\NsMultiStore\Services\StoreService;
use Modules\NsMultiStore\Tests\Traits\WithEmployees;
use Tests\TestCase;

class ProductCategoryStep6VerificationTest extends TestCase
{
    use WithEmployees;

    private const A_PRIVATE = 'A店私有分类-6b1bdb384e4de';

    private const B_PRIVATE = 'B店私有分类-6b1bdb384e4de';

    private const PUBLIC_CATEGORY = '公共测试分类-6b1bdb384e4de';

    private const A_CHILD = 'A店子分类-6b1bdb384e4de';

    private const B_CHILD = 'B店子分类-6b1bdb384e4de';

    protected User $storeAdmin;

    protected User $admin;

    protected Store $storeA;

    protected Store $storeB;

    protected ?string $originalHideEmptyCategories = null;

    protected array $categorySnapshot = [];

    protected array $createdStoreIds = [];

    protected array $storeStatusSnapshots = [];

    protected array $createdUserIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        try {
            Artisan::call( 'modules:migrate', [ 'moduleNamespace' => 'NsMultiStore' ] );
        } catch ( \Throwable $e ) {
            // Static test database may already hold the module tables.
        }

        // The module config is loaded on boot; refresh it so CheckMigrationStatus
        // doesn't see stale pending module migrations on the dashboard page.
        Cache::forget( ModulesService::CACHE_MIGRATION_LABEL . 'NsMultiStore' );
        app()->forgetInstance( ModulesService::class );

        Permission::firstOrCreate(
            [ 'namespace' => 'nexopos.import.products' ],
            [ 'name' => 'Import Products', 'description' => 'Step 6 verification.' ]
        );
        Permission::firstOrCreate(
            [ 'namespace' => 'nexopos.delete.own-store.categories' ],
            [ 'name' => 'Delete Own Store Categories', 'description' => 'Step 6 verification.' ]
        );
        ns()->registerGatePermissions();

        if ( UnitGroup::query()->count() === 0 ) {
            UnitGroup::factory()->create();
        }
        if ( Unit::query()->count() === 0 ) {
            Unit::factory()->create( [
                'group_id' => UnitGroup::query()->first()->id,
                'base_unit' => true,
            ] );
        }
        if ( TaxGroup::query()->count() === 0 ) {
            TaxGroup::factory()->create();
        }

        $this->storeA = $this->ensureStore( 4 );
        $this->storeB = $this->ensureStore( 5 );
        $this->admin = $this->ensureAdmin();
        $this->storeAdmin = $this->createEmployee( [ $this->storeA ], Role::STOREADMIN );
        $this->createdUserIds[] = $this->storeAdmin->id;

        $storeAdminRole = Role::namespace( Role::STOREADMIN );
        $storeAdminRole->addPermissions( [
            'nexopos.import.products',
            'nexopos.delete.own-store.categories',
        ] );
        Cache::forget( 'ns-all-permissions-' . $this->storeAdmin->id );
        ns()->registerGatePermissions();

        $this->cleanImportedProducts();
        $this->cleanAutoCreatedCategories();
        $this->snapshotAndSeedCategories();

        $this->originalHideEmptyCategories = ns()->option->get( 'ns_pos_hide_empty_categories' );
        ns()->option->set( 'ns_pos_hide_empty_categories', 'no' );

        Storage::fake( 'public' );
        app()->singleton( StoreService::class );
        app( StoreService::class )->defineCurrentStore( null );
    }

    protected function tearDown(): void
    {
        $userIds = array_values( array_unique( $this->createdUserIds ) );
        if ( ! empty( $userIds ) ) {
            UserStoreRelation::query()->whereIn( 'user_id', $userIds )->delete();
            UserRoleRelation::query()->whereIn( 'user_id', $userIds )->delete();
            UserAttribute::query()->whereIn( 'user_id', $userIds )->delete();
            User::withoutGlobalScopes()->whereIn( 'id', $userIds )->delete();
        }

        $this->cleanImportedProducts();
        $this->restoreCategories();

        if ( $this->originalHideEmptyCategories !== null ) {
            ns()->option->set( 'ns_pos_hide_empty_categories', $this->originalHideEmptyCategories );
        }

        foreach ( $this->storeStatusSnapshots as $storeId => $status ) {
            Store::query()->where( 'id', $storeId )->update( [ 'status' => $status ] );
        }

        if ( ! empty( $this->createdStoreIds ) ) {
            StoreProduct::withoutGlobalScopes()->whereIn( 'store_id', $this->createdStoreIds )->delete();
            Store::query()->whereIn( 'id', $this->createdStoreIds )->delete();
        }

        NsMultiStoreServiceProvider::resetScopeBeforeUpdate();

        parent::tearDown();
    }

    public function test_store_admin_category_list_visibility(): void
    {
        $this->actingAsStoreAdmin();

        $this->get( '/dashboard/products/categories' )->assertOk();

        $response = $this->getJson( '/api/crud/ns.products-categories?search=6b1bdb384e4de' );
        $response->assertOk();

        $ids = collect( $response->json( 'data' ) )->pluck( 'id' )->all();

        $this->assertContains( 12, $ids );
        $this->assertContains( 14, $ids );
        $this->assertContains( 15, $ids );
        $this->assertNotContains( 13, $ids );
        $this->assertNotContains( 16, $ids );
    }

    public function test_store_admin_pos_category_tree_visibility(): void
    {
        $this->actingAsStoreAdmin();

        $this->get( '/dashboard/pos' )->assertOk();

        $response = $this->getJson( '/api/categories/pos' );
        $response->assertOk();

        $payload = $response->json( 'data' ) ?? $response->json();
        $ids = collect( $payload[ 'categories' ] ?? [] )->pluck( 'id' )->all();

        $this->assertContains( 12, $ids );
        $this->assertContains( 14, $ids );
        $this->assertNotContains( 13, $ids );
        $this->assertNotContains( 16, $ids );
    }

    public function test_store_admin_cannot_open_other_store_edit_page(): void
    {
        $this->actingAsStoreAdmin();

        $this->get( '/dashboard/products/categories/edit/13' )->assertStatus( 403 );
    }

    public function test_store_admin_cannot_put_other_store_category(): void
    {
        $this->actingAsStoreAdmin();

        $this->putJson( '/api/crud/ns.products-categories/13', [
            'name' => 'HACKED',
            'general' => [ 'displays_on_pos' => 1 ],
        ] )->assertStatus( 403 );

        $this->assertDatabaseHas( 'nexopos_products_categories', [
            'id' => 13,
            'name' => self::B_PRIVATE,
        ] );
    }

    public function test_store_admin_cannot_delete_other_store_category(): void
    {
        $this->actingAsStoreAdmin();

        $this->deleteJson( '/api/crud/ns.products-categories/13' )->assertStatus( 403 );

        $this->assertDatabaseHas( 'nexopos_products_categories', [ 'id' => 13 ] );
    }

    public function test_store_admin_can_put_own_category(): void
    {
        $this->actingAsStoreAdmin();

        $this->putJson( '/api/crud/ns.products-categories/12', [
            'name' => 'A店私有分类-已改',
            'general' => [ 'displays_on_pos' => 1 ],
        ] )->assertOk();

        $this->assertDatabaseHas( 'nexopos_products_categories', [
            'id' => 12,
            'name' => 'A店私有分类-已改',
        ] );
    }

    public function test_store_admin_can_delete_own_child_category(): void
    {
        $this->actingAsStoreAdmin();

        $this->deleteJson( '/api/crud/ns.products-categories/15' )->assertOk();

        $this->assertDatabaseMissing( 'nexopos_products_categories', [ 'id' => 15 ] );
    }

    public function test_super_admin_category_list_follows_current_store(): void
    {
        $this->actingAsSuperAdmin();
        app( StoreService::class )->defineCurrentStore( $this->storeA );

        $this->get( '/dashboard/products/categories' )->assertOk();

        $response = $this->getJson( '/api/crud/ns.products-categories?search=6b1bdb384e4de' );
        $response->assertOk();

        $ids = collect( $response->json( 'data' ) )->pluck( 'id' )->all();

        foreach ( [ 12, 14, 15 ] as $id ) {
            $this->assertContains( $id, $ids );
        }

        foreach ( [ 13, 16 ] as $id ) {
            $this->assertNotContains( $id, $ids );
        }
    }

    public function test_super_admin_can_put_other_store_category(): void
    {
        $this->actingAsSuperAdmin();

        $this->putJson( '/api/crud/ns.products-categories/13', [
            'name' => 'B店私有分类-超管已改',
            'general' => [ 'displays_on_pos' => 1 ],
        ] )->assertOk();

        $this->assertDatabaseHas( 'nexopos_products_categories', [
            'id' => 13,
            'name' => 'B店私有分类-超管已改',
        ] );
    }

    public function test_super_admin_can_delete_other_store_child_category(): void
    {
        $this->actingAsSuperAdmin();

        $this->deleteJson( '/api/crud/ns.products-categories/16' )->assertOk();

        $this->assertDatabaseMissing( 'nexopos_products_categories', [ 'id' => 16 ] );
    }

    public function test_import_resolves_own_private_category(): void
    {
        $this->actingAsStoreAdmin();

        $row = $this->importRow( 'Step6 Verify Import Own', self::A_PRIVATE );
        $payload = $this->submitImport( $row );

        $this->assertSame( 1, $payload[ 'data' ][ 'success' ] );
        $this->assertSame( 0, $payload[ 'data' ][ 'failed' ] );
        $this->assertSame(
            12,
            (int) Product::withoutGlobalScopes()->where( 'name', $row[ 'name' ] )->firstOrFail()->category_id
        );
    }

    public function test_import_resolves_public_category(): void
    {
        $this->actingAsStoreAdmin();

        $row = $this->importRow( 'Step6 Verify Import Public', self::PUBLIC_CATEGORY );
        $payload = $this->submitImport( $row );

        $this->assertSame( 1, $payload[ 'data' ][ 'success' ] );
        $this->assertSame( 0, $payload[ 'data' ][ 'failed' ] );
        $this->assertSame(
            14,
            (int) Product::withoutGlobalScopes()->where( 'name', $row[ 'name' ] )->firstOrFail()->category_id
        );
    }

    public function test_import_rejects_other_store_private_category(): void
    {
        $this->actingAsStoreAdmin();

        $row = $this->importRow( 'Step6 Verify Import Other', self::B_PRIVATE );
        $payload = $this->submitImport( $row, false );

        $this->assertSame( 0, $payload[ 'data' ][ 'success' ] );
        $this->assertSame( 1, $payload[ 'data' ][ 'failed' ] );
        $this->assertMatchesRegularExpression( '/分类.*不存在/u', $payload[ 'data' ][ 'errors' ][ 0 ][ 'reason' ] );
        $this->assertNull( Product::withoutGlobalScopes()->where( 'name', $row[ 'name' ] )->first() );
    }

    public function test_import_resolves_own_child_category_with_parent(): void
    {
        $this->actingAsStoreAdmin();

        $row = $this->importRow( 'Step6 Verify Import Child', self::A_CHILD, self::A_PRIVATE );
        $payload = $this->submitImport( $row );

        $this->assertSame( 1, $payload[ 'data' ][ 'success' ] );
        $this->assertSame( 0, $payload[ 'data' ][ 'failed' ] );
        $this->assertSame(
            15,
            (int) Product::withoutGlobalScopes()->where( 'name', $row[ 'name' ] )->firstOrFail()->category_id
        );
    }

    private function actingAsStoreAdmin(): void
    {
        $this->actingAs( $this->storeAdmin );
        app( StoreService::class )->defineCurrentStore( $this->storeA );
    }

    private function actingAsSuperAdmin(): void
    {
        $this->actingAs( $this->admin );
        app( StoreService::class )->defineCurrentStore( null );
    }

    private function ensureStore( int $id ): Store
    {
        $store = Store::query()->find( $id );

        if ( ! $store instanceof Store ) {
            $store = Store::factory()->create( [
                'id' => $id,
                'status' => Store::STATUS_ACTIVE,
            ] );
            $this->createdStoreIds[] = $id;

            return $store;
        }

        if ( $store->status !== Store::STATUS_ACTIVE ) {
            $this->storeStatusSnapshots[ $id ] = $store->status;
            $store->status = Store::STATUS_ACTIVE;
            $store->save();
        }

        return $store;
    }

    private function ensureAdmin(): User
    {
        $admin = User::whereHas( 'roles', fn ( $query ) => $query->where( 'namespace', Role::ADMIN ) )->first();

        if ( ! $admin instanceof User ) {
            $attributes = User::factory()->raw();
            unset( $attributes[ 'email_verified_at' ] );
            $attributes[ 'username' ] = 'step6-admin-' . uniqid();
            $admin = User::forceCreate( $attributes );

            $relation = new UserRoleRelation;
            $relation->user_id = $admin->id;
            $relation->role_id = Role::namespace( Role::ADMIN )->id;
            $relation->save();

            $this->createdUserIds[] = $admin->id;
        }

        UserAttribute::firstOrCreate( [ 'user_id' => $admin->id ] );

        return $admin->fresh();
    }

    private function snapshotAndSeedCategories(): void
    {
        $expected = [
            12 => [ 'name' => self::A_PRIVATE, 'store_id' => 4, 'parent_id' => null ],
            13 => [ 'name' => self::B_PRIVATE, 'store_id' => 5, 'parent_id' => null ],
            14 => [ 'name' => self::PUBLIC_CATEGORY, 'store_id' => null, 'parent_id' => null ],
            15 => [ 'name' => self::A_CHILD, 'store_id' => 4, 'parent_id' => 12 ],
            16 => [ 'name' => self::B_CHILD, 'store_id' => 5, 'parent_id' => 13 ],
        ];

        foreach ( $expected as $id => $attributes ) {
            $existing = ProductCategory::withoutGlobalScopes()->find( $id );
            $this->categorySnapshot[ $id ] = $existing instanceof ProductCategory
                ? $existing->getAttributes()
                : null;

            $values = array_merge( [
                'id' => $id,
                'author_id' => $this->admin->id,
                'description' => 'Step 6 verification',
                'displays_on_pos' => 1,
            ], $attributes );

            if ( $existing instanceof ProductCategory ) {
                $existing->forceFill( $values )->save();
            } else {
                ProductCategory::forceCreate( $values );
            }
        }
    }

    private function restoreCategories(): void
    {
        foreach ( $this->categorySnapshot as $id => $original ) {
            if ( $original === null ) {
                continue;
            }

            $current = ProductCategory::withoutGlobalScopes()->find( $id );

            if ( ! $current instanceof ProductCategory ) {
                ProductCategory::forceCreate( $original );
            } else {
                $current->forceFill( $original )->save();
            }
        }

        foreach ( array_reverse( $this->categorySnapshot, true ) as $id => $original ) {
            if ( $original !== null ) {
                continue;
            }

            $current = ProductCategory::withoutGlobalScopes()->find( $id );

            if ( $current instanceof ProductCategory ) {
                $current->delete();
            }
        }
    }

    private function importRow( string $productName, string $categoryName, ?string $parentName = null ): array
    {
        return [
            'name' => $productName,
            'category_id' => '',
            'category_name' => $categoryName,
            'parent_category_name' => $parentName ?? '',
            'unit_group' => (string) UnitGroup::query()->first()->id,
            'unit_id' => (string) Unit::query()->first()->id,
            'sale_price' => '12.50',
            'barcode_type' => 'code128',
            'barcode' => 'STEP6-BC-' . uniqid(),
            'sku' => 'STEP6-SKU-' . uniqid(),
            'quantity' => '7',
        ];
    }

    private function submitImport( array $row, bool $autoCreate = true ): array
    {
        $handle = fopen( 'php://temp', 'w+' );
        fputcsv( $handle, array_keys( $row ) );
        fputcsv( $handle, array_values( $row ) );
        rewind( $handle );
        $content = stream_get_contents( $handle );
        fclose( $handle );

        $temporaryPath = tempnam( sys_get_temp_dir(), 'step6' ) . '.csv';
        file_put_contents( $temporaryPath, $content );
        $file = new UploadedFile( $temporaryPath, 'step6.csv', 'text/csv', null, true );

        $upload = $this->withHeaders( [ 'Accept' => 'application/json' ] )
            ->post( '/api/products/import/upload', [ 'file' => $file ] );
        $upload->assertOk();

        $filePath = $upload->json( 'data.filePath' );
        $this->assertIsString( $filePath );

        $import = $this->postJson( '/api/products/import', [
            'filePath' => $filePath,
            'autoCreate' => $autoCreate,
        ] );
        $import->assertOk();

        return $import->json();
    }

    /**
     * 清理导入自动创建、但不属于固定种子 ID 12-16 的同名分类，
     * 避免静态测试库跨运行残留导致“拒绝他店私有分类”断言被污染。
     */
    private function cleanAutoCreatedCategories(): void
    {
        ProductCategory::withoutGlobalScopes()
            ->where( 'name', 'like', '%6b1bdb384e4de' )
            ->whereNotIn( 'id', [ 12, 13, 14, 15, 16 ] )
            ->delete();
    }

    private function cleanImportedProducts(): void
    {
        $ids = Product::withoutGlobalScopes()
            ->where( 'name', 'like', 'Step6 Verify Import %' )
            ->pluck( 'id' )
            ->all();

        if ( empty( $ids ) ) {
            return;
        }

        StoreProduct::withoutGlobalScopes()->whereIn( 'product_id', $ids )->delete();
        ProductUnitQuantity::withoutGlobalScopes()->whereIn( 'product_id', $ids )->delete();
        Product::withoutGlobalScopes()->whereIn( 'id', $ids )->delete();
    }
}
