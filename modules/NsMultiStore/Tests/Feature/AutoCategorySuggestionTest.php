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
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\NsMultiStore\Jobs\ExecuteAutoCategoryRulesJob;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Models\StoreOption;
use Modules\NsMultiStore\Providers\NsMultiStoreServiceProvider;
use Modules\NsMultiStore\Services\AutoCategoryRulesService;
use Modules\NsMultiStore\Services\CategorySuggestionService;
use Modules\NsMultiStore\Services\StoreService;
use Modules\NsMultiStore\Tests\Traits\WithEmployees;
use Tests\TestCase;

class AutoCategorySuggestionTest extends TestCase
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

        ProductCategory::where( 'store_id', '>', 0 )
            ->whereIn( 'parent_id', CategorySuggestionService::STANDARD_ROOT_IDS )
            ->delete();
        ProductCategory::whereBetween( 'id', [ 268, 318 ] )->delete();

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

    protected function makeCategory( ?int $storeId, string $name ): ProductCategory
    {
        $category = ProductCategory::factory()->create( [
            'name' => $name,
            'store_id' => $storeId,
            'parent_id' => null,
        ] );
        $this->createdCategoryIds[] = $category->id;

        return $category;
    }

    protected function makeProduct( string $scope, ?int $storeId, int $categoryId, string $name ): Product
    {
        $product = Product::forceCreate( Product::factory()->raw( [
            'scope' => $scope,
            'store_id' => $storeId,
            'category_id' => $categoryId,
            'status' => 'available',
            'name' => $name,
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

        $suffix = Str::lower( Str::random( 12 ) );
        $role = Role::create( [
            'namespace' => 'nexopos.test.suggestions.' . $suffix,
            'name' => 'Suggestion Test Role ' . $suffix,
            'description' => 'Temporary role for suggestion permission tests.',
        ] );
        $role->addPermissions( $permissions );
        $this->createdRoleIds[] = $role->id;

        $user = $this->createEmployee( [ $store ], $role->namespace );
        $this->createdUserIds[] = $user->id;
        Cache::forget( 'ns-all-permissions-' . $user->id );

        return $user;
    }

    public function test_dictionary_prioritizes_level2_keywords_and_honours_editable_overrides(): void
    {
        $store = $this->makeStore();
        $this->bindStore( $store );

        $suggestions = app( CategorySuggestionService::class );
        $rule = [ 'target_mode' => 'suggested', 'target_scope' => CategorySuggestionService::SCOPE_STANDARD ];
        $dictionary = $suggestions->buildDictionary( $rule, $store->id );
        $targets = $suggestions->availableTargets( CategorySuggestionService::SCOPE_STANDARD, $store->id );

        $this->assertArrayHasKey( 278, $targets );
        $this->assertArrayHasKey( 277, $targets );
        $this->assertArrayNotHasKey( 2, $targets );
        $this->assertArrayNotHasKey( 57, $targets );

        $result = $suggestions->suggestProduct( '纳宝帝丽芝士奶酪味威化饼干56g', $dictionary, $targets );
        $this->assertSame( 277, $result[ 'suggested_category_id' ] );
        $this->assertSame( '威化饼干', $result[ 'matched_keyword' ] );
        $this->assertSame( CategorySuggestionService::CONFIDENCE_HIGH, $result[ 'confidence' ] );
        $this->assertFalse( $result[ 'unmatched' ] );

        $unmatched = $suggestions->suggestProduct( '涂山九尾狐', $dictionary, $targets );
        $this->assertTrue( $unmatched[ 'unmatched' ] );
        $this->assertNull( $unmatched[ 'suggested_category_id' ] );

        $overrideRule = array_merge( $rule, [
            'keyword_overrides' => [ 278 => [ '特制棉花糖' ] ],
        ] );
        $overrideDictionary = $suggestions->buildDictionary( $overrideRule, $store->id );
        $overrideEntry = collect( $overrideDictionary )->first( fn( array $entry ) => $entry[ 'cat' ] === 278 && $entry[ 'kw' ] === '特制棉花糖' );
        $this->assertSame( 'override', $overrideEntry[ 'source' ] ?? null );
        $this->assertSame( 278, $suggestions->suggestProduct( '特制棉花糖礼盒', $overrideDictionary, $targets )[ 'suggested_category_id' ] );
        $this->assertTrue( $suggestions->suggestProduct( '悠哈软糖50g', $overrideDictionary, $targets )[ 'unmatched' ] );
    }

    public function test_suggested_preview_execute_snapshot_and_idempotency(): void
    {
        $store = $this->makeStore();
        $source = $this->makeCategory( $store->id, 'Source' );
        $pCandy = $this->makeProduct( 'store', $store->id, $source->id, '50克悠哈桃子味软糖' );
        $pBiscuit = $this->makeProduct( 'store', $store->id, $source->id, '纳宝帝丽芝士威化饼干56g' );
        $pUnknown = $this->makeProduct( 'store', $store->id, $source->id, '涂山九尾狐' );

        $this->bindStore( $store );
        $admin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->createdUserIds[] = $admin->id;
        $this->actingAs( $admin );

        $service = app( AutoCategoryRulesService::class );
        $rule = [
            'mode' => 'include',
            'category_ids' => [ $source->id ],
            'include_children' => true,
            'target_mode' => 'suggested',
            'target_scope' => CategorySuggestionService::SCOPE_STANDARD,
        ];

        $preview = $service->preview( $rule );
        $this->assertSame( 3, $preview[ 'stats' ][ 'total' ] );
        $this->assertSame( 2, $preview[ 'stats' ][ 'matched' ] );
        $this->assertSame( 1, $preview[ 'stats' ][ 'unmatched' ] );
        $this->assertSame( 1, $preview[ 'unmatched_total' ] );
        $this->assertSame( $pUnknown->id, $preview[ 'unmatched_items' ][ 0 ][ 'id' ] );

        $byId = collect( $preview[ 'items' ] )->keyBy( 'id' );
        $this->assertSame( 278, $byId[ $pCandy->id ][ 'suggested_category_id' ] );
        $this->assertContains( $byId[ $pCandy->id ][ 'matched_keyword' ], [ '软糖', '悠哈' ] );
        $this->assertSame( 277, $byId[ $pBiscuit->id ][ 'suggested_category_id' ] );
        $this->assertTrue( $byId[ $pUnknown->id ][ 'unmatched' ] );

        $high = $service->preview( $rule, 1, 15, CategorySuggestionService::CONFIDENCE_HIGH );
        $this->assertGreaterThan( 0, $high[ 'total' ] );
        $unmatchedOnly = $service->preview( $rule, 1, 15, 'unmatched' );
        $this->assertSame( 1, $unmatchedOnly[ 'total' ] );

        $snapshotRule = array_merge( $rule, [
            'suggestion_snapshot' => [
                $pUnknown->id => 275,
                $pCandy->id => null,
            ],
        ] );

        $result = $service->execute( $snapshotRule, $admin->id );
        $this->assertSame( 2, $result[ 'success' ] );
        $this->assertSame( 0, $result[ 'failed' ] );
        $this->assertSame( 1, $result[ 'unmatched' ] );
        $this->assertSame( 'suggested', $result[ 'target_mode' ] );

        $this->assertSame( $source->id, (int) Product::withoutGlobalScopes()->find( $pCandy->id )->category_id );
        $this->assertSame( 277, (int) Product::withoutGlobalScopes()->find( $pBiscuit->id )->category_id );
        $this->assertSame( 275, (int) Product::withoutGlobalScopes()->find( $pUnknown->id )->category_id );
        $this->assertSame( 1, (int) ProductCategory::find( $source->id )->total_items );
        $this->assertSame( 1, (int) ProductCategory::find( 277 )->total_items );
        $this->assertSame( 1, (int) ProductCategory::find( 275 )->total_items );

        $this->assertSame( 0, $service->execute( $snapshotRule, $admin->id )[ 'success' ] );
    }

    public function test_gap_categories_are_store_private_and_excluded_noise_cannot_be_targets(): void
    {
        $store = $this->makeStore();
        $admin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->createdUserIds[] = $admin->id;
        $this->bindStore( $store );
        $this->actingAs( $admin );

        $suggestions = app( CategorySuggestionService::class );
        $noiseNames = [ '默认分类', '无', '6-10元', '三色鸽月饼停产', '测试分类', '扩展A', '常用商品', '不显示', '历史活动' ];
        $noiseIds = [];

        foreach ( $noiseNames as $name ) {
            $noiseIds[] = $this->makeCategory( $store->id, $name )->id;
        }

        $semanticCategory = ProductCategory::create( [
            'id' => 1,
            'name' => '休闲零食',
            'store_id' => $store->id,
            'parent_id' => null,
            'displays_on_pos' => 1,
            'total_items' => 0,
            'author_id' => $admin->id,
        ] );
        $this->createdCategoryIds[] = $semanticCategory->id;

        $legacyTargets = $suggestions->availableTargets( CategorySuggestionService::SCOPE_LEGACY, $store->id );
        foreach ( $noiseIds as $noiseId ) {
            $this->assertArrayNotHasKey( $noiseId, $legacyTargets );
        }
        $this->assertArrayHasKey( (int) $semanticCategory->id, $legacyTargets );

        $created = $suggestions->ensureGapCategories( $store->id, $admin->id );
        $this->assertCount( 4, $created[ 'created' ] );
        $this->assertSame( [], $suggestions->ensureGapCategories( $store->id, $admin->id )[ 'created' ] );

        foreach ( $created[ 'categories' ] as $gapId ) {
            $category = ProductCategory::find( $gapId );
            $this->assertSame( $store->id, (int) $category->store_id );
            $this->assertSame( 1, (int) $category->displays_on_pos );
            $this->assertContains( (int) $category->parent_id, CategorySuggestionService::STANDARD_ROOT_IDS );
        }

        // Platform standard tree remains untouched.
        $this->assertNull( ProductCategory::find( 268 )->store_id );
        $this->assertSame( 0, (int) ProductCategory::find( 268 )->total_items );

        $targets = $suggestions->availableTargets( CategorySuggestionService::SCOPE_STANDARD, $store->id );
        $rulesService = app( AutoCategoryRulesService::class );
        $rule = [
            'mode' => 'include',
            'category_ids' => [ 2 ],
            'include_children' => true,
            'target_mode' => 'suggested',
            'target_scope' => CategorySuggestionService::SCOPE_STANDARD,
        ];
        $dictionary = $suggestions->buildDictionary( $rule, $store->id );
        $suggestion = $suggestions->suggestProduct( '和路雪可爱多脆筒香草冰淇淋67g', $dictionary, $targets );
        $this->assertSame( $created[ 'categories' ][ 'frozen' ], $suggestion[ 'suggested_category_id' ] );
        $this->assertSame( '冰淇淋', $suggestion[ 'matched_keyword' ] );
    }

    public function test_suggested_api_permissions_and_manual_rule_backward_compatibility(): void
    {
        $store = $this->makeStore();
        $source = $this->makeCategory( $store->id, 'Source' );
        $target = $this->makeCategory( $store->id, 'Target' );
        $pManual = $this->makeProduct( 'store', $store->id, $source->id, '便携小饼干' );

        $admin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->createdUserIds[] = $admin->id;
        $this->actingAs( $admin );
        $this->get( ns()->route( 'ns.dashboard.home' ) )->assertStatus( 200 );
        $this->bindStore( $store );

        $legacyRule = [
            'mode' => 'include',
            'category_ids' => [ $source->id ],
            'include_children' => true,
            'target_category_id' => $target->id,
        ];

        $this->putJson( '/api/products/category-auto-rules', $legacyRule )
            ->assertStatus( 200 )
            ->assertJsonPath( 'status', 'success' );
        $this->getJson( '/api/products/category-auto-rules' )
            ->assertJsonPath( 'data', $legacyRule );
        Queue::fake();

        $response = $this->postJson( '/api/products/category-auto-rules/execute', $legacyRule )
            ->assertStatus( 200 )
            ->assertJsonStructure( [ 'data' => [ 'token', 'total' ] ] );
        $token = $response->json( 'data.token' );

        Queue::assertPushed( ExecuteAutoCategoryRulesJob::class, function ( ExecuteAutoCategoryRulesJob $job ) use ( $token ): bool {
            $job->handle( app( AutoCategoryRulesService::class ) );

            return $job->token === $token;
        } );

        $this->assertSame( $target->id, (int) Product::withoutGlobalScopes()->find( $pManual->id )->category_id );

        $this->makeProduct( 'store', $store->id, $source->id, '悠哈软糖50g' );

        $suggestedRule = array_merge( $legacyRule, [
            'target_category_id' => null,
            'target_mode' => 'suggested',
        ] );
        $this->getJson( '/api/products/category-auto-rules/suggestion-config' )
            ->assertStatus( 200 )
            ->assertJsonPath( 'status', 'success' );
        $this->postJson( '/api/products/category-auto-rules/preview', $suggestedRule )
            ->assertStatus( 200 )
            ->assertJsonPath( 'data.stats.total', 1 );

        $readOnly = $this->makeEmployeeWithPermissions( $store, [ 'nexopos.read.categories' ] );
        $this->actingAs( $readOnly );
        $this->postJson( '/api/products/category-auto-rules/preview', $suggestedRule )->assertStatus( 403 );
        $this->postJson( '/api/products/category-auto-rules/execute', $suggestedRule )->assertStatus( 403 );
        $this->putJson( '/api/products/category-auto-rules', $suggestedRule )->assertStatus( 403 );
        $this->postJson( '/api/products/category-auto-rules/gap-categories', [] )->assertStatus( 403 );
        $this->getJson( '/api/products/category-auto-rules/suggestion-config' )->assertStatus( 200 );
    }

    public function test_suggested_execution_is_chunked_store_isolated_and_logged(): void
    {
        $store = $this->makeStore();
        $otherStore = $this->makeStore();
        $source = $this->makeCategory( $store->id, 'Source' );
        $otherSource = $this->makeCategory( $otherStore->id, 'Other Source' );
        $template = Product::factory()->raw( [
            'scope' => 'store',
            'store_id' => $store->id,
            'category_id' => $source->id,
            'status' => 'available',
        ] );

        $rows = [];
        for ( $i = 0; $i < 520; $i++ ) {
            $row = $template;
            $row[ 'name' ] = '悠哈软糖50g #' . $i;
            $row[ 'created_at' ] = now();
            $row[ 'updated_at' ] = now();
            $rows[] = $row;
        }

        $maxIdBefore = (int) Product::withoutGlobalScopes()->max( 'id' );
        DB::table( 'nexopos_products' )->insert( $rows );
        $batchIds = Product::withoutGlobalScopes()
            ->where( 'category_id', $source->id )
            ->where( 'id', '>', $maxIdBefore )
            ->pluck( 'id' )
            ->map( fn( $id ) => (int) $id )
            ->all();
        $this->createdProductIds = array_merge( $this->createdProductIds, $batchIds );
        $this->assertCount( 520, $batchIds );

        $pOtherStore = $this->makeProduct( 'store', $otherStore->id, $otherSource->id, '悠哈软糖50g' );
        $pPlatform = $this->makeProduct( 'platform', null, $source->id, '悠哈软糖50g' );

        $this->bindStore( $store );
        $admin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->createdUserIds[] = $admin->id;
        $this->actingAs( $admin );

        $logs = [];
        Log::listen( function ( $entry ) use ( &$logs ): void {
            if ( $entry->message === 'category_auto_rules_execute' ) {
                $logs[] = $entry->context;
            }
        } );

        $rule = [
            'mode' => 'include',
            'category_ids' => [ $source->id ],
            'include_children' => true,
            'target_mode' => 'suggested',
            'target_scope' => CategorySuggestionService::SCOPE_STANDARD,
        ];

        $service = app( AutoCategoryRulesService::class );
        $result = $service->execute( $rule, $admin->id );

        $this->assertSame( 520, $result[ 'success' ] );
        $this->assertSame( 0, $result[ 'failed' ] );
        $this->assertCount( 1, $logs );
        $this->assertSame( 'suggested', $logs[ 0 ][ 'target_mode' ] );
        $this->assertSame( 2, $logs[ 0 ][ 'updated_chunks' ] );
        $this->assertSame( 520, $logs[ 0 ][ 'suggested_summary' ][ 278 ] ?? 0 );
        $this->assertSame( 1, (int) ProductCategory::find( $source->id )->total_items ); // platform product remains
        $this->assertSame( 520, (int) ProductCategory::find( 278 )->total_items );
        $this->assertSame( $otherSource->id, (int) Product::withoutGlobalScopes()->find( $pOtherStore->id )->category_id );
        $this->assertSame( $source->id, (int) Product::withoutGlobalScopes()->find( $pPlatform->id )->category_id );
    }
}
