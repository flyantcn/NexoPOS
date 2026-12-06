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

        return StoreCrud::form();
    }

    /**
     * Display the form to edit an existing store.
     */
    public function editStore( Store $store )
    {
        $this->assertCanManageStoreSettings();

        app( StoreService::class )->assertCanManageCurrentStore( $store );

        return StoreCrud::form( $store );
    }

    /**
     * Display the settings of the store bound to the current employee.
     */
    public function myStore()
    {
        $this->assertCanManageStoreSettings();

        /**
         * @var StoreService $storeService
         */
        $storeService = app()->make( StoreService::class );

        $storeId = app()->bound( 'current_store_id' ) ? app( 'current_store_id' ) : null;
        $store = $storeId ? Store::find( $storeId ) : null;

        if ( ! $store instanceof Store ) {
            $store = $storeService->getUserStores( request()->user() )->first();
        }

        if ( ! $store instanceof Store ) {
            throw new NotEnoughPermissionException(
                __m( 'No store is bound to your account.', 'NsMultiStore' )
            );
        }

        $storeService->assertCanManageCurrentStore( $store );

        return StoreCrud::form( $store );
    }

    /**
     * Ensure the employee can open a store settings form, either globally or
     * for the store he is bound to.
     */
    protected function assertCanManageStoreSettings(): void
    {
        if ( ! ns()->allowedTo( [
            'nexopos.update.multistore-stores',
            'nexopos.update.own-multistore-store',
        ] ) ) {
            throw new NotEnoughPermissionException(
                __m( 'You are not allowed to manage a store.', 'NsMultiStore' )
            );
        }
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
