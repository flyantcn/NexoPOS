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
use Modules\NsMultiStore\Services\StoreOptionService;
use Modules\NsMultiStore\Services\StoreService;
use Modules\NsMultiStore\Tests\Traits\WithEmployees;
use ReflectionMethod;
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
        $this->assertCount( 5, $created[ 'created' ] );
        $this->assertSame( [], $suggestions->ensureGapCategories( $store->id, $admin->id )[ 'created' ] );

        foreach ( $created[ 'categories' ] as $gapId ) {
            $category = ProductCategory::find( $gapId );
            $this->assertSame( $store->id, (int) $category->store_id );
            $this->assertSame( 1, (int) $category->displays_on_pos );
            $this->assertContains( (int) $category->parent_id, CategorySuggestionService::STANDARD_ROOT_IDS );
        }

        $betelId = $created[ 'categories' ][ 'betel' ];
        $this->assertSame( '槟榔', (string) ProductCategory::find( $betelId )->name );
        $this->assertSame( 286, (int) ProductCategory::find( $betelId )->parent_id );
        $this->assertNull( ProductCategory::find( 286 )->store_id );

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
            ->assertJsonPath( 'status', 'success' )
            ->assertJsonPath( 'data.standard_roots', CategorySuggestionService::STANDARD_ROOT_IDS );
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

    public function test_curated_seed_keywords_map_specific_products_and_single_category_brands(): void
    {
        $store = $this->makeStore();
        $admin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->createdUserIds[] = $admin->id;
        $this->bindStore( $store );
        $this->actingAs( $admin );

        $suggestions = app( CategorySuggestionService::class );
        $gaps = $suggestions->ensureGapCategories( $store->id, $admin->id )[ 'categories' ];
        $rule = [ 'target_mode' => 'suggested', 'target_scope' => CategorySuggestionService::SCOPE_STANDARD ];
        $dictionary = $suggestions->buildDictionary( $rule, $store->id );
        $targets = $suggestions->availableTargets( CategorySuggestionService::SCOPE_STANDARD, $store->id );

        $expectations = [
            '奥利奥夹心饼干' => 277,
            '白象汤好喝鸡汤面' => 299,
            '黄金叶香烟' => 287,
            '红旗渠' => 287,
            '100元口味王' => $gaps[ 'betel' ],
            '和成天下口味王青果槟榔25g' => $gaps[ 'betel' ],
            '宾之郎老湘潭精巧装' => $gaps[ 'betel' ],
            '张新发5元分享装' => $gaps[ 'betel' ],
            '榔皇尚槟榔' => $gaps[ 'betel' ],
            '乐事无限黄瓜味薯片' => 276,
            '卡游奥特英雄卡片' => $gaps[ 'toys' ],
            '鹌鹑蛋魔芋' => 293,
            '粉面菜蛋桶面' => 299,
            '好趣味素牛肉点心面' => 299,
            '磁力安静书' => $gaps[ 'toys' ],
            '苏打气泡水' => 272,
            '手镯' => $gaps[ 'misc' ],
        ];

        foreach ( $expectations as $name => $categoryId ) {
            $result = $suggestions->suggestProduct( $name, $dictionary, $targets );
            $this->assertSame( $categoryId, $result[ 'suggested_category_id' ], $name );
            $this->assertFalse( $result[ 'unmatched' ], $name );
        }

        // Generic short/flavor words are deliberately absent so they cannot steal matches.
        foreach ( [ '香辣派对', '鸡蛋饼干', '礼盒', '毛巾卷蓝莓味', '农夫山泉茶派茉莉花柠檬茶' ] as $name ) {
            $result = $suggestions->suggestProduct( $name, $dictionary, $targets );
            $this->assertNotSame( 294, $result[ 'suggested_category_id' ], $name );
            $this->assertNotSame( 305, $result[ 'suggested_category_id' ], $name );
        }

        $this->assertTrue( $suggestions->suggestProduct( '香辣派对', $dictionary, $targets )[ 'unmatched' ] );
        $this->assertSame( 277, $suggestions->suggestProduct( '鸡蛋饼干', $dictionary, $targets )[ 'suggested_category_id' ] );
        $this->assertTrue( $suggestions->suggestProduct( '礼盒', $dictionary, $targets )[ 'unmatched' ] );
    }

    public function test_learned_keywords_reject_flavors_specs_fragments_and_cross_category_brands(): void
    {
        $suggestions = app( CategorySuggestionService::class );
        $extract = new ReflectionMethod( $suggestions, 'extractTerms' );

        $terms = $extract->invoke( $suggestions, '超佰味草莓味元气丸子180g 猫山王榴莲饼 麻酱素牛筋 了味 子水 的猫 猫香 百草味 三只松鼠 农夫山泉 4袋 12克' );

        $this->assertNotContains( '草莓味', $terms );
        $this->assertNotContains( '榴莲', $terms );
        $this->assertNotContains( '麻酱', $terms );
        $this->assertNotContains( '了味', $terms );
        $this->assertNotContains( '子水', $terms );
        $this->assertNotContains( '的猫', $terms );
        $this->assertNotContains( '猫香', $terms );
        $this->assertNotContains( '百草味', $terms );
        $this->assertNotContains( '三只松鼠', $terms );
        $this->assertNotContains( '农夫山泉', $terms );

        foreach ( $terms as $term ) {
            $this->assertGreaterThanOrEqual( 3, mb_strlen( $term ) );
            $this->assertNotSame( '味', mb_substr( $term, -1 ) );
            $this->assertSame( 0, preg_match( '/^[a-z0-9\W_]+$/iu', $term ) );
        }

        $this->assertContains( '元气丸子', $terms );
        $this->assertContains( '素牛筋', $terms );
    }

    public function test_builtin_keyword_updates_do_not_override_user_edits_and_generic_words_are_penalized(): void
    {
        $store = $this->makeStore();
        $this->bindStore( $store );

        $suggestions = app( CategorySuggestionService::class );
        $gaps = $suggestions->ensureGapCategories( $store->id, 1 )[ 'categories' ];
        $rule = [ 'target_mode' => 'suggested', 'target_scope' => CategorySuggestionService::SCOPE_STANDARD ];
        $targets = $suggestions->availableTargets( CategorySuggestionService::SCOPE_STANDARD, $store->id );

        $dictionary = $suggestions->buildDictionary( $rule, $store->id );
        $default = $suggestions->suggestProduct( '特制奥利奥', $dictionary, $targets );
        $this->assertSame( 277, $default[ 'suggested_category_id' ] );
        $this->assertSame( CategorySuggestionService::CONFIDENCE_HIGH, $default[ 'confidence' ] );

        $overrideRule = array_merge( $rule, [
            'keyword_overrides' => [ 277 => [ '特制奥利奥' ] ],
        ] );
        $overrideDictionary = $suggestions->buildDictionary( $overrideRule, $store->id );
        $this->assertSame( 277, $suggestions->suggestProduct( '特制奥利奥礼盒', $overrideDictionary, $targets )[ 'suggested_category_id' ] );
        $this->assertTrue( $suggestions->suggestProduct( '奥利奥', $overrideDictionary, $targets )[ 'unmatched' ] );
        $this->assertSame( 299, $suggestions->suggestProduct( '白象汤好喝', $overrideDictionary, $targets )[ 'suggested_category_id' ] );

        $betelOverride = array_merge( $rule, [
            'keyword_overrides' => [ $gaps[ 'betel' ] => [ '口味王' ] ],
        ] );
        $betelDictionary = $suggestions->buildDictionary( $betelOverride, $store->id );
        $this->assertSame( $gaps[ 'betel' ], $suggestions->suggestProduct( '100元口味王', $betelDictionary, $targets )[ 'suggested_category_id' ] );
        $this->assertTrue( $suggestions->suggestProduct( '和成天下', $betelDictionary, $targets )[ 'unmatched' ] );

        $generic = collect( $dictionary )->first( fn( array $entry ) => $entry[ 'cat' ] === 275 && $entry[ 'kw' ] === '零食' );
        $specific = collect( $dictionary )->first( fn( array $entry ) => $entry[ 'cat' ] === 299 && $entry[ 'kw' ] === '点心面' );
        $this->assertLessThan( $specific[ 'score' ], $generic[ 'score' ] );
    }

    public function test_standard_resolution_is_identical_to_canonical_dev_ids(): void
    {
        $store = $this->makeStore();
        $this->bindStore( $store );

        $suggestions = app( CategorySuggestionService::class );
        $expectedMap = [];

        foreach ( array_keys( CategorySuggestionService::STANDARD_TREE ) as $canonicalId ) {
            $expectedMap[ $canonicalId ] = $canonicalId;
        }

        $this->assertSame( $expectedMap, $suggestions->standardIdMap() );
        $this->assertSame( CategorySuggestionService::STANDARD_ROOT_IDS, $suggestions->standardRootIds() );

        $gapParents = [];
        foreach ( $suggestions->gapDefinitions() as $key => $definition ) {
            $gapParents[ $key ] = $definition[ 'parent_id' ];
        }
        $this->assertSame( [
            'toys' => 310,
            'frozen' => 304,
            'grain' => 298,
            'misc' => 281,
            'betel' => 286,
        ], $gapParents );

        $rule = [ 'target_mode' => 'suggested', 'target_scope' => CategorySuggestionService::SCOPE_STANDARD ];
        $dictionary = $suggestions->buildDictionary( $rule, $store->id );
        $targets = $suggestions->availableTargets( CategorySuggestionService::SCOPE_STANDARD, $store->id );

        $this->assertCount( 51, $targets );
        $this->assertSame( 277, $suggestions->suggestProduct( '奥利奥夹心饼干', $dictionary, $targets )[ 'suggested_category_id' ] );
        $this->assertSame( 299, $suggestions->suggestProduct( '白象汤好喝鸡汤面', $dictionary, $targets )[ 'suggested_category_id' ] );
        $this->assertSame( 287, $suggestions->suggestProduct( '黄金叶香烟', $dictionary, $targets )[ 'suggested_category_id' ] );
        $this->assertSame( 278, $suggestions->suggestProduct( '悠哈软糖50g', $dictionary, $targets )[ 'suggested_category_id' ] );
    }

    public function test_standard_resolution_adapts_to_prod_style_1_to_53_tree(): void
    {
        $store = $this->makeStore();
        $gapStoreId = $store->id;
        $this->bindStore( $store );

        // Replace the dev 268-318 tree with a prod-style 1-53 tree (offset -265)
        // plus the two extra non-standard prod roots: 1 测试分类 and 2 糖果.
        ProductCategory::withoutGlobalScopes()->whereBetween( 'id', [ 268, 318 ] )->delete();
        ProductCategory::withoutGlobalScopes()->whereBetween( 'id', [ 1, 53 ] )->delete();

        $now = now();
        $authorId = (int) ( User::query()->min( 'id' ) ?: 1 );
        $rows = [];

        foreach ( CategorySuggestionService::STANDARD_TREE as $canonicalId => [ $name, $canonicalParent ] ) {
            $id = $canonicalId - 265;
            $rows[] = [
                'id' => $id,
                'name' => $name,
                'parent_id' => $canonicalParent === 0 ? null : $canonicalParent - 265,
                'store_id' => null,
                'displays_on_pos' => 1,
                'total_items' => 0,
                'author_id' => $authorId,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $this->createdCategoryIds[] = $id;
        }

        $rows[] = [
            'id' => 1,
            'name' => '测试分类',
            'parent_id' => null,
            'store_id' => null,
            'displays_on_pos' => 1,
            'total_items' => 0,
            'author_id' => $authorId,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $rows[] = [
            'id' => 2,
            'name' => '糖果',
            'parent_id' => null,
            'store_id' => null,
            'displays_on_pos' => 1,
            'total_items' => 0,
            'author_id' => $authorId,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $this->createdCategoryIds[] = 1;
        $this->createdCategoryIds[] = 2;
        ProductCategory::insert( $rows );

        $gapDefinitions = [
            'toys' => [ '玩具/卡牌', 45 ],
            'frozen' => [ '冷冻饮品', 39 ],
            'grain' => [ '粮油调味', 33 ],
            'misc' => [ '日用杂项', 16 ],
            'betel' => [ '槟榔', 21 ],
        ];
        $gapIds = [];

        foreach ( $gapDefinitions as $key => [ $name, $parentId ] ) {
            $gap = ProductCategory::create( [
                'name' => $name,
                'parent_id' => $parentId,
                'store_id' => $gapStoreId,
                'displays_on_pos' => 1,
                'total_items' => 0,
                'author_id' => $authorId,
            ] );
            $this->createdCategoryIds[] = $gap->id;
            $gapIds[ $key ] = (int) $gap->id;
        }

        $suggestions = app( CategorySuggestionService::class );
        $expectedMap = [];
        foreach ( array_keys( CategorySuggestionService::STANDARD_TREE ) as $canonicalId ) {
            $expectedMap[ $canonicalId ] = $canonicalId - 265;
        }
        $this->assertSame( $expectedMap, $suggestions->standardIdMap() );
        $this->assertSame( [ 3, 10, 16, 21, 27, 33, 39, 45, 50 ], $suggestions->standardRootIds() );
        $this->assertSame( 13, $suggestions->resolveStandardId( 278 ) ); // 零食/糖果, not root 2 糖果
        $this->assertSame( 12, $suggestions->resolveStandardId( 277 ) ); // 零食/饼干

        $gapParents = [];
        foreach ( $suggestions->gapDefinitions() as $key => $definition ) {
            $gapParents[ $key ] = $definition[ 'parent_id' ];
        }
        $this->assertSame( [
            'toys' => 45,
            'frozen' => 39,
            'grain' => 33,
            'misc' => 16,
            'betel' => 21,
        ], $gapParents );
        $this->assertSame( [], $suggestions->ensureGapCategories( $store->id, $authorId )[ 'created' ] );

        $rule = [ 'target_mode' => 'suggested', 'target_scope' => CategorySuggestionService::SCOPE_STANDARD ];
        $targets = $suggestions->availableTargets( CategorySuggestionService::SCOPE_STANDARD, $store->id );
        $dictionary = $suggestions->buildDictionary( $rule, $store->id );

        $this->assertCount( 51 + 5, $targets );
        $this->assertArrayNotHasKey( 1, $targets );
        $this->assertArrayNotHasKey( 2, $targets );
        $this->assertSame( 12, $suggestions->suggestProduct( '奥利奥夹心饼干', $dictionary, $targets )[ 'suggested_category_id' ] );
        $this->assertSame( 34, $suggestions->suggestProduct( '白象汤好喝鸡汤面', $dictionary, $targets )[ 'suggested_category_id' ] );
        $this->assertSame( 22, $suggestions->suggestProduct( '黄金叶香烟', $dictionary, $targets )[ 'suggested_category_id' ] );
        $this->assertSame( 13, $suggestions->suggestProduct( '悠哈软糖50g', $dictionary, $targets )[ 'suggested_category_id' ] );
        $this->assertSame( $gapIds[ 'betel' ], $suggestions->suggestProduct( '100元口味王', $dictionary, $targets )[ 'suggested_category_id' ] );
        $this->assertSame( $gapIds[ 'frozen' ], $suggestions->suggestProduct( '和路雪可爱多脆筒香草冰淇淋67g', $dictionary, $targets )[ 'suggested_category_id' ] );

        // No legacy products exist in a prod-style tree, so learned terms stay empty.
        $learned = new ReflectionMethod( $suggestions, 'learnedKeywords' );
        $this->assertSame( [], $learned->invoke( $suggestions, CategorySuggestionService::SCOPE_STANDARD, $targets ) );
    }

    public function test_standard_resolution_degrades_safely_when_tree_is_missing(): void
    {
        $store = $this->makeStore();
        $this->bindStore( $store );
        ProductCategory::whereBetween( 'id', [ 268, 318 ] )->delete();

        $warnings = [];
        Log::listen( function ( $entry ) use ( &$warnings ): void {
            if ( $entry->message === 'category_suggestion_standard_resolution_failed' ) {
                $warnings[] = $entry->context;
            }
        } );

        $suggestions = app( CategorySuggestionService::class );
        $rule = [ 'target_mode' => 'suggested', 'target_scope' => CategorySuggestionService::SCOPE_STANDARD ];

        $this->assertSame( [], $suggestions->standardRootIds() );
        $this->assertSame( [], $suggestions->availableTargets( CategorySuggestionService::SCOPE_STANDARD, $store->id ) );
        $this->assertSame( [], $suggestions->buildDictionary( $rule, $store->id ) );
        $this->assertSame( [], $suggestions->ensureGapCategories( $store->id, 1 )[ 'created' ] );
        $this->assertTrue( $suggestions->suggestProduct( '奥利奥夹心饼干', [], [] )[ 'unmatched' ] );
        $this->assertGreaterThan( 0, count( $warnings ) );
    }

    public function test_standard_roots_option_overrides_auto_resolution_and_invalid_value_falls_back(): void
    {
        $store = $this->makeStore();
        $this->bindStore( $store );

        app( StoreOptionService::class )->set(
            StoreOptionService::KEY_AUTO_CATEGORY_STANDARD_ROOTS,
            json_encode( [ 268, 275 ] )
        );

        $suggestions = app( CategorySuggestionService::class );
        $this->assertSame( [ 268, 275 ], $suggestions->standardRootIds() );

        $targets = $suggestions->availableTargets( CategorySuggestionService::SCOPE_STANDARD, $store->id );
        $this->assertArrayHasKey( 268, $targets );
        $this->assertArrayHasKey( 269, $targets );
        $this->assertArrayHasKey( 278, $targets );
        $this->assertArrayNotHasKey( 281, $targets );
        $this->assertArrayNotHasKey( 287, $targets );

        app( StoreOptionService::class )->set(
            StoreOptionService::KEY_AUTO_CATEGORY_STANDARD_ROOTS,
            json_encode( [ 99999 ] )
        );

        $fallback = app( CategorySuggestionService::class );
        $this->assertSame( CategorySuggestionService::STANDARD_ROOT_IDS, $fallback->standardRootIds() );
    }
}
