<?php

namespace Tests\Feature;

use App\Fields\CashRegisterCashoutFields;
use App\Fields\CashRegisterCashingFields;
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

class PosRegisterAccountsTest extends TestCase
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

    public function test_cash_accounts_setting_limits_selectable_accounts_and_cash_in_out_post_ledger_entries(): void
    {
        $cash = TransactionAccount::where( 'system_identifier', 'cash' )->firstOrFail();
        $bank = TransactionAccount::where( 'system_identifier', 'bank' )->firstOrFail();
        $clearing = TransactionAccount::where( 'system_identifier', 'payment_clearing' )->firstOrFail();

        ns()->option->set( 'ns_pos_registers_cash_accounts', [ $cash->id, $bank->id ] );

        $service = app( CashRegistersService::class );
        $selectable = $service->getSelectableAccounts()->pluck( 'id' )->all();
        $this->assertContains( $cash->id, $selectable );
        $this->assertContains( $bank->id, $selectable );
        $this->assertNotContains( $clearing->id, $selectable );

        $register = new Register;
        $register->name = 'Account Register';
        $register->status = Register::STATUS_CLOSED;
        $register->author_id = auth()->id();
        $register->balance = 0;
        $register->save();

        $service->openRegister( $register, 100, 'opening' );
        $register->refresh();

        $before = $this->accountBalance( $bank->id );

        $in = $service->cashIng( $register, 25, 'cash in', $bank->id );
        $this->assertEquals( $bank->id, $in[ 'data' ][ 'history' ]->account_id );
        $this->assertEquals( $before + 25, $this->accountBalance( $bank->id ) );
        $this->assertEquals( 125, $register->fresh()->balance );

        $out = $service->cashOut( $register, 10, 'cash out', $bank->id );
        $this->assertEquals( $bank->id, $out[ 'data' ][ 'history' ]->account_id );
        $this->assertEquals( $before + 15, $this->accountBalance( $bank->id ) );
        $this->assertEquals( 115, $register->fresh()->balance );

        $this->assertEquals( 1, TransactionHistory::query()
            ->where( 'register_history_id', $in[ 'data' ][ 'history' ]->id )
            ->where( 'transaction_account_id', $bank->id )
            ->where( 'operation', TransactionHistory::OPERATION_DEBIT )
            ->where( 'value', 25 )
            ->count() );
    }

    public function test_order_change_decreases_the_selected_change_method_account_once(): void
    {
        $cash = TransactionAccount::where( 'system_identifier', 'cash' )->firstOrFail();
        $wechat = PaymentType::where( 'identifier', 'wechat-payment' )->first();

        if ( ! $wechat instanceof PaymentType ) {
            $wechat = new PaymentType;
            $wechat->identifier = 'wechat-payment';
            $wechat->label = 'WeChat';
            $wechat->active = true;
            $wechat->author_id = auth()->id();
            $wechat->save();
        }

        $wechat->accounting_account_id = $cash->id;
        $wechat->accounting_incoming_effect = 'increase';
        $wechat->save();

        $register = new Register;
        $register->name = 'Change Account Register';
        $register->status = Register::STATUS_OPENED;
        $register->used_by = auth()->id();
        $register->author_id = auth()->id();
        $register->balance = 0;
        $register->save();

        $payload = [
            'customer_id' => Customer::firstOrFail()->id,
            'type' => [ 'identifier' => 'takeaway' ],
            'discount_type' => 'flat',
            'discount_percentage' => 0,
            'discount' => 0,
            'products' => [
                [
                    'name' => 'Account Change Product',
                    'unit_name' => 'pcs',
                    'quantity' => 1,
                    'unit_price' => 100,
                    'total_price' => 100,
                    'tax_type' => 'inclusive',
                    'tax_value' => 0,
                    'discount' => 0,
                ],
            ],
            'payments' => [
                [ 'identifier' => 'wechat-payment', 'value' => 150 ],
            ],
            'register_id' => $register->id,
            'change_payment_type' => $wechat->id,
        ];

        $response = $this->json( 'POST', 'api/orders', $payload );
        $response->assertOk()->assertJsonPath( 'status', 'success' );

        $order = Order::findOrFail( $response->json( 'data.order.id' ) );

        $service = app( CashRegistersService::class );
        $service->saveOrderChange( $order );
        $service->saveOrderChange( $order );

        $history = RegisterHistory::where( 'order_id', $order->id )
            ->where( 'action', RegisterHistory::ACTION_ORDER_CHANGE )
            ->firstOrFail();

        $this->assertEquals( $cash->id, $history->account_id );
        $changeBalance = TransactionHistory::query()
            ->where( 'register_history_id', $history->id )
            ->where( 'transaction_account_id', $cash->id )
            ->get()
            ->sum( fn( TransactionHistory $line ): float => $line->operation === TransactionHistory::OPERATION_DEBIT
                ? (float) $line->value
                : -(float) $line->value );
        $this->assertEquals( -50, $changeBalance );
        $this->assertEquals( 1, TransactionHistory::query()
            ->where( 'order_id', $order->id )
            ->where( 'register_history_id', $history->id )
            ->where( 'transaction_account_id', $cash->id )
            ->where( 'operation', TransactionHistory::OPERATION_CREDIT )
            ->where( 'value', 50 )
            ->count() );
    }

    public function test_registers_settings_and_handover_fields_expose_selectable_accounts(): void
    {
        ns()->option->set( 'ns_pos_registers_enabled', 'yes' );

        $settings = include base_path( 'app/Settings/pos/registers.php' );
        $accountSetting = collect( $settings[ 'fields' ] )->firstWhere( 'name', 'ns_pos_registers_cash_accounts' );

        $this->assertNotNull( $accountSetting );
        $this->assertEquals( 'multiselect', $accountSetting[ 'type' ] );
        $this->assertNotEmpty( $accountSetting[ 'options' ] );

        foreach ( [ CashRegisterCashingFields::class, CashRegisterCashoutFields::class ] as $fieldsClass ) {
            $accountField = collect( app( $fieldsClass )->get() )->firstWhere( 'name', 'account_id' );

            $this->assertNotNull( $accountField );
            $this->assertEquals( 'select', $accountField[ 'type' ] );
            $this->assertNotEmpty( $accountField[ 'options' ] );
            $this->assertNotNull( $accountField[ 'value' ] );
        }
    }

    private function accountBalance( int $accountId ): float
    {
        $lines = TransactionHistory::query()
            ->where( 'transaction_account_id', $accountId )
            ->where( 'status', TransactionHistory::STATUS_ACTIVE )
            ->get();

        return (float) $lines->sum( fn( TransactionHistory $line ): float => $line->operation === TransactionHistory::OPERATION_DEBIT
            ? (float) $line->value
            : -(float) $line->value );
    }
}
