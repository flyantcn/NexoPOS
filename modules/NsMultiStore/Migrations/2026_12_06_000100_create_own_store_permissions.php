<?php

use App\Classes\Schema;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Permissions unlocking the store settings for the store the employee
     * is bound to. The store scope itself is enforced at runtime by
     * StoreService through the role × store matrix.
     *
     * @var array<string, string>
     */
    private array $permissions = [
        'nexopos.read.own-multistore-store' => 'Read Own Store',
        'nexopos.update.own-multistore-store' => 'Update Own Store',
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if ( ! Schema::hasTable( 'nexopos_permissions' ) || ! Schema::hasTable( 'nexopos_roles' ) ) {
            return;
        }

        $namespaces = [];

        foreach ( $this->permissions as $namespace => $name ) {
            $displayName = Permission::where( 'name', $name )->exists()
                ? $name . ' [' . $namespace . ']'
                : $name;

            $permission = Permission::firstOrCreate(
                [ 'namespace' => $namespace ],
                [
                    'name' => $displayName,
                    'description' => __m( 'Allow the user to manage only the store he is bound to.', 'NsMultiStore' ),
                ]
            );

            $namespaces[] = $permission->namespace;
        }

        $storeAdmin = Role::namespace( Role::STOREADMIN );

        if ( $storeAdmin instanceof Role ) {
            /**
             * Only add the own-store permissions. Any global store permission
             * already granted is intentionally left untouched for backward
             * compatibility.
             */
            $storeAdmin->addPermissions( $namespaces );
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

        foreach ( array_keys( $this->permissions ) as $namespace ) {
            $permission = Permission::namespace( $namespace );

            if ( $permission instanceof Permission ) {
                $permission->removeFromRoles();
                $permission->delete();
            }
        }
    }
};
