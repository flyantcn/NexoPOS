<?php

use App\Classes\Schema;
use App\Models\PaymentType;
use App\Models\TransactionAccount;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    public function up(): void
    {
        if ( Schema::hasTable( 'nexopos_transactions_accounts' ) && ! Schema::hasColumn( 'nexopos_transactions_accounts', 'active' ) ) {
            Schema::table( 'nexopos_transactions_accounts', function ( Blueprint $table ) {
                $table->boolean( 'active' )->default( true )->after( 'system_identifier' );
            } );
        }

        if ( ! Schema::hasTable( 'nexopos_transactions_accounts' ) || ! Schema::hasTable( 'nexopos_payments_types' ) ) {
            return;
        }

        $defaults = [
            'cash' => [ '现金', '1004' ],
            'wechat' => [ '微信', '1008' ],
            'alipay' => [ '支付宝', '1009' ],
        ];
        $accounts = [];

        foreach ( $defaults as $identifier => [ $name, $accountNumber ] ) {
            $account = TransactionAccount::where( 'system_identifier', $identifier )->first();

            if ( ! $account instanceof TransactionAccount ) {
                $account = new TransactionAccount;
                $account->name = $name;
                $account->account = $accountNumber;
                $account->category_identifier = 'assets';
                $account->system_identifier = $identifier;
                $account->author_id = 1;
            }

            if ( ! $account->exists ) {
                $account->active = true;
            }

            $account->save();
            $accounts[ $identifier ] = $account;
        }

        $mapping = [
            'cash-payment' => 'cash',
            'wechat-payment' => 'wechat',
            'alipay-payment' => 'alipay',
        ];

        foreach ( $mapping as $paymentIdentifier => $accountIdentifier ) {
            $paymentType = PaymentType::where( 'identifier', $paymentIdentifier )->first();

            if ( $paymentType instanceof PaymentType && (int) $paymentType->accounting_account_id !== (int) $accounts[ $accountIdentifier ]->id ) {
                $paymentType->accounting_account_id = $accounts[ $accountIdentifier ]->id;
                $paymentType->accounting_incoming_effect = 'increase';
                $paymentType->save();
            }
        }

        if ( ns()->option->get( 'ns_pos_registers_cash_accounts' ) === null ) {
            ns()->option->set( 'ns_pos_registers_cash_accounts', array_values( array_map(
                fn( TransactionAccount $account ): int => (int) $account->id,
                $accounts
            ) ) );
        }
    }

    public function down(): void
    {
        if ( Schema::hasTable( 'nexopos_transactions_accounts' ) && Schema::hasColumn( 'nexopos_transactions_accounts', 'active' ) ) {
            Schema::table( 'nexopos_transactions_accounts', function ( Blueprint $table ) {
                $table->dropColumn( 'active' );
            } );
        }
    }
};
