<?php

namespace Tests\Feature;

use App\Http\Controllers\Dashboard\CashRegistersController;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Order;
use App\Models\PaymentType;
use App\Models\Register;
use App\Models\RegisterHistory;
use App\Models\TransactionAccount;
use App\Services\CashRegistersService;
use Tests\TestCase;
use Tests\Traits\WithAuthentication;

class PosRegisterSessionHistoryTest extends TestCase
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

        ns()->option->set( 'ns_pos_registers_enabled', 'yes' );
    }

    public function test_session_history_reports_per_account_totals_names_and_overpayment_adjustment(): void
    {
        $service = app( CashRegistersService::class );
        $service->ensureDefaultRegisterAccounts();

        $cash = TransactionAccount::where( 'system_identifier', 'cash' )->firstOrFail();
        $wechat = TransactionAccount::where( 'system_identifier', 'wechat' )->firstOrFail();
        $alipay = TransactionAccount::where( 'system_identifier', 'alipay' )->firstOrFail();
        $wechatPayment = PaymentType::where( 'identifier', 'wechat-payment' )->firstOrFail();

        ns()->option->set( 'ns_pos_registers_cash_accounts', [ $cash->id, $wechat->id, $alipay->id ] );
        PaymentType::whereIn( 'identifier', [ 'cash-payment', 'wechat-payment', 'alipay-payment' ] )
            ->update( [ 'active' => true ] );

        $register = new Register;
        $register->name = 'Session History Register';
        $register->status = Register::STATUS_CLOSED;
        $register->author_id = auth()->id();
        $register->balance = 0;
        $register->save();

        $service->openRegister( $register, 0, 'open shift', [
            $cash->id => 200,
            $wechat->id => 200,
            $alipay->id => 200,
        ] );
        $register->refresh();

        $response = $this->json( 'POST', 'api/orders', [
            'customer_id' => Customer::firstOrFail()->id,
            'type' => [ 'identifier' => 'takeaway' ],
            'discount_type' => 'flat',
            'discount_percentage' => 0,
            'discount' => 0,
            'products' => [
                [
                    'name' => 'Session History Product',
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
        $service->saveOrderChange( $order );
        $service->cashOut( $register->fresh(), 5, 'purchase', $cash->id );

        $history = app( CashRegistersController::class )->getSessionHistory( $register->fresh() );
        $byAccountId = collect( $history[ 'account_summary' ] )->keyBy( 'id' );

        $this->assertEquals( 25, $byAccountId[ $cash->id ][ 'received' ] );
        $this->assertEquals( 5, $byAccountId[ $cash->id ][ 'cash_out' ] );
        $this->assertEquals( 220, $byAccountId[ $cash->id ][ 'on_hand' ] );
        $this->assertEquals( 2, $byAccountId[ $wechat->id ][ 'change' ] );
        $this->assertEquals( 198, $byAccountId[ $wechat->id ][ 'on_hand' ] );
        $this->assertEquals( 200, $byAccountId[ $alipay->id ][ 'on_hand' ] );
        $this->assertEquals( 618, collect( $history[ 'summary' ] )->firstWhere( 'label', __( 'On Hand' ) )[ 'value' ] );

        $rows = collect( $history[ 'history' ] );
        $this->assertGreaterThan( 0, $rows->where( 'action', RegisterHistory::ACTION_ORDER_PAYMENT )->count() );
        $this->assertGreaterThan( 0, $rows->where( 'action', RegisterHistory::ACTION_ORDER_CHANGE )->count() );

        $rows->whereIn( 'action', [
            RegisterHistory::ACTION_ORDER_PAYMENT,
            RegisterHistory::ACTION_ORDER_CHANGE,
            RegisterHistory::ACTION_CASHOUT,
            'register-order-overpayment',
        ] )->each( function ( $row ) {
            $this->assertNotEmpty( $row[ 'account_name' ], 'account_name is present for ' . $row[ 'action' ] );
        } );

        $this->assertEquals( $order->code, $rows->firstWhere( 'action', RegisterHistory::ACTION_ORDER_PAYMENT )[ 'order_code' ] );
        $this->assertNotEmpty( $rows->firstWhere( 'action', RegisterHistory::ACTION_ORDER_PAYMENT )[ 'action_label' ] );
        $this->assertNotEmpty( $rows->firstWhere( 'action', RegisterHistory::ACTION_ORDER_PAYMENT )[ 'created_at' ] );

        $overpayment = $rows->firstWhere( 'action', 'register-order-overpayment' );
        $this->assertNotNull( $overpayment );
        $this->assertEquals( $cash->name, $overpayment[ 'account_name' ] );
        $this->assertEquals( 2, $overpayment[ 'value' ] );
        $this->assertEquals( $order->code, $overpayment[ 'order_code' ] );
    }

    public function test_closed_register_history_is_readable_with_final_balances_and_handover_metadata(): void
    {
        $service = app( CashRegistersService::class );
        $service->ensureDefaultRegisterAccounts();

        $cash = TransactionAccount::where( 'system_identifier', 'cash' )->firstOrFail();
        $wechat = TransactionAccount::where( 'system_identifier', 'wechat' )->firstOrFail();
        $alipay = TransactionAccount::where( 'system_identifier', 'alipay' )->firstOrFail();

        ns()->option->set( 'ns_pos_registers_cash_accounts', [ $cash->id, $wechat->id, $alipay->id ] );

        $register = new Register;
        $register->name = 'Closed History Register';
        $register->status = Register::STATUS_CLOSED;
        $register->author_id = auth()->id();
        $register->balance = 0;
        $register->save();

        $service->openRegister( $register, 0, 'open shift', [
            $cash->id => 100,
            $wechat->id => 50,
            $alipay->id => 25,
        ] );
        $register->refresh();

        $service->closeRegister( $register, 175, 'end of shift', [
            $cash->id => 90,
            $wechat->id => 55,
            $alipay->id => 30,
        ] );

        $history = app( CashRegistersController::class )->getSessionHistory( $register->fresh() );

        $this->assertTrue( $history[ 'is_read_only' ] );
        $this->assertNotEmpty( $history[ 'history' ] );

        $balances = collect( $history[ 'current_account_balances' ] )->keyBy( 'id' );
        $this->assertEquals( 90, $balances[ $cash->id ][ 'balance' ] );
        $this->assertEquals( 55, $balances[ $wechat->id ][ 'balance' ] );
        $this->assertEquals( 30, $balances[ $alipay->id ][ 'balance' ] );

        $handovers = $service->getHandoverAccountBalances( $register->fresh() );
        $this->assertNotEmpty( $handovers );
        $this->assertEquals( 'end of shift', $handovers[ 0 ][ 'description' ] );
        $this->assertNotEmpty( $handovers[ 0 ][ 'author_name' ] );
    }
}
