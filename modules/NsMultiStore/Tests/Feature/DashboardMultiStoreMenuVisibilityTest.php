<?php

namespace Modules\NsMultiStore\Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\MenuService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Tests\Traits\WithEmployees;
use Tests\TestCase;

class DashboardMultiStoreMenuVisibilityTest extends TestCase
{
    use WithEmployees;

    protected function setUp(): void
    {
        parent::setUp();

        try {
            Artisan::call( 'modules:migrate', [ 'moduleNamespace' => 'NsMultiStore' ] );
        } catch ( \Throwable $e ) {
            // The static test database may already hold the module tables.
        }

        $this->grantMenuPermissions();
        ns()->registerGatePermissions();

        $this->cleanMultiStoreData();
    }

    protected function grantMenuPermissions(): void
    {
        $namespaces = [
            'nexopos.read.multistore-stores' => 'Read Stores',
            'nexopos.read.own-multistore-store' => 'Read Own Store',
            'nexopos.create.own-store-employees' => 'Create Own Store Employees',
            'nexopos.create.multistore-stores' => 'Create Stores',
            'nexopos.read.multistore-users-stores' => 'Read Employee Stores',
            'nexopos.create.multistore-users-stores' => 'Create Employee Stores',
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

    protected function actingAsUser( User $user ): void
    {
        $this->actingAs( $user );
        Cache::forget( 'ns-all-permissions-' . $user->id );
    }

    protected function actingAsMaster(): User
    {
        $master = User::whereHas( 'roles', fn ( $query ) => $query->where( 'namespace', Role::ADMIN ) )->first();

        if ( ! $master instanceof User ) {
            $master = $this->createEmployee( [], Role::ADMIN );
        }

        $this->actingAsUser( $master );

        return $master;
    }

    /**
     * @return array<string, mixed>
     */
    protected function visibleMenus(): array
    {
        return app( MenuService::class )->getMenus()->toArray();
    }

    public function test_store_admin_without_store_binding_does_not_see_multi_store_menu(): void
    {
        $admin = $this->createEmployee( [], Role::STOREADMIN );
        $this->actingAsUser( $admin );

        $menus = $this->visibleMenus();

        $this->assertArrayNotHasKey( 'ns-multistore', $menus );
        $this->assertStringNotContainsString( 'ns-multistore', (string) json_encode( $menus ) );
    }

    public function test_bound_store_admin_still_sees_my_store_settings_menu(): void
    {
        $store = Store::factory()->create();
        $admin = $this->createEmployee( [ $store ], Role::STOREADMIN );
        $this->actingAsUser( $admin );

        $menus = $this->visibleMenus();

        $this->assertArrayHasKey( 'ns-multistore', $menus );
        $this->assertArrayHasKey( 'ns-multistore-my-store', $menus[ 'ns-multistore' ][ 'childrens' ] );
    }

    public function test_super_admin_still_sees_store_management_menus_without_binding(): void
    {
        $this->actingAsMaster();

        $menus = $this->visibleMenus();

        $this->assertArrayHasKey( 'ns-multistore', $menus );
        $this->assertArrayHasKey( 'ns-multistore-stores', $menus[ 'ns-multistore' ][ 'childrens' ] );
    }
}
