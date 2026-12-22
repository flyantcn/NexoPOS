<?php

use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Role;
use App\Models\User;
use App\Services\UsersService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Hash;

return new class extends Migration
{
    private const WALKIN_USERNAME = 'pos-walkin-customer';

    private const WALKIN_EMAIL = 'pos-walkin-customer@nexopos.local';

    private const WALKIN_GROUP_NAME = 'Walk-in Customers';

    /**
     * NexoPOS requires every order to belong to a customer (orders.customer_id
     * is NOT NULL) and the POS payment queue forces a customer selection when
     * none is set. Creating a "Walk-in" customer and making it the default
     * lets cashiers check out without picking a real member, while the cart
     * customer link still allows selecting one at any time.
     */
    public function up(): void
    {
        $storeCustomerRole = Role::namespace( Role::STORECUSTOMER );

        if ( ! $storeCustomerRole instanceof Role ) {
            return;
        }

        $group = CustomerGroup::where( 'name', self::WALKIN_GROUP_NAME )->first();

        if ( ! $group instanceof CustomerGroup ) {
            $group = new CustomerGroup;
            $group->name = self::WALKIN_GROUP_NAME;
            $group->description = __( 'Default group used for walk-in customers at the POS.' );
            $group->minimal_credit_payment = 0;
            $group->reward_system_id = 0;
            $group->author_id = 0;
            $group->save();
        }

        $customer = Customer::withoutGlobalScopes()
            ->where( 'username', self::WALKIN_USERNAME )
            ->first();

        if ( ! $customer instanceof Customer ) {
            $customer = new Customer;
            $customer->username = self::WALKIN_USERNAME;
            $customer->email = self::WALKIN_EMAIL;
            $customer->password = Hash::make( bin2hex( random_bytes( 16 ) ) );
            $customer->active = 1;
            $customer->first_name = __( 'Walk-in' );
            $customer->last_name = __( 'Customer' );
            $customer->group_id = $group->id;
            $customer->author_id = 0;
            $customer->save();

            $user = User::find( $customer->id );

            if ( $user instanceof User ) {
                app()->make( UsersService::class )->setUserRole( $user, [ $storeCustomerRole->id ] );
            }
        }

        $defaultCustomer = ns()->option->get( 'ns_customers_default' );

        if ( $defaultCustomer === null || $defaultCustomer === false || $defaultCustomer === '' ) {
            ns()->option->set( 'ns_customers_default', $customer->id );
        }
    }

    public function down(): void
    {
        $customer = Customer::withoutGlobalScopes()
            ->where( 'username', self::WALKIN_USERNAME )
            ->first();

        if ( $customer instanceof Customer && (string) ns()->option->get( 'ns_customers_default' ) === (string) $customer->id ) {
            ns()->option->set( 'ns_customers_default', '' );
        }
    }
};
