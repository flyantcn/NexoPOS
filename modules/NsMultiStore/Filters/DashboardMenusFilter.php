<?php

namespace Modules\NsMultiStore\Filters;

use App\Classes\AsideMenu;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Modules\NsMultiStore\Services\StoreService;

class DashboardMenusFilter
{
    /**
     * Inject the multi store menus within the dashboard menus.
     *
     * @param  array $menus
     * @return array
     */
    public static function register( $menus )
    {
        $storeService = app( StoreService::class );
        $user = Auth::user();

        if ( $user instanceof User && ! $storeService->hasAccessToAllStores( $user ) && $storeService->getUserStores( $user )->isEmpty() ) {
            return $menus;
        }

        $multiStoreMenu = AsideMenu::menu(
            label: __m( 'Multi Store', 'NsMultiStore' ),
            identifier: 'ns-multistore',
            icon: 'la-store',
            permissions: [
                'nexopos.read.multistore-stores',
                'nexopos.read.own-multistore-store',
            ],
            childrens: AsideMenu::childrens(
                AsideMenu::subMenu(
                    label: __m( 'My Store Settings', 'NsMultiStore' ),
                    identifier: 'ns-multistore-my-store',
                    href: ns()->route( 'ns.multistore.stores.my-store' ),
                    permissions: [ 'nexopos.read.own-multistore-store' ]
                ),
                AsideMenu::subMenu(
                    label: __m( 'POS Settings', 'NsMultiStore' ),
                    identifier: 'ns-multistore-my-store-pos',
                    href: ns()->route( 'ns.multistore.my-store.settings.pos' ),
                    permissions: [ 'nexopos.update.own-multistore-store' ]
                ),
                AsideMenu::subMenu(
                    label: __m( 'Add Employee', 'NsMultiStore' ),
                    identifier: 'ns-multistore-my-store-employees-create',
                    href: ns()->route( 'ns.multistore.my-store.employees.index' ),
                    permissions: [ 'nexopos.create.own-store-employees' ]
                ),
                AsideMenu::subMenu(
                    label: __m( 'Stores', 'NsMultiStore' ),
                    identifier: 'ns-multistore-stores',
                    href: ns()->route( 'ns.multistore.stores.list' ),
                    permissions: [ 'nexopos.read.multistore-stores' ]
                ),
                AsideMenu::subMenu(
                    label: __m( 'Create Store', 'NsMultiStore' ),
                    identifier: 'ns-multistore-stores-create',
                    href: ns()->route( 'ns.multistore.stores.create' ),
                    permissions: [ 'nexopos.create.multistore-stores' ]
                ),
                AsideMenu::subMenu(
                    label: __m( 'Employee Stores', 'NsMultiStore' ),
                    identifier: 'ns-multistore-users-stores',
                    href: ns()->route( 'ns.multistore.users-stores.list' ),
                    permissions: [ 'nexopos.read.multistore-users-stores' ]
                ),
                AsideMenu::subMenu(
                    label: __m( 'Bind Employee', 'NsMultiStore' ),
                    identifier: 'ns-multistore-users-stores-create',
                    href: ns()->route( 'ns.multistore.users-stores.create' ),
                    permissions: [ 'nexopos.create.multistore-users-stores' ]
                )
            )
        );

        return array_insert_before( $menus, 'settings', $multiStoreMenu );
    }
}
