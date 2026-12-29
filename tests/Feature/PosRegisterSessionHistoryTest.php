<?php

namespace Tests\Feature;

use App\Http\Controllers\Dashboard\CashRegistersController;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\OrderProductRefund;
use App\Models\PaymentType;
use App\Models\Register;
use App\Models\RegisterHistory;
use App\Models\TransactionAccount;
use App\Models\TransactionHistory;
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

        /**
         * The testing SQLite database is shared across test classes. Ensure no
         * register from a previous test is left opened for the current user.
         */
        Register::where( 'used_by', auth()->id() )
            ->where( 'status', Register::STATUS_OPENED )
            ->update( [ 'status' => Register::STATUS_CLOSED, 'used_by' => null ] );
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

    public function test_handover_details_report_expected_counted_difference_and_all_payment_methods(): void
    {
        $service = app( CashRegistersService::class );
        $service->ensureDefaultRegisterAccounts();

        $cash = TransactionAccount::where( 'system_identifier', 'cash' )->firstOrFail();
        $wechat = TransactionAccount::where( 'system_identifier', 'wechat' )->firstOrFail();
        $alipay = TransactionAccount::where( 'system_identifier', 'alipay' )->firstOrFail();
        $alipayPayment = PaymentType::where( 'identifier', 'alipay-payment' )->firstOrFail();

        ns()->option->set( 'ns_pos_registers_cash_accounts', [ $cash->id, $wechat->id, $alipay->id ] );
        PaymentType::whereIn( 'identifier', [ 'cash-payment', 'wechat-payment', 'alipay-payment' ] )
            ->update( [ 'active' => true ] );

        $register = new Register;
        $register->name = 'Handover Detail Register';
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

        $orderPayload = [
            'customer_id' => Customer::firstOrFail()->id,
            'type' => [ 'identifier' => 'takeaway' ],
            'discount_type' => 'flat',
            'discount_percentage' => 0,
            'discount' => 0,
            'register_id' => $register->id,
        ];

        $wechatOrder = $this->json( 'POST', 'api/orders', array_merge( $orderPayload, [
            'products' => [ [
                'name' => 'Wechat Product', 'unit_name' => 'pcs', 'quantity' => 1,
                'unit_price' => 30, 'total_price' => 30, 'tax_type' => 'inclusive',
                'tax_value' => 0, 'discount' => 0,
            ] ],
            'payments' => [ [ 'identifier' => 'wechat-payment', 'value' => 30 ] ],
        ] ) );
        $wechatOrder->assertOk()->assertJsonPath( 'status', 'success' );

        $cashOrder = $this->json( 'POST', 'api/orders', array_merge( $orderPayload, [
            'products' => [ [
                'name' => 'Cash Product', 'unit_name' => 'pcs', 'quantity' => 1,
                'unit_price' => 20, 'total_price' => 20, 'tax_type' => 'inclusive',
                'tax_value' => 0, 'discount' => 0,
            ] ],
            'payments' => [ [ 'identifier' => 'cash-payment', 'value' => 25 ] ],
            'change_payment_type' => $alipayPayment->id,
        ] ) );
        $cashOrder->assertOk()->assertJsonPath( 'status', 'success' );

        $service->saveOrderChange( Order::findOrFail( $cashOrder->json( 'data.order.id' ) ) );
        $register->refresh();
        $service->cashIng( $register, 10, 'top up', $wechat->id );
        $register->refresh();
        $service->cashOut( $register, 5, 'purchase', $cash->id );
        $register->refresh();

        $refund = new RegisterHistory;
        $refund->register_id = $register->id;
        $refund->action = RegisterHistory::ACTION_REFUND;
        $refund->value = 2;
        $refund->account_id = $alipay->id;
        $refund->author_id = auth()->id();
        $refund->description = 'refund';
        $refund->save();

        $service->closeRegister( $register->fresh(), 223, 'detailed handover', [
            $cash->id => 115,
            $wechat->id => 95,
            $alipay->id => 13,
        ] );

        $handovers = $service->getHandoverAccountBalances( $register->fresh() );
        $this->assertCount( 1, $handovers );
        $detail = $handovers[ 0 ];

        $this->assertEquals( 'Handover Detail Register', $detail[ 'register_name' ] );
        $this->assertNotEmpty( $detail[ 'opening' ][ 'author_name' ] );
        $this->assertNotEmpty( $detail[ 'closing' ][ 'author_name' ] );
        $this->assertEquals( 175, $detail[ 'opening' ][ 'value' ] );
        $this->assertCount( 3, $detail[ 'opening' ][ 'accounts' ] );
        $this->assertEquals( 223, $detail[ 'closing' ][ 'value' ] );
        $this->assertEquals( 'detailed handover', $detail[ 'description' ] );
        $this->assertEquals( 2, $detail[ 'order_count' ] );
        $this->assertEquals( 50, $detail[ 'sales_amount' ] );
        $this->assertEquals( 228, $detail[ 'expected_total' ] );
        $this->assertEquals( 223, $detail[ 'counted_total' ] );
        $this->assertEquals( -5, $detail[ 'difference_total' ] );

        $byAccount = collect( $detail[ 'account_summary' ] )->keyBy( 'id' );
        $this->assertEquals( 25, $byAccount[ $cash->id ][ 'received' ] );
        $this->assertEquals( 5, $byAccount[ $cash->id ][ 'cash_out' ] );
        $this->assertEquals( 120, $byAccount[ $cash->id ][ 'expected' ] );
        $this->assertEquals( 115, $byAccount[ $cash->id ][ 'counted' ] );
        $this->assertEquals( -5, $byAccount[ $cash->id ][ 'difference' ] );

        $this->assertEquals( 30, $byAccount[ $wechat->id ][ 'received' ] );
        $this->assertEquals( 10, $byAccount[ $wechat->id ][ 'cash_in' ] );
        $this->assertEquals( 90, $byAccount[ $wechat->id ][ 'expected' ] );
        $this->assertEquals( 95, $byAccount[ $wechat->id ][ 'counted' ] );
        $this->assertEquals( 5, $byAccount[ $wechat->id ][ 'difference' ] );

        $this->assertEquals( 5, $byAccount[ $alipay->id ][ 'change' ] );
        $this->assertEquals( 2, $byAccount[ $alipay->id ][ 'refund' ] );
        $this->assertEquals( 18, $byAccount[ $alipay->id ][ 'expected' ] );
        $this->assertEquals( 13, $byAccount[ $alipay->id ][ 'counted' ] );
        $this->assertEquals( -5, $byAccount[ $alipay->id ][ 'difference' ] );
        $this->assertEquals( $alipay->name, $byAccount[ $alipay->id ][ 'name' ] );

        $api = $this->json( 'GET', "/api/cash-registers/account-handovers/{$register->id}" );
        $api->assertOk();
        $this->assertEquals( -5, $api->json( '0.difference_total' ) );
        $this->assertEquals( 2, $api->json( '0.order_count' ) );
        $this->assertTrue( app( CashRegistersController::class )->getSessionHistory( $register->fresh() )[ 'is_read_only' ] );
    }

    private function configureRefundAccounts(): array
    {
        $service = app( CashRegistersService::class );
        $service->ensureDefaultRegisterAccounts();

        $cash = TransactionAccount::where( 'system_identifier', 'cash' )->firstOrFail();
        $wechat = TransactionAccount::where( 'system_identifier', 'wechat' )->firstOrFail();
        $alipay = TransactionAccount::where( 'system_identifier', 'alipay' )->firstOrFail();

        ns()->option->set( 'ns_pos_registers_cash_accounts', [ $cash->id, $wechat->id, $alipay->id ] );
        PaymentType::whereIn( 'identifier', [ 'cash-payment', 'wechat-payment', 'alipay-payment', 'account-payment' ] )
            ->update( [ 'active' => true ] );

        return [ $cash, $wechat, $alipay ];
    }

    private function openRefundRegister( string $name, array $balances ): Register
    {
        $service = app( CashRegistersService::class );
        $register = new Register;
        $register->name = $name;
        $register->status = Register::STATUS_CLOSED;
        $register->author_id = auth()->id();
        $register->balance = 0;
        $register->save();

        $service->openRegister( $register, 0, 'open shift', $balances );

        return $register->fresh();
    }

    private function createRefundableOrder( Register $register, float $amount, ?array $payments = null, ?int $changePaymentTypeId = null ): Order
    {
        $payload = [
            'customer_id' => Customer::firstOrFail()->id,
            'type' => [ 'identifier' => 'takeaway' ],
            'discount_type' => 'flat',
            'discount_percentage' => 0,
            'discount' => 0,
            'products' => [ [
                'name' => 'Refundable Product', 'unit_name' => 'pcs', 'quantity' => 1,
                'unit_price' => $amount, 'total_price' => $amount, 'tax_type' => 'inclusive',
                'tax_value' => 0, 'discount' => 0,
            ] ],
            'payments' => $payments ?? [ [ 'identifier' => 'cash-payment', 'value' => $amount ] ],
            'register_id' => $register->id,
        ];

        if ( $changePaymentTypeId !== null ) {
            $payload[ 'change_payment_type' ] = $changePaymentTypeId;
        }

        $response = $this->json( 'POST', 'api/orders', $payload );
        $response->assertOk()->assertJsonPath( 'status', 'success' );

        return Order::findOrFail( $response->json( 'data.order.id' ) );
    }

    private function submitRefund( Order $order, string $method, float $quantity, float $unitPrice ): array
    {
        $product = $order->products()->firstOrFail();

        $response = $this->json( 'POST', "/api/orders/{$order->id}/refund", [
            'products' => [ [
                'id' => $product->id,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'condition' => OrderProductRefund::CONDITION_UNSPOILED,
                'description' => 'Returned from tests',
            ] ],
            'total' => round( $quantity * $unitPrice, 2 ),
            'payment' => [ 'identifier' => $method ],
            'refund_shipping' => false,
        ] );
        $response->assertOk()->assertJsonPath( 'status', 'success' );

        return $response->json( 'data.orderRefund' );
    }

    public function test_in_shift_refund_records_action_refund_for_all_payment_methods(): void
    {
        [ $cash, $wechat, $alipay ] = $this->configureRefundAccounts();
        $register = $this->openRefundRegister( 'Refund Methods Register', [
            $cash->id => 100, $wechat->id => 50, $alipay->id => 25,
        ] );

        $cases = [
            [ 'cash-payment', $cash, 10 ],
            [ 'wechat-payment', $wechat, 20 ],
            [ 'alipay-payment', $alipay, 30 ],
        ];

        foreach ( $cases as [ $identifier, $account, $amount ] ) {
            $order = $this->createRefundableOrder( $register, $amount, [
                [ 'identifier' => $identifier, 'value' => $amount ],
            ] );
            $refund = $this->submitRefund( $order, $identifier, 1, $amount );

            $history = RegisterHistory::where( 'action', RegisterHistory::ACTION_REFUND )
                ->where( 'order_id', $order->id )
                ->firstOrFail();

            $this->assertEquals( $register->id, $history->register_id );
            $this->assertEquals( $amount, (float) $history->value );
            $this->assertEquals( $account->id, (int) $history->account_id );
            $this->assertEquals( PaymentType::where( 'identifier', $identifier )->firstOrFail()->id, (int) $history->payment_type_id );
            $this->assertEquals( $refund[ 'author_id' ], (int) $history->author_id );
            $this->assertStringContainsString( $order->code, $history->description );
            $this->assertStringContainsString( PaymentType::where( 'identifier', $identifier )->firstOrFail()->label, $history->description );

            $credit = TransactionHistory::where( 'order_refund_id', $refund[ 'id' ] )
                ->where( 'transaction_account_id', $account->id )
                ->where( 'operation', TransactionHistory::OPERATION_CREDIT )
                ->sum( 'value' );
            $this->assertEquals( $amount, (float) $credit, 'postRefund must credit the payment account only once' );
        }

        $register->refresh();
        $this->assertEquals( 175, (float) $register->balance );

        app( CashRegistersService::class )->closeRegister( $register->fresh(), 175, 'refund handover', [
            $cash->id => 100, $wechat->id => 50, $alipay->id => 25,
        ] );

        $handovers = app( CashRegistersService::class )->getHandoverAccountBalances( $register->fresh() );
        $this->assertCount( 1, $handovers );
        $byAccount = collect( $handovers[ 0 ][ 'account_summary' ] )->keyBy( 'id' );

        $this->assertEquals( 10, $byAccount[ $cash->id ][ 'refund' ] );
        $this->assertEquals( 20, $byAccount[ $wechat->id ][ 'refund' ] );
        $this->assertEquals( 30, $byAccount[ $alipay->id ][ 'refund' ] );
        $this->assertEquals( 100, $byAccount[ $cash->id ][ 'expected' ] );
        $this->assertEquals( 50, $byAccount[ $wechat->id ][ 'expected' ] );
        $this->assertEquals( 25, $byAccount[ $alipay->id ][ 'expected' ] );
        $this->assertEquals( 0, $handovers[ 0 ][ 'difference_total' ] );

        $session = app( CashRegistersController::class )->getSessionHistory( $register->fresh() );
        $sessionAccounts = collect( $session[ 'account_summary' ] )->keyBy( 'id' );
        $this->assertEquals( 10, $sessionAccounts[ $cash->id ][ 'refund' ] );
        $this->assertEquals( 20, $sessionAccounts[ $wechat->id ][ 'refund' ] );
        $this->assertEquals( 30, $sessionAccounts[ $alipay->id ][ 'refund' ] );
    }

    public function test_partial_refund_records_only_refunded_amount(): void
    {
        [ $cash, $wechat, $alipay ] = $this->configureRefundAccounts();
        $register = $this->openRefundRegister( 'Partial Refund Register', [
            $cash->id => 100, $wechat->id => 50, $alipay->id => 25,
        ] );

        $order = $this->createRefundableOrder( $register, 20 );
        $this->submitRefund( $order, 'cash-payment', 1, 5 );

        $refunds = RegisterHistory::where( 'action', RegisterHistory::ACTION_REFUND )
            ->where( 'register_id', $register->id )
            ->where( 'order_id', $order->id )
            ->get();
        $this->assertCount( 1, $refunds );
        $this->assertEquals( 5, (float) $refunds->first()->value );
        $this->assertEquals( $cash->id, (int) $refunds->first()->account_id );
        $this->assertEquals( 190, (float) $register->fresh()->balance );

        app( CashRegistersService::class )->closeRegister( $register->fresh(), 190, 'partial refund handover', [
            $cash->id => 115, $wechat->id => 50, $alipay->id => 25,
        ] );

        $handover = app( CashRegistersService::class )->getHandoverAccountBalances( $register->fresh() )[ 0 ];
        $this->assertEquals( 5, collect( $handover[ 'account_summary' ] )->firstWhere( 'id', $cash->id )[ 'refund' ] );
        $this->assertEquals( 0, $handover[ 'difference_total' ] );
    }

    public function test_multi_payment_order_refund_follows_selected_refund_method(): void
    {
        [ $cash, $wechat, $alipay ] = $this->configureRefundAccounts();
        $register = $this->openRefundRegister( 'Multi Payment Refund Register', [
            $cash->id => 100, $wechat->id => 50, $alipay->id => 25,
        ] );

        $order = $this->createRefundableOrder( $register, 30, [
            [ 'identifier' => 'cash-payment', 'value' => 15 ],
            [ 'identifier' => 'wechat-payment', 'value' => 15 ],
        ] );
        $this->submitRefund( $order, 'alipay-payment', 1, 10 );

        $refund = RegisterHistory::where( 'action', RegisterHistory::ACTION_REFUND )
            ->where( 'register_id', $register->id )
            ->where( 'order_id', $order->id )
            ->firstOrFail();
        $this->assertEquals( 10, (float) $refund->value );
        $this->assertEquals( $alipay->id, (int) $refund->account_id );
        $this->assertNull( $refund->payment_id );
    }

    public function test_customer_account_refund_does_not_write_register_history(): void
    {
        [ $cash, $wechat, $alipay ] = $this->configureRefundAccounts();
        $register = $this->openRefundRegister( 'Account Refund Register', [
            $cash->id => 100, $wechat->id => 50, $alipay->id => 25,
        ] );

        $order = $this->createRefundableOrder( $register, 10 );
        $this->submitRefund( $order, OrderPayment::PAYMENT_ACCOUNT, 1, 10 );

        $this->assertEquals( 0, RegisterHistory::where( 'action', RegisterHistory::ACTION_REFUND )
            ->where( 'register_id', $register->id )
            ->where( 'order_id', $order->id )
            ->count() );
        $this->assertEquals( 185, (float) $register->fresh()->balance );
    }

    public function test_refund_without_opened_register_does_not_write_register_history(): void
    {
        [ $cash, $wechat, $alipay ] = $this->configureRefundAccounts();
        $register = $this->openRefundRegister( 'Closed Refund Register', [
            $cash->id => 100, $wechat->id => 50, $alipay->id => 25,
        ] );

        $order = $this->createRefundableOrder( $register, 10 );
        app( CashRegistersService::class )->closeRegister( $register->fresh(), 185, 'shift end', [
            $cash->id => 110, $wechat->id => 50, $alipay->id => 25,
        ] );

        $this->submitRefund( $order, 'cash-payment', 1, 10 );

        $this->assertEquals( 0, RegisterHistory::where( 'action', RegisterHistory::ACTION_REFUND )
            ->where( 'register_id', $register->id )
            ->where( 'order_id', $order->id )
            ->count() );
    }

    public function test_cross_shift_refund_is_attributed_only_to_the_refund_shift(): void
    {
        [ $cash, $wechat, $alipay ] = $this->configureRefundAccounts();
        $service = app( CashRegistersService::class );
        $register = $this->openRefundRegister( 'Cross Shift Refund Register', [
            $cash->id => 100, $wechat->id => 50, $alipay->id => 25,
        ] );

        $order = $this->createRefundableOrder( $register, 10 );
        $service->closeRegister( $register->fresh(), 185, 'shift A end', [
            $cash->id => 110, $wechat->id => 50, $alipay->id => 25,
        ] );

        $service->openRegister( $register->fresh(), 0, 'shift B open', [
            $cash->id => 110, $wechat->id => 50, $alipay->id => 25,
        ] );
        $register->refresh();

        $this->submitRefund( $order, 'cash-payment', 1, 10 );
        $this->assertEquals( 175, (float) $register->fresh()->balance );

        $service->closeRegister( $register->fresh(), 175, 'shift B end', [
            $cash->id => 100, $wechat->id => 50, $alipay->id => 25,
        ] );

        $handovers = $service->getHandoverAccountBalances( $register->fresh() );
        $this->assertCount( 2, $handovers );

        $shiftB = collect( $handovers[ 0 ][ 'account_summary' ] )->keyBy( 'id' );
        $this->assertEquals( 10, $shiftB[ $cash->id ][ 'refund' ] );
        $this->assertEquals( 100, $shiftB[ $cash->id ][ 'expected' ] );
        $this->assertEquals( 0, $handovers[ 0 ][ 'difference_total' ] );

        $shiftA = collect( $handovers[ 1 ][ 'account_summary' ] )->keyBy( 'id' );
        $this->assertEquals( 0, $shiftA[ $cash->id ][ 'refund' ] );
        $this->assertEquals( 0, $handovers[ 1 ][ 'difference_total' ] );

        $session = app( CashRegistersController::class )->getSessionHistory( $register->fresh() );
        $sessionAccounts = collect( $session[ 'account_summary' ] )->keyBy( 'id' );
        $this->assertEquals( 10, $sessionAccounts[ $cash->id ][ 'refund' ] );
    }

    public function test_cross_account_wechat_change_keeps_cash_intact_and_total_matches_account_sum(): void
    {
        [ $cash, $wechat, $alipay ] = $this->configureRefundAccounts();
        $wechatPayment = PaymentType::where( 'identifier', 'wechat-payment' )->firstOrFail();
        $service = app( CashRegistersService::class );
        $register = $this->openRefundRegister( 'Cross Account Change Register', [
            $cash->id => 200, $wechat->id => 250, $alipay->id => 300,
        ] );

        $order = $this->createRefundableOrder(
            $register,
            7.5,
            [ [ 'identifier' => 'cash-payment', 'value' => 50 ] ],
            $wechatPayment->id
        );
        $service->saveOrderChange( $order );

        $this->assertEquals( $wechatPayment->id, $order->change_payment_type );
        $this->assertEquals( 42.5, (float) $order->change );

        $changeRow = RegisterHistory::where( 'order_id', $order->id )
            ->where( 'action', RegisterHistory::ACTION_ORDER_CHANGE )
            ->firstOrFail();
        $this->assertEquals( $wechatPayment->id, (int) $changeRow->payment_type_id );
        $this->assertEquals( $wechat->id, (int) $changeRow->account_id );
        $this->assertEquals( 42.5, (float) $changeRow->value );

        $history = app( CashRegistersController::class )->getSessionHistory( $register->fresh() );
        $byAccount = collect( $history[ 'account_summary' ] )->keyBy( 'id' );
        $this->assertEquals( 50, $byAccount[ $cash->id ][ 'received' ] );
        $this->assertEquals( 0, $byAccount[ $cash->id ][ 'change' ] );
        $this->assertEquals( 250, $byAccount[ $cash->id ][ 'on_hand' ] );
        $this->assertEquals( 42.5, $byAccount[ $wechat->id ][ 'change' ] );
        $this->assertEquals( 207.5, $byAccount[ $wechat->id ][ 'on_hand' ] );
        $this->assertEquals( 300, $byAccount[ $alipay->id ][ 'on_hand' ] );
        $this->assertEquals( 757.5, collect( $history[ 'summary' ] )->firstWhere( 'label', __( 'On Hand' ) )[ 'value' ] );
        $this->assertEquals( 757.5, collect( $history[ 'account_summary' ] )->sum( 'on_hand' ) );
        $this->assertEquals( 7.5, $history[ 'sales_amount' ] );
        $this->assertEquals( 1, $history[ 'order_count' ] );
        $this->assertEquals( 42.5, $history[ 'total_out' ] );

        $details = $service->getRegisterDetails( $register->fresh() );
        $this->assertEquals( 757.5, (float) $details->balance );
        $ledgerBalances = collect( $details->account_balances )->keyBy( 'id' );
        $this->assertEquals( 250, $ledgerBalances[ $cash->id ][ 'balance' ] );
        $this->assertEquals( 207.5, $ledgerBalances[ $wechat->id ][ 'balance' ] );
        $this->assertEquals( 300, $ledgerBalances[ $alipay->id ][ 'balance' ] );
        $this->assertEquals( 757.5, collect( $details->account_balances )->sum( 'balance' ) );

        $service->closeRegister( $register->fresh(), 757.5, 'cross account change handover', [
            $cash->id => 250, $wechat->id => 207.5, $alipay->id => 300,
        ] );
        $handover = $service->getHandoverAccountBalances( $register->fresh() )[ 0 ];
        $this->assertEquals( 7.5, $handover[ 'sales_amount' ] );
        $this->assertEquals( 757.5, $handover[ 'expected_total' ] );
        $this->assertEquals( 757.5, $handover[ 'counted_total' ] );
        $this->assertEquals( 0, $handover[ 'difference_total' ] );

        $closedHistory = app( CashRegistersController::class )->getSessionHistory( $register->fresh() );
        $this->assertTrue( $closedHistory[ 'is_read_only' ] );
        $this->assertEquals( 7.5, $closedHistory[ 'sales_amount' ] );
        $this->assertEquals( 1, $closedHistory[ 'order_count' ] );
        $this->assertEquals( 42.5, $closedHistory[ 'total_out' ] );
        $this->assertEquals( 757.5, collect( $closedHistory[ 'account_summary' ] )->sum( 'on_hand' ) );
    }

    public function test_same_account_and_combined_payments_change_consistency(): void
    {
        [ $cash, $wechat, $alipay ] = $this->configureRefundAccounts();
        $alipayPayment = PaymentType::where( 'identifier', 'alipay-payment' )->firstOrFail();
        $service = app( CashRegistersService::class );
        $register = $this->openRefundRegister( 'Same And Combined Change Register', [
            $cash->id => 200, $wechat->id => 250, $alipay->id => 300,
        ] );

        $sameAccountOrder = $this->createRefundableOrder(
            $register,
            7.5,
            [ [ 'identifier' => 'cash-payment', 'value' => 50 ] ],
            PaymentType::where( 'identifier', 'cash-payment' )->firstOrFail()->id
        );
        $service->saveOrderChange( $sameAccountOrder );

        $history = app( CashRegistersController::class )->getSessionHistory( $register->fresh() );
        $byAccount = collect( $history[ 'account_summary' ] )->keyBy( 'id' );
        $this->assertEquals( 207.5, $byAccount[ $cash->id ][ 'on_hand' ] );
        $this->assertEquals( 250, $byAccount[ $wechat->id ][ 'on_hand' ] );
        $this->assertEquals( 300, $byAccount[ $alipay->id ][ 'on_hand' ] );
        $this->assertEquals( 757.5, collect( $history[ 'account_summary' ] )->sum( 'on_hand' ) );

        $combinedOrder = $this->createRefundableOrder(
            $register,
            7.5,
            [
                [ 'identifier' => 'cash-payment', 'value' => 20 ],
                [ 'identifier' => 'wechat-payment', 'value' => 30 ],
            ],
            $alipayPayment->id
        );
        $service->saveOrderChange( $combinedOrder );

        $history = app( CashRegistersController::class )->getSessionHistory( $register->fresh() );
        $byAccount = collect( $history[ 'account_summary' ] )->keyBy( 'id' );
        $this->assertEquals( 227.5, $byAccount[ $cash->id ][ 'on_hand' ] );
        $this->assertEquals( 280, $byAccount[ $wechat->id ][ 'on_hand' ] );
        $this->assertEquals( 257.5, $byAccount[ $alipay->id ][ 'on_hand' ] );
        $this->assertEquals( 765, collect( $history[ 'account_summary' ] )->sum( 'on_hand' ) );
        $this->assertEquals( 765, collect( $history[ 'summary' ] )->firstWhere( 'label', __( 'On Hand' ) )[ 'value' ] );
    }

    public function test_get_register_returns_cashier_username_for_used_by(): void
    {
        $register = new Register;
        $register->name = 'Cashier Display Register';
        $register->status = Register::STATUS_CLOSED;
        $register->author_id = auth()->id();
        $register->used_by = auth()->id();
        $register->balance = 0;
        $register->save();

        $response = $this->withHeader( 'Accept', 'application/json' )
            ->get( '/api/cash-registers/' . $register->id )
            ->assertOk();

        $this->assertEquals( auth()->id(), $response->json( 'used_by' ) );
        $this->assertEquals( auth()->user()->username, $response->json( 'cashier.username' ) );
    }
}
