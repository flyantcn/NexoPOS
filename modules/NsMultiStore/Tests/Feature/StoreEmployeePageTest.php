<?php

namespace Modules\NsMultiStore\Tests\Feature;

use Illuminate\Support\Facades\Cache;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Tests\Traits\WithEmployees;
use Tests\TestCase;

class StoreEmployeePageTest extends TestCase
{
    use WithEmployees;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::forget( 'modules-crud-classes-NsMultiStore' );

        try {
            Artisan::call( 'modules:migrate', [ 'moduleNamespace' => 'NsMultiStore' ] );
        } catch ( \Throwable $exception ) {
            // The static test database may already hold the module tables.
        }

        $this->grantPagePermissions();
        ns()->registerGatePermissions();

        $this->cleanMultiStoreData();
    }

    protected function grantPagePermissions(): void
    {
        $namespaces = [
            'nexopos.create.own-store-employees' => 'Create Own Store Employees',
            'nexopos.read.multistore-users-stores' => 'Read Employee Stores',
        ];

        foreach ( $namespaces as $namespace => $name ) {
            if ( Permission::namespace( $namespace ) instanceof Permission ) {
                continue;
            }

            $permission = new Permission;
            $permission->name = $name;
            $permission->namespace = $namespace;
            $permission->description = 'Test permission.';
            $permission->save();
        }

        foreach ( [ Role::STOREADMIN, Role::ADMIN ] as $roleNamespace ) {
            $role = Role::namespace( $roleNamespace );

            if ( ! $role instanceof Role ) {
                continue;
            }

            $granted = $role->permissions()
                ->pluck( 'nexopos_permissions.namespace' )
                ->all();

            $missing = array_diff( array_keys( $namespaces ), $granted );

            if ( ! empty( $missing ) ) {
                $role->addPermissions( $missing );
            }
        }
    }

    protected function actingAsStoreAdminWithStore( Store $store ): User
    {
        $admin = $this->createEmployee( [ $store ], Role::STOREADMIN );

        $this->actingAs( $admin );
        $this->get( ns()->route( 'ns.dashboard.home' ) )->assertStatus( 200 );

        return $admin;
    }

    protected function actingAsMaster(): User
    {
        $master = User::whereHas( 'roles', fn ( $query ) => $query->where( 'namespace', Role::ADMIN ) )->first();

        if ( ! $master instanceof User ) {
            $master = $this->createEmployee( [], Role::ADMIN );
        }

        $this->actingAs( $master );
        $this->get( ns()->route( 'ns.dashboard.home' ) )->assertStatus( 200 );

        return $master;
    }

    /**
     * @return array<string, string>
     */
    protected function employeePayload( string $suffix = '' ): array
    {
        $suffix = $suffix ?: uniqid();

        return [
            'username' => 'employee-' . $suffix,
            'email' => 'employee-' . $suffix . '@example.com',
            'first_name' => 'Test',
            'last_name' => 'Employee',
        ];
    }

    protected function postCreateEmployee( array $payload )
    {
        return $this->withSession( [ '_token' => 'test-token' ] )
            ->withHeader( 'X-CSRF-TOKEN', 'test-token' )
            ->postJson( ns()->route( 'ns.multistore.my-store.employees.store' ), $payload );
    }

    public function test_store_admin_can_open_employee_page_with_form_and_list_sources(): void
    {
        $store = Store::factory()->create();
        $this->actingAsStoreAdminWithStore( $store );

        $this->get( ns()->route( 'ns.multistore.my-store.employees.index' ) )
            ->assertStatus( 200 )
            ->assertSee( 'ns.multistore.store-employees/form-config', false )
            ->assertSee( 'ns.multistore.users-stores', false )
            ->assertDontSee( 'create-url=', false );
    }

    public function test_store_admin_can_load_form_config(): void
    {
        $store = Store::factory()->create();
        $this->actingAsStoreAdminWithStore( $store );

        $this->getJson( 'api/crud/ns.multistore.store-employees/form-config' )
            ->assertStatus( 200 )
            ->assertSee( 'username' )
            ->assertSee( 'email' )
            ->assertSee( 'first_name' )
            ->assertSee( 'last_name' );
    }

    public function test_form_crud_list_endpoint_returns_404(): void
    {
        $store = Store::factory()->create();
        $this->actingAsStoreAdminWithStore( $store );

        $this->getJson( 'api/crud/ns.multistore.store-employees' )->assertStatus( 404 );
    }

    public function test_form_crud_single_resource_endpoint_returns_404(): void
    {
        $store = Store::factory()->create();
        $this->actingAsStoreAdminWithStore( $store );

        $this->getJson( 'api/crud/ns.multistore.store-employees/1' )->assertStatus( 404 );
    }

    public function test_store_admin_only_sees_own_store_employees_in_list_api(): void
    {
        $store = Store::factory()->create();
        $otherStore = Store::factory()->create();
        $this->actingAsStoreAdminWithStore( $store );

        $own = $this->createEmployee( [ $store ], Role::STORECASHIER );
        $other = $this->createEmployee( [ $otherStore ], Role::STORECASHIER );

        $response = $this->getJson( 'api/crud/ns.multistore.users-stores' )->assertStatus( 200 );
        $usernames = collect( $response->json( 'data' ) )->pluck( 'user_username' )->all();

        $this->assertContains( $own->username, $usernames );
        $this->assertNotContains( $other->username, $usernames );
    }

    public function test_master_can_open_page_and_see_all_bindings(): void
    {
        $store = Store::factory()->create();
        $otherStore = Store::factory()->create();
        $own = $this->createEmployee( [ $store ], Role::STORECASHIER );
        $other = $this->createEmployee( [ $otherStore ], Role::STORECASHIER );

        $this->actingAsMaster();

        $this->get( ns()->route( 'ns.multistore.my-store.employees.index' ) )->assertStatus( 200 );

        $response = $this->getJson( 'api/crud/ns.multistore.users-stores' )->assertStatus( 200 );
        $usernames = collect( $response->json( 'data' ) )->pluck( 'user_username' )->all();

        $this->assertContains( $own->username, $usernames );
        $this->assertContains( $other->username, $usernames );
    }

    public function test_user_without_permission_cannot_open_page(): void
    {
        $user = $this->createEmployee( [], Role::USER );

        $this->actingAs( $user );

        $this->get( ns()->route( 'ns.multistore.my-store.employees.index' ) )->assertStatus( 403 );
    }

    public function test_created_query_shows_success_notice(): void
    {
        $store = Store::factory()->create();
        $this->actingAsStoreAdminWithStore( $store );

        $this->get( ns()->route( 'ns.multistore.my-store.employees.index' ) . '?created=1' )
            ->assertStatus( 200 )
            ->assertSee( 'The employee has been invited successfully.', false )
            ->assertSee( 'history.replaceState', false );
    }

    public function test_duplicate_email_is_rejected_422_on_employee_page_endpoint(): void
    {
        $store = Store::factory()->create();
        $this->actingAsStoreAdminWithStore( $store );

        $payload = $this->employeePayload( uniqid( 'duplicate-' ) );

        User::forceCreate( [
            'username' => $payload[ 'username' ],
            'email' => $payload[ 'email' ],
            'password' => bcrypt( 'password' ),
            'active' => true,
        ] );

        $this->postCreateEmployee( $payload )->assertStatus( 422 );
    }

    public function test_rate_limit_returns_429_after_ten_creations(): void
    {
        $store = Store::factory()->create();
        $this->actingAsStoreAdminWithStore( $store );

        for ( $index = 0; $index < 10; $index++ ) {
            $this->postCreateEmployee( $this->employeePayload( uniqid( 'rate-' ) ) )
                ->assertStatus( 200 );
        }

        $this->postCreateEmployee( $this->employeePayload( uniqid( 'rate-' ) ) )
            ->assertStatus( 429 );
    }
}
