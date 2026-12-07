<?php

use App\Classes\Schema;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if ( ! Schema::hasTable( 'nexopos_permissions' ) || ! Schema::hasTable( 'nexopos_roles' ) ) {
            return;
        }

        $namespace = 'nexopos.create.own-store-employees';

        $permission = Permission::firstOrCreate(
            [ 'namespace' => $namespace ],
            [
                'name' => Permission::where( 'name', 'Create Own Store Employees' )->exists()
                    ? 'Create Own Store Employees [' . $namespace . ']'
                    : 'Create Own Store Employees',
                'description' => __m( 'Allow the user to create employees for the store he manages.', 'NsMultiStore' ),
            ]
        );

        $storeAdmin = Role::namespace( Role::STOREADMIN );

        if ( $storeAdmin instanceof Role ) {
            /**
             * Only add the new permission. Existing global permissions are
             * intentionally left untouched for backward compatibility.
             */
            $storeAdmin->addPermissions( [ $permission->namespace ] );
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if ( ! Schema::hasTable( 'nexopos_permissions' ) ) {
            return;
        }

        $permission = Permission::namespace( 'nexopos.create.own-store-employees' );

        if ( $permission instanceof Permission ) {
            $permission->removeFromRoles();
            $permission->delete();
        }
    }
};
