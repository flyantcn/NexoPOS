<?php

use App\Classes\Schema;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;

return new class extends Migration
{
    private const NAMESPACE = 'nexopos.import.category-templates';

    private const SOURCE_NAMESPACE = 'nexopos.create.categories';

    public function up(): void
    {
        if ( ! Schema::hasTable( 'nexopos_permissions' ) || ! Schema::hasTable( 'nexopos_role_permission' ) ) {
            return;
        }

        $permissionName = 'Import Category Templates';

        Permission::firstOrCreate(
            [ 'namespace' => self::NAMESPACE ],
            [
                'name' => Permission::where( 'name', $permissionName )->exists()
                    ? $permissionName . ' [' . self::NAMESPACE . ']'
                    : $permissionName,
                'description' => __( 'Allow the user to import preset category templates.' ),
            ]
        );

        /**
         * Grant to every role that can already create categories, so both the
         * platform admin and store administrators keep their workflow.
         */
        $roleIds = Role::whereHas( 'permissions', function ( $query ) {
            $query->where( 'nexopos_permissions.namespace', self::SOURCE_NAMESPACE );
        } )->pluck( 'id' )->all();

        foreach ( $roleIds as $roleId ) {
            $role = Role::find( $roleId );

            if ( $role instanceof Role ) {
                $role->addPermissions( self::NAMESPACE );
            }
        }

        $this->clearPermissionCache( $roleIds );
    }

    public function down(): void
    {
        if ( ! Schema::hasTable( 'nexopos_permissions' ) || ! Schema::hasTable( 'nexopos_role_permission' ) ) {
            return;
        }

        $permission = Permission::namespace( self::NAMESPACE );

        if ( ! $permission instanceof Permission ) {
            return;
        }

        $roleIds = Role::whereHas( 'permissions', function ( $query ) {
            $query->where( 'nexopos_permissions.namespace', self::NAMESPACE );
        } )->pluck( 'id' )->all();

        $permission->removeFromRoles();
        $permission->delete();

        $this->clearPermissionCache( $roleIds );
    }

    private function clearPermissionCache( array $roleIds ): void
    {
        if ( empty( $roleIds ) ) {
            return;
        }

        $userIds = \App\Models\User::whereHas( 'roles', function ( $query ) use ( $roleIds ) {
            $query->whereIn( 'nexopos_roles.id', $roleIds );
        } )->pluck( 'id' )->all();

        foreach ( $userIds as $userId ) {
            Cache::forget( 'ns-all-permissions-' . $userId );
        }
    }
};
