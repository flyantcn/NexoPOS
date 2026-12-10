<?php

use App\Classes\Schema;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;

return new class extends Migration
{
    private const ROLE = 'nexopos.store.administrator';

    private const PERMISSION = 'nexopos.delete.categories';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if ( ! Schema::hasTable( 'nexopos_permissions' ) || ! Schema::hasTable( 'nexopos_role_permission' ) ) {
            return;
        }

        $role = Role::namespace( self::ROLE );
        $permission = Permission::namespace( self::PERMISSION );

        if ( ! $role instanceof Role || ! $permission instanceof Permission ) {
            return;
        }

        $role->removePermissions( self::PERMISSION );

        $this->clearPermissionCache( $role );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if ( ! Schema::hasTable( 'nexopos_permissions' ) || ! Schema::hasTable( 'nexopos_role_permission' ) ) {
            return;
        }

        $role = Role::namespace( self::ROLE );
        $permission = Permission::namespace( self::PERMISSION );

        if ( ! $role instanceof Role || ! $permission instanceof Permission ) {
            return;
        }

        $role->addPermissions( self::PERMISSION );

        $this->clearPermissionCache( $role );
    }

    /**
     * Mirror ns-multistore:flush-storeadmin-permissions so existing
     * store administrators lose the cached permission immediately.
     */
    private function clearPermissionCache( Role $role ): void
    {
        $userIds = User::whereHas( 'roles', function ( $query ) use ( $role ) {
            $query->where( 'nexopos_roles.id', $role->id );
        } )->pluck( 'id' )->all();

        foreach ( $userIds as $userId ) {
            Cache::forget( 'ns-all-permissions-' . $userId );
        }
    }
};
