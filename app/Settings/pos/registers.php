<?php

use App\Classes\FormInput;
use App\Crud\PaymentTypeCrud;
use App\Models\PaymentType;
use App\Models\TransactionAccount;
use App\Services\Helper;

$cashRegisters = [
    [
        'name' => 'ns_pos_registers_enabled',
        'value' => ns()->option->get( 'ns_pos_registers_enabled' ),
        'options' => Helper::kvToJsOptions( [
            'yes' => __( 'Yes' ),
            'no' => __( 'No' ),
        ] ),
        'label' => __( 'Enable Cash Registers' ),
        'type' => 'select',
        'description' => __( 'Determine if the POS will support cash registers.' ),
    ],
];

if ( ns()->option->get( 'ns_pos_registers_enabled' ) === 'yes' ) {
    $cashRegisters[] = [
        'label' => __( 'Cash Disbursement' ),
        'name' => 'ns_pos_disbursement',
        'type' => 'select',
        'value' => ns()->option->get( 'ns_pos_disbursement' ),
        'description' => __( 'Allow cash disbursement by the cashier.' ),
        'options' => Helper::kvToJsOptions( [
            'yes' => __( 'Yes' ),
            'no' => __( 'No' ),
        ] ),
    ];

    $cashRegisters[] = FormInput::searchSelect(
        label: __( 'Default Change Payment Type' ),
        name: 'ns_pos_registers_default_change_payment_type',
        description: __( 'Define the payment type that will be used for all change from the registers.' ),
        props: PaymentTypeCrud::getFormConfig(),
        component: 'nsCrudForm',
        validation: 'required',
        value: ns()->option->get( 'ns_pos_registers_default_change_payment_type' ),
        options: Helper::toJsOptions( PaymentType::get( [ 'id', 'label' ] ), [ 'id', 'label' ] )
    );

    $cashRegisters[] = FormInput::multiselect(
        label: __( 'Cash Accounts' ),
        name: 'ns_pos_registers_cash_accounts',
        description: __( 'Select the accounts whose opening balances are entered when opening a register and that are available for handover cash in/out. Each account is linked to a payment type from Payment Types.' ),
        value: ns()->option->get( 'ns_pos_registers_cash_accounts', [] ),
        options: Helper::toJsOptions(
            TransactionAccount::query()
                ->where( 'active', true )
                ->where( 'category_identifier', 'assets' )
                ->where( 'system_identifier', '!=', 'payment_clearing' )
                ->orderBy( 'id' )
                ->get(),
            [ 'id', 'name' ]
        )
    );
}

return [
    'label' => __( 'Cash Registers' ),
    'fields' => $cashRegisters,
];
