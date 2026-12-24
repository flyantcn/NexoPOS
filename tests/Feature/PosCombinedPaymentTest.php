<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\PaymentType;
use Tests\TestCase;
use Tests\Traits\WithAuthentication;

class PosCombinedPaymentTest extends TestCase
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

        foreach ( [ OrderPayment::PAYMENT_CASH, 'bank-payment' ] as $identifier ) {
            PaymentType::firstOrCreate(
                [ 'identifier' => $identifier ],
                [
                    'label' => ucwords( str_replace( '-', ' ', $identifier ) ),
                    'active' => true,
                    'author_id' => auth()->id(),
                ]
            );
        }

        ns()->option->set( 'ns_pos_registers_enabled', 'no' );
        ns()->option->set( 'ns_orders_allow_partial', 'yes' );
        ns()->option->set( 'ns_orders_allow_incomplete', 'yes' );
    }

    protected function orderPayload( array $payments, float $discount = 0, ?string $paymentStatus = null ): array
    {
        $payload = [
            'customer_id' => Customer::firstOrFail()->id,
            'type' => [ 'identifier' => 'takeaway' ],
            'discount_type' => 'flat',
            'discount_percentage' => 0,
            'discount' => $discount,
            'products' => [
                [
                    'name' => 'Counter Product',
                    'unit_name' => 'pcs',
                    'quantity' => 1,
                    'unit_price' => 100,
                    'total_price' => 100,
                    'tax_type' => 'inclusive',
                    'tax_value' => 0,
                    'discount' => 0,
                ],
            ],
            'payments' => $payments,
        ];

        if ( $paymentStatus !== null ) {
            $payload[ 'payment_status' ] = $paymentStatus;
        }

        return $payload;
    }

    public function test_combined_cash_and_bank_payments_create_two_payment_records(): void
    {
        $response = $this->json( 'POST', 'api/orders', $this->orderPayload( [
            [ 'identifier' => OrderPayment::PAYMENT_CASH, 'value' => 40 ],
            [ 'identifier' => 'bank-payment', 'value' => 60 ],
        ] ) );

        $response->assertOk()->assertJsonPath( 'status', 'success' );

        $order = Order::findOrFail( $response->json( 'data.order.id' ) );

        $this->assertCount( 2, $order->payments );
        $this->assertEqualsCanonicalizing(
            [ OrderPayment::PAYMENT_CASH, 'bank-payment' ],
            $order->payments->pluck( 'identifier' )->toArray()
        );
        $this->assertEqualsCanonicalizing( [ 40, 60 ], $order->payments->pluck( 'value' )->toArray() );
        $this->assertEquals( Order::PAYMENT_PAID, $order->payment_status );
        $this->assertEquals( 100, $order->tendered );
        $this->assertEquals( 0, $order->change );

        $this->assertDatabaseHas( 'nexopos_orders_payments', [
            'order_id' => $order->id,
            'identifier' => OrderPayment::PAYMENT_CASH,
            'value' => 40,
        ] );
        $this->assertDatabaseHas( 'nexopos_orders_payments', [
            'order_id' => $order->id,
            'identifier' => 'bank-payment',
            'value' => 60,
        ] );
    }

    public function test_first_payment_then_full_payment_top_up_creates_one_order(): void
    {
        $ordersBefore = Order::count();

        $response = $this->json( 'POST', 'api/orders', $this->orderPayload( [
            [ 'identifier' => OrderPayment::PAYMENT_CASH, 'value' => 40 ],
            [ 'identifier' => OrderPayment::PAYMENT_CASH, 'value' => 60 ],
        ] ) );

        $response->assertOk()->assertJsonPath( 'status', 'success' );

        $order = Order::findOrFail( $response->json( 'data.order.id' ) );

        $this->assertEquals( $ordersBefore + 1, Order::count() );
        $this->assertCount( 2, $order->payments );
        $this->assertEqualsCanonicalizing( [ 40, 60 ], $order->payments->pluck( 'value' )->toArray() );
        $this->assertEquals( 100, $order->tendered );
        $this->assertEquals( 0, $order->change );
        $this->assertEquals( Order::PAYMENT_PAID, $order->payment_status );
        $this->assertEquals( 100, $order->total );
    }

    public function test_discount_in_payment_popup_submits_correct_total_and_change(): void
    {
        $response = $this->json( 'POST', 'api/orders', $this->orderPayload( [
            [ 'identifier' => OrderPayment::PAYMENT_CASH, 'value' => 50 ],
            [ 'identifier' => 'bank-payment', 'value' => 50 ],
        ], 10 ) );

        $response->assertOk()->assertJsonPath( 'status', 'success' );

        $order = Order::findOrFail( $response->json( 'data.order.id' ) );

        $this->assertEquals( 10, $order->discount );
        $this->assertEquals( 90, $order->total );
        $this->assertEquals( 100, $order->tendered );
        $this->assertEquals( 10, $order->change );
        $this->assertEquals( Order::PAYMENT_PAID, $order->payment_status );
        $this->assertCount( 2, $order->payments );
    }

    public function test_partial_unpaid_and_hold_orders_remain_supported(): void
    {
        $partial = $this->json( 'POST', 'api/orders', $this->orderPayload( [
            [ 'identifier' => OrderPayment::PAYMENT_CASH, 'value' => 30 ],
        ] ) );

        $partial->assertOk()->assertJsonPath( 'status', 'success' );
        $partialOrder = Order::findOrFail( $partial->json( 'data.order.id' ) );
        $this->assertEquals( Order::PAYMENT_PARTIALLY, $partialOrder->payment_status );
        $this->assertEquals( 30, $partialOrder->tendered );
        $this->assertEquals( -70, $partialOrder->change );

        $unpaid = $this->json( 'POST', 'api/orders', $this->orderPayload(
            [],
            0,
            Order::PAYMENT_UNPAID
        ) );

        $unpaid->assertOk()->assertJsonPath( 'status', 'success' );
        $unpaidOrder = Order::findOrFail( $unpaid->json( 'data.order.id' ) );
        $this->assertEquals( Order::PAYMENT_UNPAID, $unpaidOrder->payment_status );
        $this->assertCount( 0, $unpaidOrder->payments );

        $hold = $this->json( 'POST', 'api/orders', $this->orderPayload(
            [],
            0,
            Order::PAYMENT_HOLD
        ) );

        $hold->assertOk()->assertJsonPath( 'status', 'success' );
        $holdOrder = Order::findOrFail( $hold->json( 'data.order.id' ) );
        $this->assertEquals( Order::PAYMENT_HOLD, $holdOrder->payment_status );
        $this->assertCount( 0, $holdOrder->payments );
    }
}
