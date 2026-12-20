<?php

namespace Modules\NsMultiStore\Tests\Feature;

use App\Models\ProductCategory;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Models\StoreOption;
use Modules\NsMultiStore\Services\StoreOptionService;
use Modules\NsMultiStore\Services\StoreService;
use Modules\NsMultiStore\Tests\Traits\WithEmployees;
use Tests\TestCase;

class StorePosSettingsTest extends TestCase
{
    use WithEmployees;

    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call( 'modules:migrate', [ 'moduleNamespace' => 'NsMultiStore' ] );

        ns()->registerGatePermissions();

        $this->cleanMultiStoreData();
        StoreOption::query()->delete();

        app()->singleton( StoreService::class );
        app( StoreService::class )->defineCurrentStore( null );
    }

    protected function tearDown(): void
    {
        app()->instance( 'current_store_id', null );

        parent::tearDown();
    }

    /**
     * Bind a store administrator to a store and let the middleware resolve it.
     */
    protected function actingAsStoreAdminWithStore( Store $store ): User
    {
        $admin = $this->createEmployee( [ $store ], Role::STOREADMIN );

        $this->actingAs( $admin );
        $this->get( ns()->route( 'ns.dashboard.home' ) )->assertStatus( 200 );

        return $admin;
    }

    public function test_store_option_falls_back_to_global_option_when_unset(): void
    {
        $store = Store::factory()->create();
        app()->instance( 'current_store_id', $store->id );

        $previous = ns()->option->get( StoreOptionService::KEY_HIDE_EMPTY_CATEGORIES );
        ns()->option->set( StoreOptionService::KEY_HIDE_EMPTY_CATEGORIES, 'yes' );

        try {
            $this->assertSame(
                'yes',
                app( StoreOptionService::class )->get( StoreOptionService::KEY_HIDE_EMPTY_CATEGORIES )
            );
        } finally {
            ns()->option->set( StoreOptionService::KEY_HIDE_EMPTY_CATEGORIES, $previous );
        }
    }

    public function test_store_option_override_wins_and_global_option_stays_unchanged(): void
    {
        $store = Store::factory()->create();
        app()->instance( 'current_store_id', $store->id );

        $previous = ns()->option->get( StoreOptionService::KEY_HIDE_EMPTY_CATEGORIES );
        ns()->option->set( StoreOptionService::KEY_HIDE_EMPTY_CATEGORIES, 'no' );

        try {
            app( StoreOptionService::class )->set( StoreOptionService::KEY_HIDE_EMPTY_CATEGORIES, 'yes' );

            $this->assertSame(
                'yes',
                app( StoreOptionService::class )->get( StoreOptionService::KEY_HIDE_EMPTY_CATEGORIES )
            );
            $this->assertSame(
                'no',
                ns()->option->get( StoreOptionService::KEY_HIDE_EMPTY_CATEGORIES )
            );
            $this->assertDatabaseHas( 'nsmultistore_store_options', [
                'store_id' => $store->id,
                'key' => StoreOptionService::KEY_HIDE_EMPTY_CATEGORIES,
                'value' => 'yes',
            ] );
        } finally {
            ns()->option->set( StoreOptionService::KEY_HIDE_EMPTY_CATEGORIES, $previous );
        }
    }

    public function test_store_admin_can_open_pos_settings_page_and_form(): void
    {
        $store = Store::factory()->create();
        $this->actingAsStoreAdminWithStore( $store );

        $this->get( ns()->route( 'ns.multistore.my-store.settings.pos' ) )
            ->assertStatus( 200 )
            ->assertSee( '/api/ns-multistore/my-store/settings/pos', false );

        $response = $this->getJson( 'api/ns-multistore/my-store/settings/pos' );
        $response->assertStatus( 200 );

        $names = collect( $response->json( 'tabs.display.fields' ) )->pluck( 'name' )->all();
        $this->assertContains( StoreOptionService::KEY_HIDE_EXHAUSTED_PRODUCTS, $names );
        $this->assertContains( StoreOptionService::KEY_HIDE_EMPTY_CATEGORIES, $names );
    }

    public function test_store_admin_can_save_own_store_pos_settings(): void
    {
        $store = Store::factory()->create();
        $this->actingAsStoreAdminWithStore( $store );

        $response = $this->postJson( 'api/ns-multistore/my-store/settings/pos', [
            StoreOptionService::KEY_HIDE_EXHAUSTED_PRODUCTS => 'yes',
            StoreOptionService::KEY_HIDE_EMPTY_CATEGORIES => 'yes',
        ] );

        $response->assertStatus( 200 )->assertJson( [ 'status' => 'success' ] );

        $this->assertDatabaseHas( 'nsmultistore_store_options', [
            'store_id' => $store->id,
            'key' => StoreOptionService::KEY_HIDE_EXHAUSTED_PRODUCTS,
            'value' => 'yes',
        ] );
        $this->assertDatabaseHas( 'nsmultistore_store_options', [
            'store_id' => $store->id,
            'key' => StoreOptionService::KEY_HIDE_EMPTY_CATEGORIES,
            'value' => 'yes',
        ] );
    }

    public function test_store_admin_cannot_save_settings_without_a_bound_store(): void
    {
        $admin = $this->createEmployee( [], Role::STOREADMIN );
        $this->actingAs( $admin );

        $this->postJson( 'api/ns-multistore/my-store/settings/pos', [
            StoreOptionService::KEY_HIDE_EXHAUSTED_PRODUCTS => 'yes',
            StoreOptionService::KEY_HIDE_EMPTY_CATEGORIES => 'no',
        ] )->assertStatus( 403 );

        $this->assertSame( 0, StoreOption::query()->count() );
    }

    public function test_store_admin_cannot_write_another_store_through_payload(): void
    {
        $store = Store::factory()->create();
        $otherStore = Store::factory()->create();
        $this->actingAsStoreAdminWithStore( $store );

        $this->postJson( 'api/ns-multistore/my-store/settings/pos', [
            'store_id' => $otherStore->id,
            StoreOptionService::KEY_HIDE_EXHAUSTED_PRODUCTS => 'no',
            StoreOptionService::KEY_HIDE_EMPTY_CATEGORIES => 'no',
        ] )->assertStatus( 200 );

        $this->assertSame( 0, StoreOption::where( 'store_id', $otherStore->id )->count() );
        $this->assertSame( 2, StoreOption::where( 'store_id', $store->id )->count() );
    }

    public function test_store_override_changes_pos_category_visibility(): void
    {
        $store = Store::factory()->create();
        $this->actingAsStoreAdminWithStore( $store );

        $previous = ns()->option->get( StoreOptionService::KEY_HIDE_EMPTY_CATEGORIES );
        ns()->option->set( StoreOptionService::KEY_HIDE_EMPTY_CATEGORIES, 'no' );

        try {
            $category = ProductCategory::forceCreate( [
                'name' => 'Store POS Visibility Category',
                'author_id' => auth()->id(),
                'store_id' => $store->id,
                'parent_id' => null,
                'displays_on_pos' => 1,
            ] );

            $ids = fn () => collect( $this->getJson( 'api/categories/pos' )->assertStatus( 200 )->json( 'categories' ) )
                ->pluck( 'id' )
                ->all();

            $this->assertContains( $category->id, $ids() );

            app( StoreOptionService::class )->set( StoreOptionService::KEY_HIDE_EMPTY_CATEGORIES, 'yes' );

            $this->assertNotContains( $category->id, $ids() );
        } finally {
            ns()->option->set( StoreOptionService::KEY_HIDE_EMPTY_CATEGORIES, $previous );
        }
    }
}
