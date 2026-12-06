<?php

namespace Modules\NsMultiStore\Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Services\StoreService;
use Modules\NsMultiStore\Tests\Traits\WithEmployees;
use Tests\TestCase;
use Tests\Traits\WithCrud;

class StoreFieldLockTest extends TestCase
{
    use WithCrud;
    use WithEmployees;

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

    protected function actingAsMaster(): User
    {
        $user = User::whereHas( 'roles', fn ( $query ) => $query->where( 'namespace', Role::ADMIN ) )->first();

        $this->actingAs( $user );

        return $user;
    }

    /**
     * A store administrator cannot change the store type through CRUD.
     */
    public function test_store_admin_cannot_change_store_type(): void
    {
        $store = Store::factory()->create( [ 'type' => Store::TYPE_SINGLE ] );
        $admin = $this->createEmployee( [ $store ], Role::STOREADMIN );

        $this->actingAs( $admin );

        $response = $this->submitRequest( 'ns.multistore.stores/' . $store->id, [
            'name' => $store->name,
            'general' => [
                'code' => $store->code,
                'type' => Store::TYPE_CHAIN,
                'status' => $store->status,
                'description' => $store->description,
            ],
        ], 'PUT' );

        $response->assertStatus( 422 );

        $this->assertDatabaseHas( 'nsmultistore_stores', [
            'id' => $store->id,
            'type' => Store::TYPE_SINGLE,
        ] );
    }

    /**
     * A store administrator cannot disable his own store.
     */
    public function test_store_admin_cannot_change_store_status(): void
    {
        $store = Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
        $admin = $this->createEmployee( [ $store ], Role::STOREADMIN );

        $this->actingAs( $admin );

        $response = $this->submitRequest( 'ns.multistore.stores/' . $store->id, [
            'name' => $store->name,
            'general' => [
                'code' => $store->code,
                'type' => $store->type,
                'status' => Store::STATUS_DISABLED,
                'description' => $store->description,
            ],
        ], 'PUT' );

        $response->assertStatus( 422 );

        $this->assertDatabaseHas( 'nsmultistore_stores', [
            'id' => $store->id,
            'status' => Store::STATUS_ACTIVE,
        ] );
    }

    /**
     * Every protected field is rejected for a store administrator.
     */
    public function test_store_admin_cannot_change_any_protected_field(): void
    {
        $store = Store::factory()->create();
        $admin = $this->createEmployee( [ $store ], Role::STOREADMIN );

        $this->actingAs( $admin );

        foreach ( [ 'code', 'type', 'status', 'parent_id' ] as $field ) {
            $general = [
                'code' => $store->code,
                'type' => $store->type,
                'status' => $store->status,
                'description' => $store->description,
            ];

            $general[ $field ] = 'hijacked';

            $response = $this->submitRequest( 'ns.multistore.stores/' . $store->id, [
                'name' => $store->name,
                'general' => $general,
            ], 'PUT' );

            $response->assertStatus( 422 );
        }
    }

    /**
     * The model event silently reverts a protected field written by a
     * service that bypasses the CRUD layer.
     */
    public function test_model_event_reverts_protected_field_for_store_admin(): void
    {
        $store = Store::factory()->create( [ 'type' => Store::TYPE_SINGLE ] );
        $admin = $this->createEmployee( [ $store ], Role::STOREADMIN );

        $this->actingAs( $admin );

        $store->type = Store::TYPE_CHAIN;
        $store->save();

        $this->assertDatabaseHas( 'nsmultistore_stores', [
            'id' => $store->id,
            'type' => Store::TYPE_SINGLE,
        ] );
    }

    /**
     * The platform super admin keeps full edit rights.
     */
    public function test_master_can_change_store_type(): void
    {
        $store = Store::factory()->create( [ 'type' => Store::TYPE_SINGLE ] );

        $this->actingAsMaster();

        $response = $this->submitRequest( 'ns.multistore.stores/' . $store->id, [
            'name' => $store->name,
            'general' => [
                'code' => $store->code,
                'type' => Store::TYPE_CHAIN,
                'status' => $store->status,
                'description' => $store->description,
            ],
        ], 'PUT' );

        $response->assertStatus( 200 );

        $this->assertDatabaseHas( 'nsmultistore_stores', [
            'id' => $store->id,
            'type' => Store::TYPE_CHAIN,
        ] );
    }
}
