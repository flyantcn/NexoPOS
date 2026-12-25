<?php

use App\Models\Permission;
use App\Models\Register;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const ENABLE_OPTION = 'ns_pos_registers_enabled';

    private const REGISTER_PERMISSIONS = [
        'nexopos.read.registers',
        'nexopos.use.registers',
    ];

    private const TARGET_ROLES = [
        Role::STORECASHIER,
        Role::STOREADMIN,
    ];

    /**
     * Ensure the cash register feature is enabled, both store roles may use it,
     * and every active store has at least one closed register to open.
     */
    public function up(): void
    {
        if ( ns()->option->get( self::ENABLE_OPTION ) !== 'yes' ) {
            ns()->option->set( self::ENABLE_OPTION, 'yes' );
        }

        foreach ( self::TARGET_ROLES as $roleNamespace ) {
            $role = Role::namespace( $roleNamespace );

            if ( ! $role instanceof Role ) {
                continue;
            }

            foreach ( self::REGISTER_PERMISSIONS as $permissionNamespace ) {
                $permission = Permission::namespace( $permissionNamespace );

                if ( $permission instanceof Permission ) {
                    $role->addPermissions( $permission );
                }
            }
        }

        $stores = DB::table( 'nsmultistore_stores' )
            ->where( 'status', 'active' )
            ->get( [ 'id', 'author_id' ] );

        foreach ( $stores as $store ) {
            $existing = Register::withoutGlobalScopes()
                ->where( 'store_id', $store->id )
                ->first();

            if ( $existing instanceof Register ) {
                continue;
            }

            $register = new Register;
            $register->name = 'Front Register 01';
            $register->status = Register::STATUS_CLOSED;
            $register->description = __( 'Default POS cash register.' );
            $register->used_by = null;
            $register->author_id = $store->author_id ?: 0;
            $register->balance = 0;
            $register->store_id = $store->id;
            $register->save();
        }
    }

    public function down(): void
    {
        // The permissions and default registers are shared with existing
        // store data; rolling back this migration would break active shifts.
    }
};
