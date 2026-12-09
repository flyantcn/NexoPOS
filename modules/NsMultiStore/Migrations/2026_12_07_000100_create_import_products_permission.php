<?php

use App\Classes\Schema;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;

return new class extends Migration
{
    private const NAMESPACE = 'nexopos.import.products';

    private const SOURCE_NAMESPACE = 'nexopos.create.products';

    public function up(): void
    {
        if ( ! Schema::hasTable( 'nexopos_permissions' ) || ! Schema::hasTable( 'nexopos_role_permission' ) ) {
            return;
        }

        $permission = Permission::firstOrCreate(
            [ 'namespace' => self::NAMESPACE ],
            [
                'name' => Permission::where( 'name', 'Import Products' )->exists()
                    ? 'Import Products [' . self::NAMESPACE . ']'
                    : 'Import Products',
                'description' => __( 'Allow the user to import products from a CSV file.' ),
            ]
        );

        /**
         * Grant the import permission to every role that can already create
         * products, so existing operators keep their workflow.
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

    /**
     * Mirror ns-multistore:flush-storeadmin-permissions but cover every role
     * touched by this migration, not only store administrators.
     */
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
