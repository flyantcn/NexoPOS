<?php

namespace App\Fields;

use App\Classes\FormInput;
use App\Classes\Hook;
use App\Services\CashRegistersService;
use App\Services\FieldsService;
use App\Services\Helper;

class CashRegisterCashingFields extends FieldsService
{
    /**
     * The unique identifier of the form
     **/
    const IDENTIFIER = 'ns.cash-registers-cashing';

    /**
     * Will ensure the fields are automatically loaded
     **/
    const AUTOLOAD = true;

    public function get()
    {
        $accountOptions = Helper::toJsOptions( app( CashRegistersService::class )->getSelectableAccounts(), [ 'id', 'name' ] );

        $fields = Hook::filter( 'ns-cash-register-cashing-fields', [
            FormInput::hidden(
                label: __( 'Amount' ),
                description: __( 'define the amount of the transaction.' ),
                name: 'amount',
            ),
            FormInput::select(
                label: __( 'Account' ),
                description: __( 'Select the account that receives this cash in.' ),
                name: 'account_id',
                validation: 'required',
                value: $accountOptions[ 0 ][ 'value' ] ?? null,
                options: $accountOptions,
            ),
            FormInput::textarea(
                label: __( 'Description' ),
                description: __( 'Further observation while proceeding.' ),
                name: 'description',
            ),
        ] );

        return $fields;
    }
}
