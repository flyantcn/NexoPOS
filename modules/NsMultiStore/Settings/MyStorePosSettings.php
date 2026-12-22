<?php

namespace Modules\NsMultiStore\Settings;

use App\Classes\FormInput;
use App\Services\SettingsPage;
use Illuminate\Http\Request;
use Modules\NsMultiStore\Services\StoreOptionService;

/**
 * The two POS display switches a store administrator may configure locally.
 *
 * The form is served through the generic ns-settings component, but saving is
 * intentionally overridden: values go to the current store only, never to
 * the platform global options.
 */
class MyStorePosSettings extends SettingsPage
{
    const IDENTIFIER = 'ns.multistore.my-store.pos';

    protected $form = [];

    public function __construct()
    {
        $storeOptions = app( StoreOptionService::class );

        $yesNo = [
            [ 'label' => __m( 'Yes', 'NsMultiStore' ), 'value' => 'yes' ],
            [ 'label' => __m( 'No', 'NsMultiStore' ), 'value' => 'no' ],
        ];

        $this->form = [
            'title' => __m( 'POS Settings', 'NsMultiStore' ),
            'description' => __m( 'Configure how the POS behaves in your store. Leave a switch unset to follow the platform default.', 'NsMultiStore' ),
            'tabs' => [
                'display' => [
                    'label' => __m( 'Display', 'NsMultiStore' ),
                    'fields' => [
                        FormInput::switch(
                            label: __m( 'Hide Exhausted Products', 'NsMultiStore' ),
                            name: StoreOptionService::KEY_HIDE_EXHAUSTED_PRODUCTS,
                            options: $yesNo,
                            value: $storeOptions->get( StoreOptionService::KEY_HIDE_EXHAUSTED_PRODUCTS ),
                            description: __m( 'Will hide exhausted products from selection on the POS.', 'NsMultiStore' )
                        ),
                        FormInput::switch(
                            label: __m( 'Hide Empty Category', 'NsMultiStore' ),
                            name: StoreOptionService::KEY_HIDE_EMPTY_CATEGORIES,
                            options: $yesNo,
                            value: $storeOptions->get( StoreOptionService::KEY_HIDE_EMPTY_CATEGORIES ),
                            description: __m( 'Category with no or exhausted products will be hidden from selection.', 'NsMultiStore' )
                        ),
                    ],
                ],
                'sales' => [
                    'label' => __m( 'Sales', 'NsMultiStore' ),
                    'fields' => [
                        FormInput::switch(
                            label: __m( 'Allow Negative Stock', 'NsMultiStore' ),
                            name: StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK,
                            options: $yesNo,
                            value: $storeOptions->get( StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK ),
                            description: __m( 'Allow selling when stock is 0 or negative (POS only).', 'NsMultiStore' )
                        ),
                    ],
                ],
            ],
        ];
    }

    /**
     * Save only the supported keys, for the current store.
     */
    public function saveForm( Request $request )
    {
        $storeOptions = app( StoreOptionService::class );

        foreach ( StoreOptionService::STORE_LEVEL_KEYS as $key ) {
            if ( $request->has( $key ) ) {
                $storeOptions->set( $key, $request->input( $key ) === 'yes' ? 'yes' : 'no' );
            }
        }

        return [
            'status' => 'success',
            'message' => __m( 'The store POS settings have been saved.', 'NsMultiStore' ),
        ];
    }
}
