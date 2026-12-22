<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    private const PERMISSION = 'nexopos.read.products';

    /**
     * The barcode scan endpoint requires nexopos.read.products. Store cashiers
     * need it to scan products into the POS cart. An earlier migration intended
     * to grant it but can be recorded without applying when the permission row
     * did not exist yet, so this idempotent repair makes sure the grant lands.
     */
    public function up(): void
    {
        $cashier = Role::namespace( Role::STORECASHIER );
        $permission = Permission::namespace( self::PERMISSION );

        if ( $cashier instanceof Role && $permission instanceof Permission ) {
            $cashier->addPermissions( $permission );
        }
    }

    public function down(): void
    {
        $cashier = Role::namespace( Role::STORECASHIER );
        $permission = Permission::namespace( self::PERMISSION );

        if ( $cashier instanceof Role && $permission instanceof Permission ) {
            $cashier->removePermissions( self::PERMISSION );
        }
    }
};
