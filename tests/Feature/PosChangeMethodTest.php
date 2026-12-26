<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Order;
use App\Models\PaymentType;
use App\Models\Register;
use App\Models\RegisterHistory;
use App\Services\CashRegistersService;
use Tests\TestCase;
use Tests\Traits\WithAuthentication;

class PosChangeMethodTest extends TestCase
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

    public function test_selected_change_payment_type_is_persisted_and_recorded_on_register_history(): void
    {
        $wechat = PaymentType::where( 'identifier', 'wechat-payment' )->first();
        if ( ! $wechat instanceof PaymentType ) {
            $wechat = new PaymentType;
            $wechat->identifier = 'wechat-payment';
            $wechat->label = 'WeChat';
            $wechat->active = true;
            $wechat->author_id = auth()->id();
            $wechat->save();
        }

        $register = new Register;
        $register->name = 'Change Method Register';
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
                    'name' => 'Change Method Product',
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
        $this->assertEquals( $wechat->id, $order->change_payment_type );
        $this->assertEquals( 50, $order->change );

        app( CashRegistersService::class )->saveOrderChange( $order );

        $history = RegisterHistory::where( 'order_id', $order->id )
            ->where( 'action', RegisterHistory::ACTION_ORDER_CHANGE )
            ->firstOrFail();

        $this->assertEquals( $wechat->id, $history->payment_type_id );
        $this->assertStringContainsString( $wechat->label, $history->description );
    }
}
