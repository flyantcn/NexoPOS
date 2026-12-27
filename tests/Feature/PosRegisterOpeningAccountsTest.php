<?php

namespace Tests\Feature;

use App\Crud\PaymentTypeCrud;
use App\Crud\TransactionAccountCrud;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Order;
use App\Models\PaymentType;
use App\Models\Register;
use App\Models\RegisterHistory;
use App\Models\TransactionAccount;
use App\Models\TransactionHistory;
use App\Services\CashRegistersService;
use Tests\TestCase;
use Tests\Traits\WithAuthentication;

class PosRegisterOpeningAccountsTest extends TestCase
{
    use WithAuthentication;

    protected function setUp(): void
    {
        parent::setUp();

        $this->attemptAuthenticate();

        if ( Customer::count() === 0 ) {
            if ( CustomerGroup::count() === 0 ) {
                CustomerGroup::factory()->create();
            }
            Customer::factory()->create();
        }

        ns()->option->set( 'ns_pos_registers_enabled', 'no' );
    }

    public function test_default_register_accounts_are_seeded_and_linked_to_payment_types(): void
    {
        $service = app( CashRegistersService::class );
        $service->ensureDefaultRegisterAccounts();

        $cash = TransactionAccount::where( 'system_identifier', 'cash' )->firstOrFail();
        $wechat = TransactionAccount::where( 'system_identifier', 'wechat' )->firstOrFail();
        $alipay = TransactionAccount::where( 'system_identifier', 'alipay' )->firstOrFail();

        ns()->option->set( 'ns_pos_registers_cash_accounts', [ $cash->id, $wechat->id, $alipay->id ] );
        PaymentType::whereIn( 'identifier', [ 'cash-payment', 'wechat-payment', 'alipay-payment' ] )
            ->update( [ 'active' => true ] );

        $this->assertTrue( (bool) $cash->active );
        $this->assertTrue( (bool) $wechat->active );
        $this->assertTrue( (bool) $alipay->active );

        foreach ( [
            'cash-payment' => $cash->id,
            'wechat-payment' => $wechat->id,
            'alipay-payment' => $alipay->id,
        ] as $identifier => $accountId ) {
            $paymentType = PaymentType::where( 'identifier', $identifier )->firstOrFail();
            $this->assertEquals( $accountId, $paymentType->accounting_account_id );
        }

        $openingIds = $service->getOpeningAccounts()->pluck( 'id' )->all();
        $this->assertContains( $cash->id, $openingIds );
        $this->assertContains( $wechat->id, $openingIds );
        $this->assertContains( $alipay->id, $openingIds );

        $response = $this->json( 'GET', '/api/cash-registers/opening-accounts' );
        $response->assertOk();
        $names = collect( $response->json() )->pluck( 'name' )->all();
        $this->assertContains( $cash->name, $names );
        $this->assertContains( $wechat->name, $names );
        $this->assertContains( $alipay->name, $names );
        $this->assertEquals( '微信', $wechat->name );
        $this->assertEquals( '支付宝', $alipay->name );

        $formJson = json_encode( app( TransactionAccountCrud::class )->getForm() );
        $this->assertStringContainsString( '"name":"active"', $formJson );
        $this->assertStringContainsString( '"type":"switch"', $formJson );
    }

    public function test_opening_balances_post_to_each_account_and_payment_credits_linked_account(): void
    {
        $service = app( CashRegistersService::class );
        $service->ensureDefaultRegisterAccounts();

        $cash = TransactionAccount::where( 'system_identifier', 'cash' )->firstOrFail();
        $wechat = TransactionAccount::where( 'system_identifier', 'wechat' )->firstOrFail();
        $alipay = TransactionAccount::where( 'system_identifier', 'alipay' )->firstOrFail();

        ns()->option->set( 'ns_pos_registers_cash_accounts', [ $cash->id, $wechat->id, $alipay->id ] );
        ns()->option->set( 'ns_pos_registers_enabled', 'yes' );
        PaymentType::whereIn( 'identifier', [ 'cash-payment', 'wechat-payment', 'alipay-payment' ] )
            ->update( [ 'active' => true ] );

        $register = new Register;
        $register->name = 'Opening Accounts Register';
        $register->status = Register::STATUS_CLOSED;
        $register->author_id = auth()->id();
        $register->balance = 0;
        $register->save();

        $beforeCash = $this->accountBalance( $cash->id );
        $beforeWechat = $this->accountBalance( $wechat->id );
        $beforeAlipay = $this->accountBalance( $alipay->id );

        $service->openRegister( $register, 0, 'opening', [
            $cash->id => 100,
            $wechat->id => 50,
            $alipay->id => 25,
        ] );

        $history = RegisterHistory::where( 'register_id', $register->id )
            ->where( 'action', RegisterHistory::ACTION_OPENING )
            ->firstOrFail();

        $this->assertEquals( 175, $history->value );
        $this->assertEquals( 175, $register->fresh()->balance );
        $this->assertEquals( $beforeCash + 100, $this->accountBalance( $cash->id ) );
        $this->assertEquals( $beforeWechat + 50, $this->accountBalance( $wechat->id ) );
        $this->assertEquals( $beforeAlipay + 25, $this->accountBalance( $alipay->id ) );

        $wechatBeforeOrder = $this->accountBalance( $wechat->id );

        $response = $this->json( 'POST', 'api/orders', [
            'customer_id' => Customer::firstOrFail()->id,
            'type' => [ 'identifier' => 'takeaway' ],
            'discount_type' => 'flat',
            'discount_percentage' => 0,
            'discount' => 0,
            'products' => [
                [
                    'name' => 'Opening Account Product',
                    'unit_name' => 'pcs',
                    'quantity' => 1,
                    'unit_price' => 80,
                    'total_price' => 80,
                    'tax_type' => 'inclusive',
                    'tax_value' => 0,
                    'discount' => 0,
                ],
            ],
            'payments' => [
                [ 'identifier' => 'wechat-payment', 'value' => 80 ],
            ],
            'register_id' => $register->id,
        ] );

        $response->assertOk()->assertJsonPath( 'status', 'success' );
        $this->assertEquals( $wechatBeforeOrder + 80, $this->accountBalance( $wechat->id ) );

        $paymentHistory = RegisterHistory::where( 'order_id', $response->json( 'data.order.id' ) )
            ->where( 'action', RegisterHistory::ACTION_ORDER_PAYMENT )
            ->firstOrFail();
        $this->assertEquals( $wechat->id, $paymentHistory->account_id );
    }

    public function test_deactivating_account_disables_linked_payment_types_and_hides_from_opening_accounts(): void
    {
        $service = app( CashRegistersService::class );
        $service->ensureDefaultRegisterAccounts();

        $alipay = TransactionAccount::where( 'system_identifier', 'alipay' )->firstOrFail();
        $paymentType = PaymentType::where( 'identifier', 'alipay-payment' )->firstOrFail();
        $paymentType->active = true;
        $paymentType->save();

        $this->assertContains( $alipay->id, $service->getOpeningAccounts()->pluck( 'id' )->all() );

        app( TransactionAccountCrud::class )->filterPutInputs( [
            'sub_category_id' => $alipay->sub_category_id,
            'active' => false,
        ], $alipay );

        $this->assertFalse( (bool) $paymentType->fresh()->active );
        $this->assertNotContains( $alipay->id, $service->getOpeningAccounts()->pluck( 'id' )->all() );
        $this->assertNotContains( $alipay->id, $service->getSelectableAccounts()->pluck( 'id' )->all() );

        $alipay->active = true;
        $alipay->save();
        $paymentType->active = true;
        $paymentType->save();
    }

    public function test_creating_payment_type_auto_registers_linked_account_for_opening(): void
    {
        $service = app( CashRegistersService::class );
        $service->ensureDefaultRegisterAccounts();

        $cash = TransactionAccount::where( 'system_identifier', 'cash' )->firstOrFail();
        $wechat = TransactionAccount::where( 'system_identifier', 'wechat' )->firstOrFail();
        $alipay = TransactionAccount::where( 'system_identifier', 'alipay' )->firstOrFail();

        ns()->option->set( 'ns_pos_registers_cash_accounts', [ $cash->id, $wechat->id, $alipay->id ] );
        PaymentType::where( 'identifier', 'new-register-payment' )->delete();
        TransactionAccount::where( 'system_identifier', 'new_register_account' )->delete();

        $account = new TransactionAccount;
        $account->name = 'New Register Account';
        $account->account = '9102';
        $account->category_identifier = 'assets';
        $account->system_identifier = 'new_register_account';
        $account->author_id = auth()->id();
        $account->active = true;
        $account->save();

        $paymentType = new PaymentType;
        $paymentType->identifier = 'new-register-payment';
        $paymentType->label = 'New Register Payment';
        $paymentType->active = true;
        $paymentType->author_id = auth()->id();
        $paymentType->accounting_account_id = $account->id;
        $paymentType->save();

        app( PaymentTypeCrud::class )->afterPost( request(), $paymentType );

        $this->assertContains( $account->id, ns()->option->get( 'ns_pos_registers_cash_accounts' ) );
        $this->assertContains( $account->id, $service->getOpeningAccounts()->pluck( 'id' )->all() );
        $this->assertEquals( $account->id, app( \App\Services\AccountingJournalService::class )
            ->paymentMapping( 'new-register-payment' )[ 0 ]->id );
    }

    public function test_register_details_report_total_and_per_account_session_balances(): void
    {
        $service = app( CashRegistersService::class );
        $service->ensureDefaultRegisterAccounts();

        $cash = TransactionAccount::where( 'system_identifier', 'cash' )->firstOrFail();
        $wechat = TransactionAccount::where( 'system_identifier', 'wechat' )->firstOrFail();
        $alipay = TransactionAccount::where( 'system_identifier', 'alipay' )->firstOrFail();

        ns()->option->set( 'ns_pos_registers_cash_accounts', [ $cash->id, $wechat->id, $alipay->id ] );
        ns()->option->set( 'ns_pos_registers_enabled', 'yes' );
        PaymentType::whereIn( 'identifier', [ 'cash-payment', 'wechat-payment', 'alipay-payment' ] )
            ->update( [ 'active' => true ] );

        $register = new Register;
        $register->name = 'Handover Balance Register';
        $register->status = Register::STATUS_CLOSED;
        $register->author_id = auth()->id();
        $register->balance = 0;
        $register->save();

        $service->openRegister( $register, 0, 'opening', [
            $cash->id => 100,
            $wechat->id => 50,
            $alipay->id => 25,
        ] );

        $register->refresh();
        $service->cashIng( $register, 10, 'cash in', $wechat->id );
        $service->cashOut( $register, 5, 'cash out', $cash->id );

        $response = $this->json( 'POST', 'api/orders', [
            'customer_id' => Customer::firstOrFail()->id,
            'type' => [ 'identifier' => 'takeaway' ],
            'discount_type' => 'flat',
            'discount_percentage' => 0,
            'discount' => 0,
            'products' => [
                [
                    'name' => 'Handover Balance Product',
                    'unit_name' => 'pcs',
                    'quantity' => 1,
                    'unit_price' => 80,
                    'total_price' => 80,
                    'tax_type' => 'inclusive',
                    'tax_value' => 0,
                    'discount' => 0,
                ],
            ],
            'payments' => [
                [ 'identifier' => 'wechat-payment', 'value' => 80 ],
            ],
            'register_id' => $register->id,
        ] );
        $response->assertOk()->assertJsonPath( 'status', 'success' );

        $details = $service->getRegisterDetails( $register->fresh() );
        $balances = collect( $details->account_balances )->keyBy( 'id' );

        $this->assertEquals( 95, $balances[ $cash->id ][ 'balance' ] );
        $this->assertEquals( 140, $balances[ $wechat->id ][ 'balance' ] );
        $this->assertEquals( 25, $balances[ $alipay->id ][ 'balance' ] );
        $this->assertEquals( 260, $details->balance );
        $this->assertEquals( 260, $balances->sum( 'balance' ) );
    }

    public function test_cash_overpayment_with_wechat_change_credits_cash_and_debits_wechat(): void
    {
        $service = app( CashRegistersService::class );
        $service->ensureDefaultRegisterAccounts();

        $cash = TransactionAccount::where( 'system_identifier', 'cash' )->firstOrFail();
        $wechat = TransactionAccount::where( 'system_identifier', 'wechat' )->firstOrFail();
        $alipay = TransactionAccount::where( 'system_identifier', 'alipay' )->firstOrFail();
        $wechatPayment = PaymentType::where( 'identifier', 'wechat-payment' )->firstOrFail();

        ns()->option->set( 'ns_pos_registers_cash_accounts', [ $cash->id, $wechat->id, $alipay->id ] );
        ns()->option->set( 'ns_pos_registers_enabled', 'yes' );
        PaymentType::whereIn( 'identifier', [ 'cash-payment', 'wechat-payment', 'alipay-payment' ] )
            ->update( [ 'active' => true ] );

        $register = new Register;
        $register->name = 'Overpayment Change Register';
        $register->status = Register::STATUS_CLOSED;
        $register->author_id = auth()->id();
        $register->balance = 0;
        $register->save();

        $service->openRegister( $register, 0, 'opening', [
            $cash->id => 200,
            $wechat->id => 200,
            $alipay->id => 200,
        ] );

        $response = $this->json( 'POST', 'api/orders', [
            'customer_id' => Customer::firstOrFail()->id,
            'type' => [ 'identifier' => 'takeaway' ],
            'discount_type' => 'flat',
            'discount_percentage' => 0,
            'discount' => 0,
            'products' => [
                [
                    'name' => 'Overpayment Change Product',
                    'unit_name' => 'pcs',
                    'quantity' => 1,
                    'unit_price' => 23,
                    'total_price' => 23,
                    'tax_type' => 'inclusive',
                    'tax_value' => 0,
                    'discount' => 0,
                ],
            ],
            'payments' => [
                [ 'identifier' => 'cash-payment', 'value' => 25 ],
            ],
            'register_id' => $register->id,
            'change_payment_type' => $wechatPayment->id,
        ] );
        $response->assertOk()->assertJsonPath( 'status', 'success' );

        $order = Order::findOrFail( $response->json( 'data.order.id' ) );
        $this->assertEquals( 25, $order->tendered );
        $this->assertEquals( 2, $order->change );
        $this->assertEquals( $wechatPayment->id, $order->change_payment_type );

        $service->saveOrderChange( $order );

        $changeHistory = RegisterHistory::where( 'order_id', $order->id )
            ->where( 'action', RegisterHistory::ACTION_ORDER_CHANGE )
            ->firstOrFail();
        $this->assertEquals( $wechat->id, $changeHistory->account_id );
        $this->assertEquals( 2, $changeHistory->value );
        $this->assertEquals( $register->store_id, $changeHistory->store_id );

        $paymentHistory = RegisterHistory::where( 'order_id', $order->id )
            ->where( 'action', RegisterHistory::ACTION_ORDER_PAYMENT )
            ->firstOrFail();
        $this->assertEquals( $register->store_id, $paymentHistory->store_id );

        $details = $service->getRegisterDetails( $register->fresh() );
        $balances = collect( $details->account_balances )->keyBy( 'id' );

        $this->assertEquals( 225, $balances[ $cash->id ][ 'balance' ] );
        $this->assertEquals( 198, $balances[ $wechat->id ][ 'balance' ] );
        $this->assertEquals( 200, $balances[ $alipay->id ][ 'balance' ] );
        $this->assertEquals( 623, $details->balance );
        $this->assertEquals( 623, $balances->sum( 'balance' ) );
    }

    private function accountBalance( int $accountId ): float
    {
        return (float) TransactionHistory::query()
            ->where( 'transaction_account_id', $accountId )
            ->where( 'status', TransactionHistory::STATUS_ACTIVE )
            ->get()
            ->sum( fn( TransactionHistory $line ): float => $line->operation === TransactionHistory::OPERATION_DEBIT
                ? (float) $line->value
                : -(float) $line->value );
    }
}
