<?php

namespace Tests\Feature;

use App\Models\PaymentType;
use App\Models\Register;
use App\Models\RegisterHistory;
use App\Models\TransactionAccount;
use App\Models\TransactionHistory;
use App\Services\CashRegistersService;
use Tests\TestCase;
use Tests\Traits\WithAuthentication;

class PosRegisterClosingAccountsTest extends TestCase
{
    use WithAuthentication;

    protected function setUp(): void
    {
        parent::setUp();

        $this->attemptAuthenticate();
        ns()->option->set( 'ns_pos_registers_enabled', 'no' );
    }

    public function test_closing_register_records_per_account_counted_balances_and_reconciles_ledger(): void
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
        $register->name = 'Closing Accounts Register';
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

        $register->refresh();
        $service->cashIng( $register, 10, 'cash in', $wechat->id );
        $register->refresh();
        $service->cashOut( $register, 5, 'cash out', $cash->id );
        $register->refresh();

        $this->assertEquals( 180, $register->balance );
        $this->assertEquals( $beforeCash + 95, $this->accountBalance( $cash->id ) );
        $this->assertEquals( $beforeWechat + 60, $this->accountBalance( $wechat->id ) );
        $this->assertEquals( $beforeAlipay + 25, $this->accountBalance( $alipay->id ) );

        $result = $service->closeRegister( $register, 0, 'shift handover', [
            $cash->id => 100,
            $wechat->id => 50,
            $alipay->id => 20,
        ] );

        $history = $result[ 'data' ][ 'history' ];
        $this->assertEquals( 170, $history->value );
        $this->assertEquals( RegisterHistory::ACTION_CLOSING, $history->action );

        $snapshot = collect( json_decode( $history->account_balances, true ) )->keyBy( 'id' );
        $this->assertEquals( 100, $snapshot[ $cash->id ][ 'balance' ] );
        $this->assertEquals( 50, $snapshot[ $wechat->id ][ 'balance' ] );
        $this->assertEquals( 20, $snapshot[ $alipay->id ][ 'balance' ] );

        $this->assertEquals( $beforeCash + 100, $this->accountBalance( $cash->id ) );
        $this->assertEquals( $beforeWechat + 50, $this->accountBalance( $wechat->id ) );
        $this->assertEquals( $beforeAlipay + 20, $this->accountBalance( $alipay->id ) );
        $this->assertEquals( Register::STATUS_CLOSED, $register->fresh()->status );
        $this->assertNull( $register->fresh()->used_by );
        $this->assertEquals( 0, $register->fresh()->balance );

        $response = $this->json( 'GET', "/api/cash-registers/account-handovers/{$register->id}" );
        $response->assertOk();
        $this->assertCount( 1, $response->json() );
        $this->assertEquals( 170, $response->json( '0.value' ) );
        $this->assertCount( 3, $response->json( '0.accounts' ) );
    }

    public function test_legacy_close_without_account_balances_still_works(): void
    {
        $service = app( CashRegistersService::class );
        $service->ensureDefaultRegisterAccounts();

        $register = new Register;
        $register->name = 'Legacy Closing Register';
        $register->status = Register::STATUS_CLOSED;
        $register->author_id = auth()->id();
        $register->balance = 0;
        $register->save();

        $service->openRegister( $register, 100, 'opening' );
        $register->refresh();

        $result = $service->closeRegister( $register, 100, 'closing' );

        $this->assertEquals( 100, $result[ 'data' ][ 'history' ]->value );
        $this->assertNull( $result[ 'data' ][ 'history' ]->account_balances );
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
