<?php

namespace Modules\NsMultiStore\Http\Controllers;

use App\Exceptions\NotEnoughPermissionException;
use App\Http\Controllers\DashboardController;
use App\Models\User;
use Modules\NsMultiStore\Crud\StoreCrud;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Services\StoreService;

class StoreController extends DashboardController
{
    /**
     * Display the list of all the stores.
     */
    public function listStores()
    {
        ns()->restrict( [ 'nexopos.read.multistore-stores' ] );

        return StoreCrud::table();
    }

    /**
     * Display the form to create a new store.
     */
    public function createStore()
    {
        ns()->restrict( [ 'nexopos.create.multistore-stores' ] );

        abort_unless(
            ns()->allowedTo( 'nexopos.update.multistore-stores' ),
            403,
            __m( 'You are not allowed to create a store.', 'NsMultiStore' )
        );

        return StoreCrud::form();
    }

    /**
     * Display the form to edit an existing store.
     */
    public function editStore( Store $store )
    {
        ns()->restrict( [ 'nexopos.update.multistore-stores' ] );

        app( StoreService::class )->assertCanManageCurrentStore( $store );

        return StoreCrud::form( $store );
    }

    /**
     * Display the settings of the store bound to the current employee.
     */
    public function myStore()
    {
        ns()->restrict( [ 'nexopos.update.own-multistore-store' ] );

        $storeId = app()->bound( 'current_store_id' ) ? app( 'current_store_id' ) : null;
        $store = $storeId ? Store::find( $storeId ) : null;

        if ( ! $store instanceof Store ) {
            throw new NotEnoughPermissionException(
                __m( 'No store is bound to your account.', 'NsMultiStore' )
            );
        }

        app( StoreService::class )->assertCanManageCurrentStore( $store );

        return StoreCrud::form( $store );
    }

    /**
     * Define the store used by the current user for the next requests.
     */
    public function switchStore( Store $store )
    {
        $user = request()->user();

        if ( ! $user instanceof User ) {
            throw new NotEnoughPermissionException(
                __m( 'You must be logged in to switch of store.', 'NsMultiStore' )
            );
        }

        /**
         * @var StoreService $storeService
         */
        $storeService = app()->make( StoreService::class );

        $storeService->assertUserHasAccess( $user, $store );

        $storeService->switchToStore( request(), $store );

        return redirect()->back();
    }
}
