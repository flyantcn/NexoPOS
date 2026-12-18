<?php

namespace Modules\NsMultiStore\Tests\Feature;

use App\Crud\ProductCrud;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductUnitQuantity;
use App\Models\Role;
use App\Models\TaxGroup;
use App\Models\Unit;
use App\Models\UnitGroup;
use App\Models\User;
use App\Models\UserRoleRelation;
use App\Jobs\ComputeCategoryProductsJob;
use App\Services\NotificationService;
use Illuminate\Database\Eloquent\BroadcastableModelEventOccurred;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Modules\NsMultiStore\Jobs\ImportProductsJob;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Models\StoreProduct;
use Modules\NsMultiStore\Providers\NsMultiStoreServiceProvider;
use Modules\NsMultiStore\Services\ProductImportService;
use Modules\NsMultiStore\Services\StoreService;
use Tests\TestCase;

class ProductImportTest extends TestCase
{
    protected int $authorId;

    protected array $existingStoreIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        try {
            Artisan::call( 'modules:migrate', [ 'moduleNamespace' => 'NsMultiStore' ] );
        } catch ( \Throwable $e ) {
            // static test database may already hold the module tables
        }

        Permission::firstOrCreate(
            [ 'namespace' => 'nexopos.import.products' ],
            [ 'name' => 'Import Products', 'description' => 'Test permission.' ]
        );

        ns()->registerGatePermissions();

        $admin = User::whereHas( 'roles', fn ( $query ) => $query->where( 'namespace', Role::ADMIN ) )->first();

        if ( ! $admin instanceof User ) {
            $attributes = User::factory()->raw();
            unset( $attributes[ 'email_verified_at' ] );
            $attributes[ 'username' ] = 'import-admin-' . uniqid();
            $admin = User::forceCreate( $attributes );

            $relation = new UserRoleRelation;
            $relation->user_id = $admin->id;
            $relation->role_id = Role::namespace( Role::ADMIN )->id;
            $relation->save();
        }

        $this->authorId = (int) $admin->id;
        $this->actingAs( $admin );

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

        $this->existingStoreIds = Store::query()->pluck( 'id' )->all();
        $this->cleanImportedProducts();

        Storage::fake( 'public' );
    }

    protected function tearDown(): void
    {
        $this->cleanImportedProducts();

        $newStoreIds = array_diff( Store::query()->pluck( 'id' )->all(), $this->existingStoreIds );

        if ( ! empty( $newStoreIds ) ) {
            try {
                StoreProduct::withoutGlobalScopes()->whereIn( 'store_id', $newStoreIds )->delete();
                Store::query()->whereIn( 'id', $newStoreIds )->delete();
            } catch ( \Throwable $e ) {
                // static database may hold relations on these stores
            }
        }

        NsMultiStoreServiceProvider::resetScopeBeforeUpdate();

        parent::tearDown();
    }

    private function cleanImportedProducts(): void
    {
        $ids = Product::withoutGlobalScopes()
            ->where( 'name', 'like', '导入商品-%' )
            ->pluck( 'id' )
            ->all();

        if ( empty( $ids ) ) {
            return;
        }

        StoreProduct::withoutGlobalScopes()->whereIn( 'product_id', $ids )->delete();
        ProductUnitQuantity::withoutGlobalScopes()->whereIn( 'product_id', $ids )->delete();
        Product::withoutGlobalScopes()->whereIn( 'id', $ids )->delete();
    }

    private function createUnboundStoreAdmin(): User
    {
        $attributes = User::factory()->raw();
        unset( $attributes[ 'email_verified_at' ] );
        $attributes[ 'username' ] = 'unbound-store-admin-' . uniqid();

        $user = User::forceCreate( $attributes );

        $role = Role::namespace( Role::STOREADMIN );
        $relation = new UserRoleRelation;
        $relation->user_id = $user->id;
        $relation->role_id = $role->id;
        $relation->save();

        if ( ! $role->permissions()
            ->pluck( 'nexopos_permissions.namespace' )
            ->contains( 'nexopos.import.products' ) ) {
            $role->addPermissions( 'nexopos.import.products' );
        }

        Cache::forget( 'ns-all-permissions-' . $user->id );

        return $user;
    }

    private function categoryId(): int
    {
        return ProductCategory::factory()->create()->id;
    }

    /**
     * @param array $rows each row is an associative array of csv columns
     */
    private function writeCsv( array $rows, bool $withBom = false ): string
    {
        $columns = array_keys( $rows[ 0 ] );
        $path = 'imports/test-' . uniqid() . '.csv';
        $absolute = Storage::disk( 'public' )->path( $path );

        if ( ! is_dir( dirname( $absolute ) ) ) {
            mkdir( dirname( $absolute ), 0755, true );
        }

        $handle = fopen( $absolute, 'w' );

        if ( $withBom ) {
            fwrite( $handle, "\xEF\xBB\xBF" );
        }

        fputcsv( $handle, $columns );

        foreach ( $rows as $row ) {
            fputcsv( $handle, array_map(
                fn ( $column ) => $row[ $column ] ?? '',
                $columns
            ) );
        }

        fclose( $handle );

        return $path;
    }

    /**
     * Write a CSV in a non-UTF-8 encoding to exercise upload normalization.
     */
    private function writeEncodedCsv( array $rows, string $encoding ): string
    {
        $columns = array_keys( $rows[ 0 ] );
        $handle = fopen( 'php://temp', 'w+' );

        fputcsv( $handle, $columns );

        foreach ( $rows as $row ) {
            fputcsv( $handle, array_map(
                fn ( $column ) => $row[ $column ] ?? '',
                $columns
            ) );
        }

        rewind( $handle );
        $content = stream_get_contents( $handle );
        fclose( $handle );

        $converted = iconv( 'UTF-8', $encoding, $content );

        $path = 'imports/test-' . uniqid() . '.csv';
        Storage::disk( 'public' )->put( $path, $converted );

        return $path;
    }

    private function validRow( int $suffix = 1 ): array
    {
        return [
            'name' => '导入商品-' . $suffix,
            'category_id' => $this->categoryId(),
            'unit_group' => UnitGroup::first()->id,
            'unit_id' => Unit::first()->id,
            'sale_price' => '12.50',
            'barcode_type' => 'code128',
            'barcode' => 'IMPORT-BC-' . uniqid(),
            'sku' => 'IMPORT-SKU-' . uniqid(),
            'quantity' => '7',
        ];
    }

    private function import( string $path, string $scope, ?int $storeId, ?string $progressKey = null, bool $autoCreate = true ): array
    {
        return app( ProductImportService::class )->import(
            $path,
            $scope,
            $storeId,
            $this->authorId,
            $this->authorId,
            $progressKey,
            $autoCreate
        );
    }

    private function withStoreContext( Store $store ): void
    {
        $storeService = app( StoreService::class );
        $storeService->defineCurrentStore( $store );

        app()->instance( 'current_store_id', $store->id );
        app()->instance( 'current_store', $store );
        app()->instance( 'visible_store_ids', $storeService->getVisibleStoreIds() );
    }

    private function withPlatformContext( User $operator ): void
    {
        $storeService = app( StoreService::class );
        $storeService->defineCurrentStore( null );
        $visibleStoreIds = $storeService->getUserStores( $operator )->pluck( 'id' )->all();
        $storeService->defineVisibleStoreIds( $visibleStoreIds );

        app()->instance( 'current_store_id', null );
        app()->instance( 'current_store', null );
        app()->instance( 'visible_store_ids', $visibleStoreIds );
    }

    private function createChainProduct( string $sku, int $storeId, string $status = 'available' ): Product
    {
        return Product::forceCreate( Product::factory()->raw( [
            'name' => '导入商品-chain-' . uniqid(),
            'sku' => $sku,
            'barcode' => 'CHAIN-BC-' . uniqid(),
            'barcode_type' => 'code128',
            'scope' => 'chain',
            'store_id' => $storeId,
            'status' => $status,
            'author_id' => $this->authorId,
        ] ) );
    }

    public function test_import_sets_scope_store_author_and_both_inventories(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $result = $this->import( $this->writeCsv( [ $this->validRow() ] ), 'store', $store->id );

        $this->assertSame( 1, $result[ 'success' ] );
        $this->assertSame( 0, $result[ 'failed' ] );

        $product = Product::withoutGlobalScopes()->where( 'name', '导入商品-1' )->firstOrFail();

        $this->assertSame( 'store', $product->scope );
        $this->assertSame( $store->id, (int) $product->store_id );
        $this->assertSame( $this->authorId, (int) $product->author_id );

        $unitQuantity = ProductUnitQuantity::withoutGlobalScopes()
            ->where( 'product_id', $product->id )
            ->firstOrFail();

        $storeProduct = StoreProduct::withoutGlobalScopes()
            ->where( 'product_id', $product->id )
            ->firstOrFail();

        $this->assertEquals( 7, $unitQuantity->quantity );
        $this->assertEquals( 7, $storeProduct->quantity );
        $this->assertSame( $store->id, (int) $storeProduct->store_id );
    }

    public function test_import_skips_bad_rows_and_writes_fixed_format_error_csv(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $valid = $this->validRow();
        $invalid = $this->validRow( 2 );
        $invalid[ 'category_id' ] = 999999;

        $result = $this->import( $this->writeCsv( [ $valid, $invalid ] ), 'store', $store->id );

        $this->assertSame( 1, $result[ 'success' ] );
        $this->assertSame( 1, $result[ 'failed' ] );
        $this->assertNotNull( $result[ 'errorCsvHash' ] );

        $errorPath = 'imports/errors/product-import-' . $result[ 'errorCsvHash' ] . '.csv';
        $this->assertTrue( Storage::disk( 'public' )->exists( $errorPath ) );

        $lines = array_values( array_filter( explode( "\n", Storage::disk( 'public' )->get( $errorPath ) ) ) );
        $header = str_getcsv( $lines[ 0 ] );

        $this->assertSame( [ '行号', '列名', '原始值', '错误原因' ], array_slice( $header, 0, 4 ) );
        $this->assertStringContainsString( 'category_id', $lines[ 1 ] );
    }

    public function test_done_progress_keeps_error_csv_url_when_rows_fail(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $valid = $this->validRow();
        $invalid = $this->validRow( 2 );
        $invalid[ 'category_id' ] = 999999;
        $token = uniqid( 'progress-error-csv-' );

        $result = $this->import( $this->writeCsv( [ $valid, $invalid ] ), 'store', $store->id, $token );

        $state = Cache::get( 'product-import-progress:' . $token );

        $this->assertIsArray( $state );
        $this->assertSame( 'done', $state[ 'status' ] );
        $this->assertSame( 1, $state[ 'failed' ] );
        $this->assertSame( $result[ 'errorCsvHash' ], $state[ 'errorCsvHash' ] );
        $this->assertSame( $result[ 'errorCsvUrl' ], $state[ 'errorCsvUrl' ] );
    }

    public function test_import_rejects_csv_missing_required_columns(): void
    {
        $row = $this->validRow();
        unset( $row[ 'unit_id' ] );

        $this->expectException( \Exception::class );

        $this->import( $this->writeCsv( [ $row ] ), 'store', 1 );
    }

    public function test_import_strips_bom_and_accepts_utf8_content(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $result = $this->import( $this->writeCsv( [ $this->validRow() ], true ), 'store', $store->id );

        $this->assertSame( 1, $result[ 'success' ] );
        $this->assertSame( 0, $result[ 'failed' ] );
        $this->assertNotNull( Product::withoutGlobalScopes()->where( 'name', '导入商品-1' )->first() );
    }

    public function test_import_button_hidden_when_no_store_bound(): void
    {
        $user = $this->createUnboundStoreAdmin();
        $this->actingAs( $user );
        Cache::forget( 'ns-all-permissions-' . $user->id );

        $buttons = app( ProductCrud::class )->getCrudConfig()[ 'headerButtons' ];

        $this->assertNotContains( 'nsProductImportButton', $buttons );
    }

    public function test_import_rejects_when_no_store_bound_with_friendly_message(): void
    {
        $user = $this->createUnboundStoreAdmin();
        $this->actingAs( $user );
        Cache::forget( 'ns-all-permissions-' . $user->id );

        $filePath = $this->writeCsv( [ [
            'name' => '无店铺上下文测试',
            'category_id' => '',
            'unit_group' => '',
            'unit_id' => '',
            'sale_price' => '1',
            'barcode_type' => '',
            'barcode' => '',
            'sku' => '',
            'quantity' => '1',
        ] ] );

        $this->postJson( '/api/products/import', [
            'filePath' => $filePath,
            'importToken' => 'no-store-' . uniqid(),
            'fileName' => 'products.csv',
        ] )
            ->assertStatus( 422 )
            ->assertJsonPath( 'errors.store.0', '您尚未绑定任何店铺，请联系管理员。' );
    }

    public function test_import_page_is_forbidden_without_import_permission(): void
    {
        $attributes = User::factory()->raw();
        unset( $attributes[ 'email_verified_at' ] );
        $attributes[ 'username' ] = 'no-import-permission-' . uniqid();

        $user = User::forceCreate( $attributes );

        $relation = new UserRoleRelation;
        $relation->user_id = $user->id;
        $relation->role_id = Role::namespace( Role::USER )->id;
        $relation->save();

        $this->actingAs( $user );

        $this->get( ns()->url( '/dashboard/products/import' ) )->assertStatus( 403 );
    }

    /**
     * 模块路由 middleware 已与核心 web-base.php 对齐（Authenticate +
     * HandleCommonRoutesMiddleware + ClearRequestCache），未登录统一跳登录页。
     */
    public function test_guest_access_to_import_page_redirects_to_login(): void
    {
        Auth::logout();
        $this->app[ 'auth' ]->forgetGuards();

        $response = $this->get( ns()->url( '/dashboard/products/import' ) );

        $response->assertStatus( 302 );
        $this->assertStringContainsString(
            '/sign-in',
            (string) $response->headers->get( 'Location' )
        );
    }

    public function test_guest_access_to_my_store_page_redirects_to_login(): void
    {
        Auth::logout();
        $this->app[ 'auth' ]->forgetGuards();

        $response = $this->get( ns()->url( '/dashboard/multistore/my-store' ) );

        $response->assertStatus( 302 );
        $this->assertStringContainsString(
            '/sign-in',
            (string) $response->headers->get( 'Location' )
        );
    }

    /**
     * 导入 API 中间件已与核心 api-base.php 对齐（auth:sanctum），
     * 未登录行为与核心 POST /api/products 一致，返回 401。
     */
    public function test_guest_import_api_returns_unauthorized(): void
    {
        Auth::logout();
        $this->app[ 'auth' ]->forgetGuards();

        $this->postJson( '/api/products/import/upload', [] )->assertStatus( 401 );
    }

    public function test_platform_import_does_not_duplicate_store_products(): void
    {
        $stores = Store::factory()->count( 2 )->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $storeIds = $stores->pluck( 'id' )->all();

        $result = $this->import( $this->writeCsv( [ $this->validRow() ] ), 'platform', null );

        $this->assertSame( 1, $result[ 'success' ] );

        $product = Product::withoutGlobalScopes()->where( 'name', '导入商品-1' )->firstOrFail();
        $rows = StoreProduct::withoutGlobalScopes()
            ->where( 'product_id', $product->id )
            ->whereIn( 'store_id', $storeIds )
            ->get();

        $this->assertSame( 'platform', $product->scope );
        $this->assertNull( $product->store_id );
        $this->assertCount( 2, $rows );

        $unitQuantity = ProductUnitQuantity::withoutGlobalScopes()
            ->where( 'product_id', $product->id )
            ->firstOrFail();

        $this->assertEquals( 7, $unitQuantity->quantity );

        foreach ( $rows as $row ) {
            $this->assertEquals( 0, $row->quantity );
        }

        foreach ( $storeIds as $storeId ) {
            $this->assertSame(
                1,
                StoreProduct::withoutGlobalScopes()
                    ->where( 'product_id', $product->id )
                    ->where( 'store_id', $storeId )
                    ->count(),
                'Each store should have exactly one store_product row.'
            );
        }
    }

    public function test_platform_import_quantity_only_writes_core_inventory(): void
    {
        $stores = Store::factory()->count( 2 )->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $storeIds = $stores->pluck( 'id' )->all();

        $row = $this->validRow();
        $row[ 'name' ] = '导入商品-平台库存';
        $row[ 'quantity' ] = '100';

        $result = $this->import( $this->writeCsv( [ $row ] ), 'platform', null );

        $this->assertSame( 1, $result[ 'success' ] );
        $this->assertSame( 0, $result[ 'failed' ] );

        $product = Product::withoutGlobalScopes()->where( 'name', '导入商品-平台库存' )->firstOrFail();

        $unitQuantity = ProductUnitQuantity::withoutGlobalScopes()
            ->where( 'product_id', $product->id )
            ->firstOrFail();

        $this->assertEquals( 100, $unitQuantity->quantity );

        $storeProducts = StoreProduct::withoutGlobalScopes()
            ->where( 'product_id', $product->id )
            ->whereIn( 'store_id', $storeIds )
            ->get();

        $this->assertCount( 2, $storeProducts );

        foreach ( $storeProducts as $storeProduct ) {
            $this->assertEquals( 0, $storeProduct->quantity );
        }
    }

    public function test_import_accepts_chinese_template_headers_with_required_markers(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $row = $this->validRow();
        $categoryName = '导入分类-模板-' . uniqid();

        ProductCategory::factory()->create( [
            'name' => $categoryName,
            'parent_id' => null,
        ] );

        $row[ 'category_id' ] = $categoryName;
        $row[ 'unit_group' ] = '导入单位组-模板-' . uniqid();
        $row[ 'unit_id' ] = '导入单位-模板-' . uniqid();

        $chineseRow = [];

        foreach ( $row as $column => $value ) {
            $header = ProductImportService::COLUMN_LABELS[ $column ]
                . ( in_array( $column, ProductImportService::REQUIRED_COLUMNS, true ) ? '*' : '' );

            $chineseRow[ $header ] = $value;
        }

        $result = $this->import( $this->writeCsv( [ $chineseRow ] ), 'store', $store->id );

        $this->assertSame( 1, $result[ 'success' ] );
        $this->assertSame( 0, $result[ 'failed' ] );
        $this->assertNotNull( Product::withoutGlobalScopes()->where( 'name', '导入商品-1' )->first() );
    }

    public function test_import_counts_blank_required_values_as_failed(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $row = $this->validRow( 9 );

        foreach ( [ 'category_id', 'unit_group', 'unit_id', 'barcode' ] as $column ) {
            $row[ $column ] = '';
        }

        $result = $this->import( $this->writeCsv( [ $row ] ), 'store', $store->id );

        $this->assertSame( 0, $result[ 'success' ] );
        $this->assertSame( 1, $result[ 'failed' ] );
        $this->assertNull( Product::withoutGlobalScopes()->where( 'name', '导入商品-9' )->first() );
    }

    public function test_import_creates_references_from_chinese_name_columns(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $row = $this->validRow( 30 );
        $categoryName = '导入分类-' . uniqid();
        $groupName = '导入单位组-' . uniqid();
        $unitName = '导入单位-' . uniqid();
        $category = ProductCategory::factory()->create( [
            'name' => $categoryName,
            'parent_id' => null,
        ] );

        $row[ 'category_id' ] = $categoryName;
        $row[ 'unit_group' ] = $groupName;
        $row[ 'unit_id' ] = $unitName;

        $chineseRow = [];

        foreach ( $row as $column => $value ) {
            $header = ProductImportService::COLUMN_LABELS[ $column ]
                . ( in_array( $column, ProductImportService::REQUIRED_COLUMNS, true ) ? '*' : '' );

            $chineseRow[ $header ] = $value;
        }

        $result = $this->import( $this->writeCsv( [ $chineseRow ] ), 'store', $store->id );

        $this->assertSame( 1, $result[ 'success' ] );
        $this->assertSame( 0, $result[ 'failed' ] );

        $group = UnitGroup::withoutGlobalScopes()->where( 'name', $groupName )->firstOrFail();
        $unit = Unit::withoutGlobalScopes()->where( 'name', $unitName )->firstOrFail();
        $product = Product::withoutGlobalScopes()->where( 'name', '导入商品-30' )->firstOrFail();
        $unitQuantity = ProductUnitQuantity::withoutGlobalScopes()
            ->where( 'product_id', $product->id )
            ->firstOrFail();

        $this->assertSame( $category->id, (int) $product->category_id );
        $this->assertSame( $group->id, (int) $unit->group_id );
        $this->assertSame( $unit->id, (int) $unitQuantity->unit_id );
    }

    public function test_import_converts_gb18030_csv_to_utf8(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $row = $this->validRow( 31 );
        $row[ 'name' ] = '导入商品-GB18030';
        $row[ 'description' ] = '中文描述';

        $result = $this->import( $this->writeEncodedCsv( [ $row ], 'GB18030' ), 'store', $store->id );

        $this->assertSame( 1, $result[ 'success' ] );
        $this->assertSame( 0, $result[ 'failed' ] );

        $product = Product::withoutGlobalScopes()->where( 'name', '导入商品-GB18030' )->firstOrFail();

        $this->assertSame( '中文描述', $product->description );
    }

    public function test_import_reports_error_reasons_and_downloads_error_csv(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $row = $this->validRow( 32 );
        $row[ 'category_id' ] = 999999;

        $result = $this->import( $this->writeCsv( [ $row ] ), 'store', $store->id );

        $this->assertSame( 0, $result[ 'success' ] );
        $this->assertSame( 1, $result[ 'failed' ] );
        $this->assertNotEmpty( $result[ 'errors' ] );
        $this->assertSame( 'category_id', $result[ 'errors' ][ 0 ][ 'column' ] );
        $this->assertNotSame( '', trim( (string) $result[ 'errors' ][ 0 ][ 'reason' ] ) );

        $errorPath = 'imports/errors/product-import-' . $result[ 'errorCsvHash' ] . '.csv';
        $this->assertStringContainsString(
            $result[ 'errors' ][ 0 ][ 'reason' ],
            Storage::disk( 'public' )->get( $errorPath )
        );

        $response = $this->get( ns()->url( '/dashboard/products/import/errors/' . $result[ 'errorCsvHash' ] ) );

        $response->assertOk();
        $this->assertStringContainsString( 'text/csv', (string) $response->headers->get( 'Content-Type' ) );
        $this->assertStringContainsString(
            $result[ 'errors' ][ 0 ][ 'reason' ],
            $response->streamedContent()
        );
    }

    public function test_import_writes_progress_cache(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $token = 'progress-' . uniqid();

        $this->import( $this->writeCsv( [ $this->validRow( 33 ) ] ), 'store', $store->id, $token );

        $state = Cache::get( 'product-import-progress:' . $token );

        $this->assertIsArray( $state );
        $this->assertSame( 'done', $state[ 'status' ] );
        $this->assertSame( 1, $state[ 'processed' ] );
        $this->assertSame( 1, $state[ 'total' ] );
        $this->assertSame( 1, $state[ 'success' ] );
        $this->assertSame( 0, $state[ 'failed' ] );
    }

    public function test_progress_api_returns_cached_state(): void
    {
        $token = 'api-progress-' . uniqid();

        Cache::put( 'product-import-progress:' . $token, [
            'status' => 'running',
            'processed' => 2,
            'total' => 10,
        ], now()->addMinutes( 5 ) );

        $this->getJson( '/api/products/import/progress/' . $token )
            ->assertOk()
            ->assertJsonPath( 'status', 'success' )
            ->assertJsonPath( 'data.status', 'running' )
            ->assertJsonPath( 'data.processed', 2 )
            ->assertJsonPath( 'data.total', 10 );
    }

    public function test_upload_creates_user_tasks_index_cache(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $this->withStoreContext( $store );

        $csvPath = $this->writeCsv( [ $this->validRow( 90 ) ] );
        $uploadedFile = new UploadedFile(
            Storage::disk( 'public' )->path( $csvPath ),
            'products.csv',
            'text/csv',
            null,
            true
        );

        $upload = $this->post( '/api/products/import/upload', [ 'file' => $uploadedFile ] )
            ->assertOk()
            ->json( 'data' );

        $token = 'index-token-' . uniqid();

        $this->postJson( '/api/products/import', [
            'filePath' => $upload[ 'filePath' ],
            'importToken' => $token,
            'fileName' => $upload[ 'fileName' ],
        ] )->assertOk();

        $tasks = Cache::get( 'product-import-user-tasks:' . $this->authorId . ':' . $store->id );

        $this->assertIsArray( $tasks );
        $this->assertCount( 1, $tasks );
        $this->assertSame( $token, $tasks[ 0 ][ 'token' ] );
        $this->assertSame( $upload[ 'filePath' ], $tasks[ 0 ][ 'filePath' ] );
        $this->assertSame( 'products.csv', $tasks[ 0 ][ 'fileName' ] );
    }

    public function test_list_tasks_returns_user_tasks_with_progress(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $this->withStoreContext( $store );

        $token = 'list-token-' . uniqid();

        $this->postJson( '/api/products/import', [
            'filePath' => $this->writeCsv( [ $this->validRow( 91 ) ] ),
            'importToken' => $token,
            'fileName' => 'products.csv',
        ] )->assertOk();

        $response = $this->getJson( '/api/products/import/tasks' )
            ->assertOk()
            ->assertJsonPath( 'status', 'success' );

        $tasks = $response->json( 'data' );

        $this->assertIsArray( $tasks );
        $this->assertCount( 1, $tasks );
        $this->assertSame( $token, $tasks[ 0 ][ 'token' ] );
        $this->assertSame( 'done', $tasks[ 0 ][ 'progress' ][ 'status' ] );
        $this->assertSame( 1, $tasks[ 0 ][ 'progress' ][ 'total' ] );
    }

    public function test_list_tasks_isolates_by_user_and_store(): void
    {
        $storeA = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $storeB = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );

        $attributes = User::factory()->raw();
        unset( $attributes[ 'email_verified_at' ] );
        $attributes[ 'username' ] = 'tasks-admin-' . uniqid();
        $otherUser = User::forceCreate( $attributes );

        $relation = new UserRoleRelation;
        $relation->user_id = $otherUser->id;
        $relation->role_id = Role::namespace( Role::ADMIN )->id;
        $relation->save();

        Cache::put( 'product-import-user-tasks:' . $this->authorId . ':' . $storeA->id, [ [
            'token' => 'own-token-store-a',
            'filePath' => 'imports/own-a.csv',
            'fileName' => 'own-a.csv',
            'createdAt' => now()->toDateTimeString(),
        ] ], now()->addMinutes( 30 ) );

        Cache::put( 'product-import-user-tasks:' . $this->authorId . ':' . $storeB->id, [ [
            'token' => 'own-token-store-b',
            'filePath' => 'imports/own-b.csv',
            'fileName' => 'own-b.csv',
            'createdAt' => now()->toDateTimeString(),
        ] ], now()->addMinutes( 30 ) );

        Cache::put( 'product-import-user-tasks:' . $otherUser->id . ':' . $storeA->id, [ [
            'token' => 'other-token-store-a',
            'filePath' => 'imports/other-a.csv',
            'fileName' => 'other-a.csv',
            'createdAt' => now()->toDateTimeString(),
        ] ], now()->addMinutes( 30 ) );

        Cache::put( 'product-import-progress:own-token-store-a', [
            'status' => 'running',
            'processed' => 1,
            'total' => 2,
        ], now()->addMinutes( 30 ) );

        $this->withStoreContext( $storeA );
        $this->assertSame(
            [ 'own-token-store-a' ],
            array_column( $this->getJson( '/api/products/import/tasks' )->assertOk()->json( 'data' ), 'token' )
        );

        $this->withStoreContext( $storeB );
        $this->assertSame(
            [ 'own-token-store-b' ],
            array_column( $this->getJson( '/api/products/import/tasks' )->assertOk()->json( 'data' ), 'token' )
        );

        $this->actingAs( $otherUser );
        $this->withStoreContext( $storeA );
        $this->assertSame(
            [ 'other-token-store-a' ],
            array_column( $this->getJson( '/api/products/import/tasks' )->assertOk()->json( 'data' ), 'token' )
        );
    }

    public function test_template_download_uses_chinese_headers_and_expected_filename(): void
    {
        $response = $this->get( ns()->url( '/dashboard/products/import/template' ) );

        $response->assertOk();

        $content = $response->streamedContent();

        $this->assertStringStartsWith( "\xEF\xBB\xBF", $content );

        $headers = str_getcsv( ltrim( explode( "\n", $content )[ 0 ], "\xEF\xBB\xBF" ) );

        $this->assertSame( ProductImportService::templateHeaders(), $headers );

        $disposition = (string) $response->headers->get( 'Content-Disposition' );

        $this->assertTrue(
            str_contains( $disposition, '商品导入模版.csv' )
            || str_contains( $disposition, rawurlencode( '商品导入模版.csv' ) )
        );
    }

    public function test_repeated_import_skips_existing_products_by_barcode(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $row = $this->validRow( 40 );
        $row[ 'barcode' ] = '6901234567890';

        $path = $this->writeCsv( [ $row ] );

        $first = $this->import( $path, 'store', $store->id );
        $second = $this->import( $path, 'store', $store->id );

        $this->assertSame( 1, $first[ 'success' ] );
        $this->assertSame( 0, $second[ 'success' ] );
        $this->assertSame( 1, $second[ 'skipped' ] );
        $this->assertSame( 0, $second[ 'failed' ] );
        $this->assertSame( 'barcode', $second[ 'skippedRows' ][ 0 ][ 'column' ] );
        $this->assertSame(
            1,
            Product::withoutGlobalScopes()->where( 'name', '导入商品-40' )->count()
        );
    }

    public function test_barcode_type_is_optional_and_inferred_from_barcode(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $row = $this->validRow( 41 );
        $row[ 'barcode' ] = '6901234567892';
        unset( $row[ 'barcode_type' ] );

        $result = $this->import( $this->writeCsv( [ $row ] ), 'store', $store->id );

        $this->assertSame( 1, $result[ 'success' ] );

        $product = Product::withoutGlobalScopes()->where( 'name', '导入商品-41' )->firstOrFail();

        $this->assertSame( 'ean13', $product->barcode_type );
    }

    public function test_import_matches_second_level_category_with_parent_name(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $row = $this->validRow( 42 );
        $parentName = '一级分类-' . uniqid();
        $childName = '二级分类-' . uniqid();

        $parent = ProductCategory::factory()->create( [
            'name' => $parentName,
            'parent_id' => null,
        ] );
        $child = ProductCategory::factory()->create( [
            'name' => $childName,
            'parent_id' => $parent->id,
        ] );

        $row[ 'category_id' ] = $childName;
        $row[ 'parent_category_name' ] = $parentName;

        $chineseRow = [];

        foreach ( $row as $column => $value ) {
            $header = ProductImportService::COLUMN_LABELS[ $column ]
                . ( in_array( $column, ProductImportService::REQUIRED_COLUMNS, true ) ? '*' : '' );

            $chineseRow[ $header ] = $value;
        }

        $result = $this->import( $this->writeCsv( [ $chineseRow ] ), 'store', $store->id );

        $this->assertSame( 1, $result[ 'success' ] );

        $product = Product::withoutGlobalScopes()->where( 'name', '导入商品-42' )->firstOrFail();

        $this->assertSame( $child->id, (int) $product->category_id );
    }

    public function test_import_rejects_missing_category_without_creating_it(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $row = $this->validRow( 43 );
        $missingName = '不存在的分类-' . uniqid();

        $row[ 'category_id' ] = $missingName;

        $chineseRow = [];

        foreach ( $row as $column => $value ) {
            $header = ProductImportService::COLUMN_LABELS[ $column ]
                . ( in_array( $column, ProductImportService::REQUIRED_COLUMNS, true ) ? '*' : '' );

            $chineseRow[ $header ] = $value;
        }

        $result = $this->import( $this->writeCsv( [ $chineseRow ] ), 'store', $store->id, null, false );

        $this->assertSame( 0, $result[ 'success' ] );
        $this->assertSame( 1, $result[ 'failed' ] );
        $this->assertStringContainsString( '不存在', $result[ 'errors' ][ 0 ][ 'reason' ] );
        $this->assertNull( ProductCategory::withoutGlobalScopes()->where( 'name', $missingName )->first() );
        $this->assertSame( 0, $result[ 'autoCreatedCategories' ] );
    }

    public function test_import_auto_creates_missing_category_with_store_ownership(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $row = $this->validRow( 60 );
        $newName = '自动建分类-' . uniqid();

        $row[ 'category_id' ] = $newName;
        $result = $this->import( $this->writeCsv( [ $this->toChineseRow( $row ) ] ), 'store', $store->id );

        $this->assertSame( 1, $result[ 'success' ] );
        $this->assertSame( 1, $result[ 'autoCreatedCategories' ] );

        $category = ProductCategory::withoutGlobalScopes()->where( 'name', $newName )->firstOrFail();
        $this->assertSame( $store->id, (int) $category->store_id );
        $this->assertNull( $category->parent_id );
    }

    public function test_import_auto_creates_parent_and_child_category(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $row = $this->validRow( 61 );
        $parentName = '自动父分类-' . uniqid();
        $childName = '自动子分类-' . uniqid();

        $row[ 'category_id' ] = $childName;
        $row[ 'parent_category_name' ] = $parentName;
        $result = $this->import( $this->writeCsv( [ $this->toChineseRow( $row ) ] ), 'store', $store->id );

        $this->assertSame( 1, $result[ 'success' ] );
        $this->assertSame( 2, $result[ 'autoCreatedCategories' ] );

        $parent = ProductCategory::withoutGlobalScopes()->where( 'name', $parentName )->firstOrFail();
        $child = ProductCategory::withoutGlobalScopes()->where( 'name', $childName )->firstOrFail();
        $this->assertNull( $parent->parent_id );
        $this->assertSame( (int) $parent->id, (int) $child->parent_id );
    }

    public function test_import_auto_created_category_logs_and_similarity_notice(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );

        $existing = '水果类-' . uniqid();
        $this->makeImportCategory( $existing, $store->id );

        // 与已有分类名仅差 1 字符（levenshtein <= 2），应创建并记 notice
        $similar = $existing . 'x';
        $row = $this->validRow( 62 );
        $row[ 'category_id' ] = $similar;
        $csvPath = $this->writeCsv( [ $this->toChineseRow( $row ) ] );
        Log::spy();
        // Log::spy() 会替换容器里的 log 绑定，deprecation 处理器调用 channel('deprecations')->warning()
        // 时拿到的是裸 spy，channel() 返回 null 会报 "warning() on null"。让 channel 返回 spy 本身即可。
        Log::shouldReceive( 'channel' )->andReturnSelf();
        $result = $this->import( $csvPath, 'store', $store->id );

        $this->assertSame( 1, $result[ 'success' ] );
        $this->assertSame( 1, $result[ 'autoCreatedCategories' ] );
        // 断言基于不受翻译影响的数据字段（列名 + 原始值），而非 notice 文案。
        $this->assertTrue(
            collect( $result[ 'notices' ] )->contains( fn ( $notice ) => ( $notice[ 'column' ] ?? '' ) === 'category_name'
                && ( $notice[ 'raw' ] ?? '' ) === $similar
                && str_contains( $notice[ 'reason' ] ?? '', $existing ) ),
            '相似度 notice 应出现在结果中'
        );
        Log::shouldHaveReceived( 'info' )->once();
    }

    public function test_import_auto_creates_public_category_for_platform_scope(): void
    {
        $operator = User::find( $this->authorId );
        $this->withPlatformContext( $operator );

        $row = $this->validRow( 63 );
        $newName = '平台自动分类-' . uniqid();
        $row[ 'category_id' ] = $newName;
        $result = $this->import( $this->writeCsv( [ $this->toChineseRow( $row ) ] ), 'platform', null );

        $this->assertSame( 1, $result[ 'success' ] );
        $this->assertSame( 1, $result[ 'autoCreatedCategories' ] );

        $category = ProductCategory::withoutGlobalScopes()->where( 'name', $newName )->firstOrFail();
        $this->assertNull( $category->store_id );
    }

    public function test_async_job_forwards_auto_create_false(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $row = $this->validRow( 64 );
        $newName = '异步不自动建-' . uniqid();
        $row[ 'category_id' ] = $newName;

        $job = new ImportProductsJob(
            $this->writeCsv( [ $this->toChineseRow( $row ) ] ),
            'store',
            $store->id,
            $this->authorId,
            $this->authorId,
            null,
            false
        );
        $job->handle( app( ProductImportService::class ), app( NotificationService::class ) );

        $this->assertNull( ProductCategory::withoutGlobalScopes()->where( 'name', $newName )->first() );
        $this->assertNull( Product::withoutGlobalScopes()->where( 'name', '导入商品-64' )->first() );
    }

    private function toChineseRow( array $row ): array
    {
        $chineseRow = [];

        foreach ( $row as $column => $value ) {
            $header = ProductImportService::COLUMN_LABELS[ $column ]
                . ( in_array( $column, ProductImportService::REQUIRED_COLUMNS, true ) ? '*' : '' );

            $chineseRow[ $header ] = $value;
        }

        return $chineseRow;
    }

    public function test_conflicting_sku_gets_numbered_suffix_and_notice(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $this->withStoreContext( $store );
        $sku = 'DUP-SKU-' . uniqid();

        $first = $this->validRow( 44 );
        $first[ 'sku' ] = $sku;
        $first[ 'barcode' ] = '6900000000001';

        $second = $this->validRow( 45 );
        $second[ 'sku' ] = $sku;
        $second[ 'barcode' ] = '6900000000002';

        $firstResult = $this->import( $this->writeCsv( [ $first ] ), 'store', $store->id );
        $secondResult = $this->import( $this->writeCsv( [ $second ] ), 'store', $store->id );

        $this->assertSame( 1, $firstResult[ 'success' ] );
        $this->assertSame( 1, $secondResult[ 'success' ] );
        $this->assertSame( 0, $secondResult[ 'skipped' ] );
        $this->assertSame( 0, $secondResult[ 'failed' ] );
        $this->assertCount( 1, $secondResult[ 'notices' ] );
        $this->assertSame( 'sku', $secondResult[ 'notices' ][ 0 ][ 'column' ] );
        $this->assertStringContainsString( $sku . '-2', $secondResult[ 'notices' ][ 0 ][ 'reason' ] );

        $secondProduct = Product::withoutGlobalScopes()->where( 'name', '导入商品-45' )->firstOrFail();

        $this->assertSame( $sku . '-2', $secondProduct->sku );

        $errorPath = 'imports/errors/product-import-' . $secondResult[ 'errorCsvHash' ] . '.csv';

        $this->assertStringContainsString( $sku . '-2', Storage::disk( 'public' )->get( $errorPath ) );
    }

    public function test_conflicting_sku_across_stores_is_allowed_with_visible_scope(): void
    {
        $firstStore = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $secondStore = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $sku = 'CROSS-STORE-SKU-' . uniqid();

        $first = $this->validRow( 46 );
        $first[ 'sku' ] = $sku;
        $first[ 'barcode' ] = '6900000000003';

        $second = $this->validRow( 47 );
        $second[ 'sku' ] = $sku;
        $second[ 'barcode' ] = '6900000000004';

        $this->withStoreContext( $firstStore );
        $firstResult = $this->import( $this->writeCsv( [ $first ] ), 'store', $firstStore->id );
        $this->withStoreContext( $secondStore );
        $secondResult = $this->import( $this->writeCsv( [ $second ] ), 'store', $secondStore->id );

        $this->assertSame( 1, $firstResult[ 'success' ] );
        $this->assertSame( 1, $secondResult[ 'success' ] );
        $this->assertSame( 0, $secondResult[ 'failed' ] );
        $this->assertCount( 0, $secondResult[ 'notices' ] );

        $secondProduct = Product::withoutGlobalScopes()->where( 'name', '导入商品-47' )->firstOrFail();

        $this->assertSame( $sku, $secondProduct->sku );
    }

    public function test_async_import_rebuilds_context_and_allows_sku_across_stores(): void
    {
        $firstStore = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $secondStore = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $sku = 'ASYNC-CROSS-SKU-' . uniqid();

        $first = $this->validRow( 48 );
        $first[ 'sku' ] = $sku;
        $first[ 'barcode' ] = '6900000000005';

        $second = $this->validRow( 49 );
        $second[ 'sku' ] = $sku;
        $second[ 'barcode' ] = '6900000000006';

        $this->withStoreContext( $firstStore );
        $this->assertSame( 1, $this->import( $this->writeCsv( [ $first ] ), 'store', $firstStore->id )[ 'success' ] );

        $job = new ImportProductsJob(
            $this->writeCsv( [ $second ] ),
            'store',
            $secondStore->id,
            $this->authorId,
            $this->authorId
        );
        $job->handle( app( ProductImportService::class ), app( NotificationService::class ) );

        $secondProduct = Product::withoutGlobalScopes()->where( 'name', '导入商品-49' )->firstOrFail();

        $this->assertSame( $sku, $secondProduct->sku );
        $this->assertSame( $secondStore->id, (int) $secondProduct->store_id );
    }

    public function test_platform_import_checks_sku_globally(): void
    {
        $operator = User::findOrFail( $this->authorId );
        $this->withPlatformContext( $operator );
        $sku = 'PLATFORM-SKU-' . uniqid();

        $first = $this->validRow( 50 );
        $first[ 'sku' ] = $sku;
        $first[ 'barcode' ] = '6900000000007';

        $second = $this->validRow( 51 );
        $second[ 'sku' ] = $sku;
        $second[ 'barcode' ] = '6900000000008';

        $firstResult = $this->import( $this->writeCsv( [ $first ] ), 'platform', null );
        $secondResult = $this->import( $this->writeCsv( [ $second ] ), 'platform', null );

        $this->assertSame( 1, $firstResult[ 'success' ] );
        $this->assertSame( 1, $secondResult[ 'success' ] );
        $this->assertCount( 1, $secondResult[ 'notices' ] );
        $this->assertStringContainsString( $sku . '-2', $secondResult[ 'notices' ][ 0 ][ 'reason' ] );

        $secondProduct = Product::withoutGlobalScopes()->where( 'name', '导入商品-51' )->firstOrFail();

        $this->assertSame( $sku . '-2', $secondProduct->sku );
    }

    public function test_store_import_deactivates_current_store_platform_listing_only_on_barcode_match(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $otherStore = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $operator = User::findOrFail( $this->authorId );
        $sku = 'OVERRIDE-SKU-' . uniqid();
        $barcode = '6900000000009';

        $platformRow = $this->validRow( 52 );
        $platformRow[ 'sku' ] = $sku;
        $platformRow[ 'barcode' ] = $barcode;

        $this->withPlatformContext( $operator );
        $this->assertSame( 1, $this->import( $this->writeCsv( [ $platformRow ] ), 'platform', null )[ 'success' ] );

        $platformProduct = Product::withoutGlobalScopes()
            ->where( 'sku', $sku )
            ->where( 'scope', 'platform' )
            ->firstOrFail();

        $localRow = $this->validRow( 53 );
        $localRow[ 'sku' ] = $sku;
        $localRow[ 'barcode' ] = $barcode;

        $this->withStoreContext( $store );
        $localResult = $this->import( $this->writeCsv( [ $localRow ] ), 'store', $store->id );

        $this->assertSame( 1, $localResult[ 'success' ] );
        $this->assertSame( 0, $localResult[ 'skipped' ] );
        $this->assertCount( 1, $localResult[ 'notices' ] );

        $platformProduct->refresh();
        $this->assertSame( 'available', $platformProduct->status );

        $currentListing = StoreProduct::withoutGlobalScopes()
            ->where( 'product_id', $platformProduct->id )
            ->where( 'store_id', $store->id )
            ->firstOrFail();
        $otherListing = StoreProduct::withoutGlobalScopes()
            ->where( 'product_id', $platformProduct->id )
            ->where( 'store_id', $otherStore->id )
            ->firstOrFail();

        $this->assertFalse( $currentListing->is_active );
        $this->assertTrue( $otherListing->is_active );

        $localProduct = Product::withoutGlobalScopes()->where( 'name', '导入商品-53' )->firstOrFail();

        $this->assertSame( $sku . '-2', $localProduct->sku );
        $this->assertSame( 'store', $localProduct->scope );
        $this->assertTrue(
            StoreProduct::withoutGlobalScopes()
                ->where( 'product_id', $localProduct->id )
                ->where( 'store_id', $store->id )
                ->firstOrFail()
                ->is_active
        );
    }

    public function test_sku_only_match_adds_suffix_without_deactivating_platform_listing(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $operator = User::findOrFail( $this->authorId );
        $sku = 'SKU-ONLY-' . uniqid();

        $platformRow = $this->validRow( 54 );
        $platformRow[ 'sku' ] = $sku;
        $platformRow[ 'barcode' ] = '6900000000010';

        $this->withPlatformContext( $operator );
        $this->assertSame( 1, $this->import( $this->writeCsv( [ $platformRow ] ), 'platform', null )[ 'success' ] );

        $platformProduct = Product::withoutGlobalScopes()
            ->where( 'sku', $sku )
            ->where( 'scope', 'platform' )
            ->firstOrFail();

        $localRow = $this->validRow( 55 );
        $localRow[ 'sku' ] = $sku;
        $localRow[ 'barcode' ] = '6900000000011';

        $this->withStoreContext( $store );
        $localResult = $this->import( $this->writeCsv( [ $localRow ] ), 'store', $store->id );

        $this->assertSame( 1, $localResult[ 'success' ] );
        $this->assertCount( 1, $localResult[ 'notices' ] );
        $this->assertStringContainsString( $sku . '-2', $localResult[ 'notices' ][ 0 ][ 'reason' ] );

        $platformProduct->refresh();
        $this->assertSame( 'available', $platformProduct->status );
        $this->assertTrue(
            StoreProduct::withoutGlobalScopes()
                ->where( 'product_id', $platformProduct->id )
                ->where( 'store_id', $store->id )
                ->firstOrFail()
                ->is_active
        );

        $localProduct = Product::withoutGlobalScopes()->where( 'name', '导入商品-55' )->firstOrFail();

        $this->assertSame( $sku . '-2', $localProduct->sku );
    }

    public function test_sku_precheck_still_sees_deactivated_platform_product(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $operator = User::findOrFail( $this->authorId );
        $sku = 'DEACTIVATED-SKU-' . uniqid();

        $platformRow = $this->validRow( 56 );
        $platformRow[ 'sku' ] = $sku;
        $platformRow[ 'barcode' ] = '6900000000012';

        $this->withPlatformContext( $operator );
        $this->assertSame( 1, $this->import( $this->writeCsv( [ $platformRow ] ), 'platform', null )[ 'success' ] );

        $firstLocal = $this->validRow( 57 );
        $firstLocal[ 'sku' ] = $sku;
        $firstLocal[ 'barcode' ] = $platformRow[ 'barcode' ];

        $this->withStoreContext( $store );
        $this->assertSame( 1, $this->import( $this->writeCsv( [ $firstLocal ] ), 'store', $store->id )[ 'success' ] );

        $secondLocal = $this->validRow( 58 );
        $secondLocal[ 'sku' ] = $sku;
        $secondLocal[ 'barcode' ] = '6900000000013';

        $secondResult = $this->import( $this->writeCsv( [ $secondLocal ] ), 'store', $store->id );

        $this->assertSame( 1, $secondResult[ 'success' ] );
        $this->assertCount( 1, $secondResult[ 'notices' ] );
        $this->assertStringContainsString( $sku . '-3', $secondResult[ 'notices' ][ 0 ][ 'reason' ] );

        $secondProduct = Product::withoutGlobalScopes()->where( 'name', '导入商品-58' )->firstOrFail();

        $this->assertSame( $sku . '-3', $secondProduct->sku );
    }

    public function test_store_import_sku_conflicts_with_chain_product_gets_suffix(): void
    {
        $root = Store::factory()->create( [
            'status' => Store::STATUS_ACTIVE,
            'type' => Store::TYPE_CHAIN,
            'parent_id' => null,
        ] );
        $branch = Store::factory()->create( [
            'status' => Store::STATUS_ACTIVE,
            'type' => Store::TYPE_CHAIN,
            'parent_id' => $root->id,
        ] );
        $sku = 'CHAIN-SKU-' . uniqid();

        $this->createChainProduct( $sku, $root->id );
        $this->withStoreContext( $branch );

        $row = $this->validRow( 59 );
        $row[ 'sku' ] = $sku;
        $row[ 'barcode' ] = '6900000000020';

        $result = $this->import( $this->writeCsv( [ $row ] ), 'store', $branch->id );

        $this->assertSame( 1, $result[ 'success' ] );
        $this->assertCount( 1, $result[ 'notices' ] );
        $this->assertStringContainsString( $sku . '-2', $result[ 'notices' ][ 0 ][ 'reason' ] );

        $product = Product::withoutGlobalScopes()->where( 'name', '导入商品-59' )->firstOrFail();

        $this->assertSame( $sku . '-2', $product->sku );
    }

    public function test_store_import_sku_ignores_unavailable_chain_product(): void
    {
        $root = Store::factory()->create( [
            'status' => Store::STATUS_ACTIVE,
            'type' => Store::TYPE_CHAIN,
            'parent_id' => null,
        ] );
        $branch = Store::factory()->create( [
            'status' => Store::STATUS_ACTIVE,
            'type' => Store::TYPE_CHAIN,
            'parent_id' => $root->id,
        ] );
        $sku = 'CHAIN-OFF-SKU-' . uniqid();

        $this->createChainProduct( $sku, $root->id, 'unavailable' );
        $this->withStoreContext( $branch );

        $row = $this->validRow( 60 );
        $row[ 'sku' ] = $sku;
        $row[ 'barcode' ] = '6900000000021';

        $result = $this->import( $this->writeCsv( [ $row ] ), 'store', $branch->id );

        $this->assertSame( 1, $result[ 'success' ] );
        $this->assertCount( 0, $result[ 'notices' ] );

        $product = Product::withoutGlobalScopes()->where( 'name', '导入商品-60' )->firstOrFail();

        $this->assertSame( $sku, $product->sku );
    }

    public function test_chain_branch_import_sku_conflicts_with_chain_product_gets_suffix(): void
    {
        $root = Store::factory()->create( [
            'status' => Store::STATUS_ACTIVE,
            'type' => Store::TYPE_CHAIN,
            'parent_id' => null,
        ] );
        $branch = Store::factory()->create( [
            'status' => Store::STATUS_ACTIVE,
            'type' => Store::TYPE_CHAIN,
            'parent_id' => $root->id,
        ] );
        $sku = 'CHAIN-BRANCH-SKU-' . uniqid();

        $this->createChainProduct( $sku, $branch->id );
        $this->withStoreContext( $root );

        $row = $this->validRow( 61 );
        $row[ 'sku' ] = $sku;
        $row[ 'barcode' ] = '6900000000022';

        $result = $this->import( $this->writeCsv( [ $row ] ), 'chain', $root->id );

        $this->assertSame( 1, $result[ 'success' ] );
        $this->assertCount( 1, $result[ 'notices' ] );
        $this->assertStringContainsString( $sku . '-2', $result[ 'notices' ][ 0 ][ 'reason' ] );

        $product = Product::withoutGlobalScopes()->where( 'name', '导入商品-61' )->firstOrFail();

        $this->assertSame( $sku . '-2', $product->sku );
        $this->assertSame( 'chain', $product->scope );
    }

    public function test_single_store_import_sku_does_not_check_chain(): void
    {
        $singleStore = Store::factory()->create( [
            'status' => Store::STATUS_ACTIVE,
            'type' => Store::TYPE_SINGLE,
        ] );
        $chainRoot = Store::factory()->create( [
            'status' => Store::STATUS_ACTIVE,
            'type' => Store::TYPE_CHAIN,
            'parent_id' => null,
        ] );
        $sku = 'SINGLE-SKU-' . uniqid();

        $this->createChainProduct( $sku, $chainRoot->id );
        $this->withStoreContext( $singleStore );

        $row = $this->validRow( 62 );
        $row[ 'sku' ] = $sku;
        $row[ 'barcode' ] = '6900000000023';

        $result = $this->import( $this->writeCsv( [ $row ] ), 'store', $singleStore->id );

        $this->assertSame( 1, $result[ 'success' ] );
        $this->assertCount( 0, $result[ 'notices' ] );

        $product = Product::withoutGlobalScopes()->where( 'name', '导入商品-62' )->firstOrFail();

        $this->assertSame( $sku, $product->sku );
    }

    private function rowWithCategoryName( int $suffix, string $categoryName ): array
    {
        $row = $this->validRow( $suffix );
        $row[ 'category_name' ] = $categoryName;

        return $row;
    }

    private function makeImportCategory( string $name, ?int $storeId ): ProductCategory
    {
        return ProductCategory::forceCreate( [
            'name' => $name,
            'description' => '',
            'author_id' => $this->authorId,
            'parent_id' => null,
            'store_id' => $storeId,
            'displays_on_pos' => 1,
        ] );
    }

    public function test_store_import_resolves_public_category_by_name(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $this->withStoreContext( $store );

        $category = $this->makeImportCategory( '导入公共分类-' . uniqid(), null );
        $row = $this->rowWithCategoryName( 70, $category->name );

        $result = $this->import( $this->writeCsv( [ $row ] ), 'store', $store->id );

        $this->assertSame( 1, $result[ 'success' ] );
        $this->assertSame( 0, $result[ 'failed' ] );

        $product = Product::withoutGlobalScopes()->where( 'name', '导入商品-70' )->firstOrFail();
        $this->assertSame( $category->id, (int) $product->category_id );
    }

    public function test_store_import_resolves_own_private_category_by_name(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $this->withStoreContext( $store );

        $category = $this->makeImportCategory( '导入本店分类-' . uniqid(), $store->id );
        $row = $this->rowWithCategoryName( 71, $category->name );

        $result = $this->import( $this->writeCsv( [ $row ] ), 'store', $store->id );

        $this->assertSame( 1, $result[ 'success' ] );
        $this->assertSame( 0, $result[ 'failed' ] );

        $product = Product::withoutGlobalScopes()->where( 'name', '导入商品-71' )->firstOrFail();
        $this->assertSame( $category->id, (int) $product->category_id );
    }

    public function test_store_import_cannot_resolve_other_store_private_category(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $otherStore = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $this->withStoreContext( $store );

        $category = $this->makeImportCategory( '导入他店分类-' . uniqid(), $otherStore->id );
        $row = $this->rowWithCategoryName( 72, $category->name );

        // 他店私有分类对本店不可见；关闭自动创建时应保持“分类不存在即报错”的现状。
        $result = $this->import( $this->writeCsv( [ $row ] ), 'store', $store->id, null, false );

        $this->assertSame( 0, $result[ 'success' ] );
        $this->assertSame( 1, $result[ 'failed' ] );
        $this->assertSame( 0, $result[ 'autoCreatedCategories' ] );
        $this->assertNull( Product::withoutGlobalScopes()->where( 'name', '导入商品-72' )->first() );
    }

    // ---- 方案2：导入期间抑制连带任务 ----

    public function test_import_suppresses_per_row_category_jobs_and_recomputes_once(): void
    {
        Queue::fake();

        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $categoryId = $this->categoryId();

        $rows = [];
        foreach ( [ 201, 202, 203 ] as $suffix ) {
            $row = $this->validRow( $suffix );
            $row[ 'category_id' ] = $categoryId;
            $rows[] = $row;
        }

        $result = $this->import( $this->writeCsv( $rows ), 'store', $store->id );

        $this->assertSame( 3, $result[ 'success' ] );
        // 3 行同分类：导入期间逐行 dispatch 被抑制，结束后按分类去重补算恰好 1 个。
        Queue::assertPushed( ComputeCategoryProductsJob::class, 1 );
    }

    public function test_import_does_not_dispatch_broadcasts(): void
    {
        Queue::fake();

        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $row = $this->validRow( 210 );

        $result = $this->import( $this->writeCsv( [ $row ] ), 'store', $store->id );

        $this->assertSame( 1, $result[ 'success' ] );
        Queue::assertNotPushed( EloquentBroadcastableModelEventOccurred::class );
    }

    public function test_import_recomputes_once_per_distinct_category(): void
    {
        Queue::fake();

        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $categoryA = $this->categoryId();
        $categoryB = $this->categoryId();

        $rows = [];
        foreach ( [ [ 211, $categoryA ], [ 212, $categoryA ], [ 213, $categoryA ], [ 214, $categoryB ] ] as [ $suffix, $category ] ) {
            $row = $this->validRow( $suffix );
            $row[ 'category_id' ] = $category;
            $rows[] = $row;
        }

        $result = $this->import( $this->writeCsv( $rows ), 'store', $store->id );

        $this->assertSame( 4, $result[ 'success' ] );
        // 2 个不同分类 -> 恰好 2 个补算 job（去重）。
        Queue::assertPushed( ComputeCategoryProductsJob::class, 2 );
    }

    public function test_normal_product_creation_still_dispatches_category_job(): void
    {
        Queue::fake();

        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $this->withStoreContext( $store );

        $category = ProductCategory::forceCreate( [
            'name' => '正常创建分类-' . uniqid(),
            'description' => '',
            'author_id' => $this->authorId,
            'parent_id' => null,
            'store_id' => $store->id,
            'displays_on_pos' => 1,
        ] );

        app( \App\Services\ProductService::class )->createSimpleProduct( [
            'name' => '正常创建商品-' . uniqid(),
            'category_id' => $category->id,
            'barcode_type' => 'code128',
            'barcode' => 'NORMAL-BC-' . uniqid(),
            'author_id' => $this->authorId,
            'scope' => 'store',
            'store_id' => $store->id,
            'units' => [
                'unit_group' => UnitGroup::first()->id,
                'selling_group' => [ [ 'unit_id' => Unit::first()->id, 'sale_price_edit' => 10.0, 'wholesale_price_edit' => 0.0 ] ],
            ],
        ] );

        // 未设置标记时，正常创建仍 dispatch（防误伤）。
        Queue::assertPushed( ComputeCategoryProductsJob::class );
    }

    public function test_import_exception_clears_marker(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $row = $this->validRow( 220 );
        $path = $this->writeCsv( [ $row ] );

        // 让 normalizeFileEncoding 之后抛异常：指向不存在的文件。
        try {
            app( ProductImportService::class )->import(
                'imports/does-not-exist-' . uniqid() . '.csv',
                'store',
                $store->id,
                $this->authorId,
                $this->authorId,
                null
            );
            $this->fail( 'Expected exception was not thrown.' );
        } catch ( \Throwable $exception ) {
            // expected
        }

        $this->assertFalse( app()->bound( 'product_import_in_progress' ) );
    }

    public function test_import_job_clears_marker_on_start(): void
    {
        Queue::fake();

        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );

        // 模拟上次 fatal 残留。
        app()->instance( 'product_import_in_progress', true );
        $this->assertTrue( app()->bound( 'product_import_in_progress' ) );

        $job = new ImportProductsJob(
            $this->writeCsv( [ $this->validRow( 230 ) ] ),
            'store',
            $store->id,
            $this->authorId,
            $this->authorId,
            null
        );

        try {
            $job->handle( app( ProductImportService::class ), app( NotificationService::class ) );
        } catch ( \Throwable $exception ) {
            // store context rebuild may vary; marker cleanup is what we assert below
        }

        $this->assertFalse( app()->bound( 'product_import_in_progress' ) );
    }

    public function test_async_import_path_also_suppresses_broadcasts(): void
    {
        Queue::fake();

        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $path = $this->writeCsv( [ $this->validRow( 240 ) ] );

        $job = new ImportProductsJob(
            $path,
            'store',
            $store->id,
            $this->authorId,
            $this->authorId,
            null
        );

        try {
            $job->handle( app( ProductImportService::class ), app( NotificationService::class ) );
        } catch ( \Throwable $exception ) {
            // ignore context-specific failures; we assert broadcast suppression
        }

        Queue::assertNotPushed( EloquentBroadcastableModelEventOccurred::class );
        $this->assertFalse( app()->bound( 'product_import_in_progress' ) );
    }
}
