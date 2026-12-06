<?php

namespace Modules\NsMultiStore\Tests\Feature;

use App\Exceptions\NotEnoughPermissionException;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Services\StoreService;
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

    /**
     * A store administrator must find his own store settings menu working.
     */
    public function test_store_admin_can_open_own_store_settings(): void
    {
        $store = Store::factory()->create();
        $admin = $this->createStoreAdmin( [ $store ] );

        $this->actingAs( $admin );

        $this->get( ns()->route( 'ns.multistore.stores.my-store' ) )
            ->assertStatus( 200 );
    }

    /**
     * The current-store assertion must reject a store the employee isn't
     * bound to, instead of relying only on the global permission.
     */
    public function test_store_admin_cannot_manage_a_store_he_is_not_bound_to(): void
    {
        $store = Store::factory()->create();
        $otherStore = Store::factory()->create();
        $admin = $this->createStoreAdmin( [ $store ] );

        $this->actingAs( $admin );

        $this->expectException( NotEnoughPermissionException::class );

        app( StoreService::class )->assertCanManageCurrentStore( $otherStore );
    }

    /**
     * The CRUD API must not let a store administrator update another store.
     */
    public function test_store_admin_cannot_update_another_store_through_crud(): void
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
     * The CRUD API must still let a store administrator update his own store.
     */
    public function test_store_admin_can_update_his_own_store_through_crud(): void
    {
        $store = Store::factory()->create();
        $admin = $this->createStoreAdmin( [ $store ] );

        $this->actingAs( $admin );

        $response = $this->submitRequest( 'ns.multistore.stores/' . $store->id, [
            'name' => 'Renamed Store',
            'general' => [
                'code' => $store->code,
                'type' => Store::TYPE_SINGLE,
                'status' => Store::STATUS_ACTIVE,
            ],
        ], 'PUT' );

        $response->assertStatus( 200 );

        $this->assertDatabaseHas( 'nsmultistore_stores', [
            'id' => $store->id,
            'name' => 'Renamed Store',
        ] );
    }

    /**
     * The CRUD list must only expose the stores the employee is bound to.
     */
    public function test_store_admin_only_lists_stores_he_is_bound_to(): void
    {
        $store = Store::factory()->create();
        $otherStore = Store::factory()->create();
        $admin = $this->createStoreAdmin( [ $store ] );

        $this->actingAs( $admin );

        $response = $this->submitRequest( 'ns.multistore.stores', [], 'GET' );

        $response->assertStatus( 200 );

        $names = collect( $response->json( 'data' ) ?? $response->json() )
            ->pluck( 'name' )
            ->filter()
            ->all();

        $this->assertContains( $store->name, $names );
        $this->assertNotContains( $otherStore->name, $names );
    }
}
