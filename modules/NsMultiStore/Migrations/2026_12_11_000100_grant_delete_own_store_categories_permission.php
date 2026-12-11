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

    private const PERMISSION = 'nexopos.delete.own-store.categories';

    /**
     * Grant store administrators a dedicated permission for deleting only
     * their own store-private categories. The global delete.categories
     * permission intentionally stays revoked for this role.
     */
    public function up(): void
    {
        if ( ! Schema::hasTable( 'nexopos_permissions' ) || ! Schema::hasTable( 'nexopos_role_permission' ) ) {
            return;
        }

        $permission = Permission::firstOrCreate(
            [ 'namespace' => self::PERMISSION ],
            [
                'name' => 'Delete Own Store Categories',
                'description' => '允许店长删除本店私有分类',
            ]
        );

        $role = Role::namespace( self::ROLE );

        if ( $role instanceof Role ) {
            $role->addPermissions( self::PERMISSION );
            $this->clearPermissionCache( $role );
        }
    }

    /**
     * Reverse the grant: remove the role association, then remove the
     * permission itself and clear the affected users' cached permissions.
     */
    public function down(): void
    {
        if ( ! Schema::hasTable( 'nexopos_permissions' ) || ! Schema::hasTable( 'nexopos_role_permission' ) ) {
            return;
        }

        $role = Role::namespace( self::ROLE );
        $permission = Permission::namespace( self::PERMISSION );

        if ( $role instanceof Role ) {
            $role->removePermissions( self::PERMISSION );
            $this->clearPermissionCache( $role );
        }

        if ( $permission instanceof Permission ) {
            $permission->removeFromRoles();
            $permission->delete();
        }
    }

    /**
     * Mirror ns-multistore:flush-storeadmin-permissions so existing store
     * administrators see the permission change immediately.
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
