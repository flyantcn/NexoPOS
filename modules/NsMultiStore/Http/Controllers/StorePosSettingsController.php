<?php

namespace Modules\NsMultiStore\Http\Controllers;

use App\Exceptions\NotEnoughPermissionException;
use App\Http\Controllers\DashboardController;
use Illuminate\Http\Request;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Services\StoreOptionService;
use Modules\NsMultiStore\Services\StoreService;
use Modules\NsMultiStore\Settings\MyStorePosSettings;

class StorePosSettingsController extends DashboardController
{
    /**
     * Display the POS settings page of the current store.
     */
    public function showForm()
    {
        ns()->restrict( [ 'nexopos.update.own-multistore-store' ] );

        $this->assertCurrentStore();

        return view( 'nsmultistore::pages.dashboard.multistore.pos-settings' );
    }

    /**
     * Return the form configuration consumed by the ns-settings component.
     */
    public function getForm()
    {
        ns()->restrict( [ 'nexopos.update.own-multistore-store' ] );

        $this->assertCurrentStore();

        return app( MyStorePosSettings::class )->getForm();
    }

    /**
     * Persist the POS settings of the current store.
     */
    public function saveForm( Request $request )
    {
        ns()->restrict( [ 'nexopos.update.own-multistore-store' ] );

        $this->assertCurrentStore();

        /**
         * The ns-settings component submits tab-grouped payloads, e.g.
         * { display: { ... }, sales: { ... } }. Flatten the known keys onto
         * the top level so validation and the settings form can keep reading
         * flat keys. Plain top-level payloads from other callers keep working.
         * Only nested values that are actually present are merged, so a missing
         * key is not turned into an explicit null that would be saved as "no".
         */
        $flattened = [];

        foreach ( [
            StoreOptionService::KEY_HIDE_EXHAUSTED_PRODUCTS => 'display',
            StoreOptionService::KEY_HIDE_EMPTY_CATEGORIES => 'display',
            StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK => 'sales',
        ] as $key => $tab ) {
            $nestedValue = $request->input( $tab . '.' . $key );

            if ( $nestedValue !== null && ! $request->exists( $key ) ) {
                $flattened[ $key ] = $nestedValue;
            }
        }

        $request->merge( $flattened );

        $validated = $request->validate( [
            StoreOptionService::KEY_HIDE_EXHAUSTED_PRODUCTS => 'required|in:yes,no',
            StoreOptionService::KEY_HIDE_EMPTY_CATEGORIES => 'required|in:yes,no',
            StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK => 'nullable|in:yes,no',
        ] );

        return app( MyStorePosSettings::class )->saveForm(
            $request->merge( $validated )
        );
    }

    /**
     * Resolve and authorize the store bound to the current request.
     *
     * The store id always comes from the request context, never from client
     * input, so a store administrator can only manage his own store.
     */
    private function assertCurrentStore(): Store
    {
        $storeId = app()->bound( 'current_store_id' ) ? app( 'current_store_id' ) : null;
        $store = $storeId ? Store::find( $storeId ) : null;

        if ( ! $store instanceof Store ) {
            throw new NotEnoughPermissionException(
                __m( 'No store is bound to your account.', 'NsMultiStore' )
            );
        }

        app( StoreService::class )->assertCanManageCurrentStore( $store );

        return $store;
    }
}
