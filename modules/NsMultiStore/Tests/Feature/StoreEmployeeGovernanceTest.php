<?php

namespace Modules\NsMultiStore\Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Models\UserStoreRelation;
use Modules\NsMultiStore\Tests\Traits\WithEmployees;
use Tests\TestCase;
use Tests\Traits\WithCrud;

class StoreEmployeeGovernanceTest extends TestCase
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
     * A store administrator cannot promote an employee to store admin.
     */
    public function test_store_admin_cannot_assign_store_admin_role(): void
    {
        $store = Store::factory()->create();
        $admin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $employee = $this->createEmployee();

        $this->actingAs( $admin );

        $response = $this->submitRequest( 'ns.multistore.users-stores', [
            'general' => [
                'user_id' => $employee->id,
                'store_id' => $store->id,
                'role_namespace' => Role::STOREADMIN,
            ],
        ] );

        $response->assertStatus( 422 );
    }

    /**
     * A store administrator cannot promote an employee to platform admin.
     */
    public function test_store_admin_cannot_assign_platform_admin_role(): void
    {
        $store = Store::factory()->create();
        $admin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $employee = $this->createEmployee();

        $this->actingAs( $admin );

        $response = $this->submitRequest( 'ns.multistore.users-stores', [
            'general' => [
                'user_id' => $employee->id,
                'store_id' => $store->id,
                'role_namespace' => Role::ADMIN,
            ],
        ] );

        $response->assertStatus( 422 );
    }

    /**
     * Day-to-day roles remain assignable.
     */
    public function test_store_admin_can_assign_cashier_role(): void
    {
        $store = Store::factory()->create();
        $admin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $employee = $this->createEmployee();

        $this->actingAs( $admin );

        $response = $this->submitRequest( 'ns.multistore.users-stores', [
            'general' => [
                'user_id' => $employee->id,
                'store_id' => $store->id,
                'role_namespace' => Role::STORECASHIER,
            ],
        ] );

        $response->assertStatus( 200 );
    }

    /**
     * A store administrator cannot unbind himself.
     */
    public function test_store_admin_cannot_unbind_himself(): void
    {
        $store = Store::factory()->create();
        $admin = $this->createEmployee( [ $store ], Role::STOREADMIN );

        $relation = UserStoreRelation::where( 'user_id', $admin->id )
            ->where( 'store_id', $store->id )
            ->first();

        $this->actingAs( $admin );

        $response = $this->json( 'DELETE', 'api/crud/ns.multistore.users-stores/' . $relation->id );

        $response->assertStatus( 403 );
    }

    /**
     * Another store administrator can be unbound while the actor remains,
     * so the protection isn't over-restrictive.
     */
    public function test_store_admin_can_unbind_another_store_admin(): void
    {
        $store = Store::factory()->create();
        $admin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $otherAdmin = $this->createEmployee( [ $store ], Role::STOREADMIN );

        $relation = UserStoreRelation::where( 'user_id', $otherAdmin->id )
            ->where( 'store_id', $store->id )
            ->first();

        $this->actingAs( $admin );

        $this->json( 'DELETE', 'api/crud/ns.multistore.users-stores/' . $relation->id )
            ->assertStatus( 200 );
    }

    /**
     * A store administrator cannot unbind the last store administrator when
     * the target is not himself. The actor's own store role is downgraded to
     * cashier first so the target becomes the only remaining administrator.
     */
    public function test_store_admin_cannot_unbind_another_last_store_admin(): void
    {
        $store = Store::factory()->create();
        $admin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $lastAdmin = $this->createEmployee( [ $store ], Role::STOREADMIN );

        UserStoreRelation::where( 'user_id', $admin->id )
            ->where( 'store_id', $store->id )
            ->update( [ 'role_namespace' => Role::STORECASHIER ] );

        $relation = UserStoreRelation::where( 'user_id', $lastAdmin->id )
            ->where( 'store_id', $store->id )
            ->first();

        $this->actingAs( $admin );

        $this->json( 'DELETE', 'api/crud/ns.multistore.users-stores/' . $relation->id )
            ->assertStatus( 403 );
    }

    /**
     * The platform super admin can unbind the last store administrator.
     */
    public function test_master_can_unbind_the_last_store_admin(): void
    {
        $store = Store::factory()->create();
        $admin = $this->createEmployee( [ $store ], Role::STOREADMIN );

        $relation = UserStoreRelation::where( 'user_id', $admin->id )
            ->where( 'store_id', $store->id )
            ->first();

        $this->actingAsMaster();

        $this->json( 'DELETE', 'api/crud/ns.multistore.users-stores/' . $relation->id )
            ->assertStatus( 200 );
    }
}
