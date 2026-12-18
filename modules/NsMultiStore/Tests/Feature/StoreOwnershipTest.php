<?php

namespace Modules\NsMultiStore\Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Tests\Traits\WithEmployees;
use Tests\TestCase;
use Tests\Traits\WithCrud;

class StoreOwnershipTest extends TestCase
{
    use WithCrud;
    use WithEmployees;

    /**
     * Each test owns its activation, permissions and data so it can run
     * without relying on another test file.
     */
    protected function setUp(): void
    {
        parent::setUp();

        try {
            Artisan::call( 'modules:migrate', [ 'moduleNamespace' => 'NsMultiStore' ] );
        } catch ( \Throwable $e ) {
            // The static test database may already hold the module tables.
        }

        $this->grantOwnStorePermissions();

        ns()->registerGatePermissions();

        $this->cleanMultiStoreData();
    }

    /**
     * Create the own-store permissions when the static test database hasn't
     * run the new module migration yet.
     */
    protected function grantOwnStorePermissions(): void
    {
        $namespaces = [];

        foreach ( [
            'nexopos.read.own-multistore-store' => 'Read Own Store',
            'nexopos.update.own-multistore-store' => 'Update Own Store',
        ] as $namespace => $name ) {
            $permission = Permission::namespace( $namespace );

            if ( ! $permission instanceof Permission ) {
                $permission = new Permission;
                $permission->name = $name;
                $permission->namespace = $namespace;
                $permission->description = 'Allow managing the store the employee is bound to.';
                $permission->save();
            }

            $namespaces[] = $namespace;
        }

        $storeAdmin = Role::namespace( Role::STOREADMIN );

        if ( $storeAdmin instanceof Role ) {
            $granted = $storeAdmin->permissions()
                ->pluck( 'nexopos_permissions.namespace' )
                ->all();

            $missing = array_diff( $namespaces, $granted );

            if ( ! empty( $missing ) ) {
                $storeAdmin->addPermissions( $missing );
            }
        }
    }

    /**
     * @param array<int, Store> $stores
     */
    protected function createStoreAdmin( array $stores ): User
    {
        return $this->createEmployee( $stores, Role::STOREADMIN );
    }

    protected function actingAsMaster(): User
    {
        $user = User::whereHas( 'roles', fn ( $query ) => $query->where( 'namespace', Role::ADMIN ) )->first();

        $this->actingAs( $user );

        return $user;
    }

    /**
     * A store administrator must find his own store settings page working.
     */
    public function test_store_admin_can_open_own_store_settings(): void
    {
        $store = Store::factory()->create();
        $admin = $this->createStoreAdmin( [ $store ] );

        $this->actingAs( $admin );

        /**
         * Let ResolveCurrentStore bind the store to the session first.
         */
        $this->get( ns()->route( 'ns.dashboard.home' ) )->assertStatus( 200 );

        $this->get( ns()->route( 'ns.multistore.stores.my-store' ) )
            ->assertStatus( 200 );

        /**
         * The form values are loaded by Vue, so assert the store name through
         * the form-config endpoint backing that page.
         */
        $this->getJson( 'api/crud/ns.multistore.stores/form-config/' . $store->id )
            ->assertStatus( 200 )
            ->assertSee( $store->name, false );
    }

    /**
     * The form rendered by my-store must be saveable by a store administrator.
     */
    public function test_store_admin_can_save_own_store_from_my_store(): void
    {
        $store = Store::factory()->create();
        $admin = $this->createStoreAdmin( [ $store ] );

        $this->actingAs( $admin );
        $this->get( ns()->route( 'ns.dashboard.home' ) )->assertStatus( 200 );

        $response = $this->submitRequest( 'ns.multistore.stores/' . $store->id, [
            'name' => 'Renamed From My Store',
            'general' => [
                'code' => $store->code,
                'type' => Store::TYPE_SINGLE,
                'status' => Store::STATUS_ACTIVE,
            ],
        ], 'PUT' );

        $response->assertStatus( 200 );

        $this->assertDatabaseHas( 'nsmultistore_stores', [
            'id' => $store->id,
            'name' => 'Renamed From My Store',
        ] );
    }

    /**
     * The global stores list remains restricted to master.
     */
    public function test_store_admin_cannot_open_the_global_stores_list(): void
    {
        $store = Store::factory()->create();
        $admin = $this->createStoreAdmin( [ $store ] );

        $this->actingAs( $admin );

        $this->get( ns()->route( 'ns.multistore.stores.list' ) )->assertStatus( 403 );
    }

    /**
     * Store creation remains a master-only action.
     */
    public function test_store_admin_cannot_open_the_create_store_form(): void
    {
        $store = Store::factory()->create();
        $admin = $this->createStoreAdmin( [ $store ] );

        $this->actingAs( $admin );

        $this->get( ns()->route( 'ns.multistore.stores.create' ) )->assertStatus( 403 );
    }

    /**
     * A constructed store id must not let a store administrator update a
     * store he isn't bound to.
     */
    public function test_store_admin_cannot_update_another_store(): void
    {
        $store = Store::factory()->create();
        $otherStore = Store::factory()->create();
        $admin = $this->createStoreAdmin( [ $store ] );

        $this->actingAs( $admin );

        $response = $this->submitRequest( 'ns.multistore.stores/' . $otherStore->id, [
            'name' => 'Hijacked Store',
            'general' => [
                'code' => $otherStore->code,
                'type' => Store::TYPE_SINGLE,
                'status' => Store::STATUS_ACTIVE,
            ],
        ], 'PUT' );

        $response->assertStatus( 403 );

        $this->assertDatabaseMissing( 'nsmultistore_stores', [
            'id' => $otherStore->id,
            'name' => 'Hijacked Store',
        ] );
    }

    /**
     * Bulk actions remain master-only, even for an own-store administrator.
     */
    public function test_store_admin_cannot_run_bulk_actions(): void
    {
        $store = Store::factory()->create();
        $admin = $this->createStoreAdmin( [ $store ] );

        $this->actingAs( $admin );

        $response = $this->submitRequest( 'ns.multistore.stores/bulk-actions', [
            'action' => 'delete_selected',
            'entries' => [ $store->id ],
        ] );

        $response->assertStatus( 403 );
    }

    /**
     * Every path that existed on master before this change must still work.
     */
    public function test_master_keeps_all_existing_store_paths(): void
    {
        $store = Store::factory()->create();

        $this->actingAsMaster();

        $this->get( ns()->route( 'ns.multistore.stores.list' ) )->assertStatus( 200 );
        $this->get( ns()->route( 'ns.multistore.stores.create' ) )->assertStatus( 200 );
        $this->get( ns()->route( 'ns.multistore.stores.edit', [ 'store' => $store->id ] ) )->assertStatus( 200 );

        $response = $this->submitRequest( 'ns.multistore.stores/' . $store->id, [
            'name' => 'Renamed By Master',
            'general' => [
                'code' => $store->code,
                'type' => Store::TYPE_SINGLE,
                'status' => Store::STATUS_ACTIVE,
            ],
        ], 'PUT' );

        $response->assertStatus( 200 );

        $this->assertDatabaseHas( 'nsmultistore_stores', [
            'id' => $store->id,
            'name' => 'Renamed By Master',
        ] );

        $this->submitRequest( 'ns.multistore.stores/bulk-actions', [
            'action' => 'delete_selected',
            'entries' => [ $store->id ],
        ] )->assertStatus( 200 );
    }
}
