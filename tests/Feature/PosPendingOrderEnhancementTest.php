<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\OrderProductRefund;
use App\Models\OrderRefund;
use App\Models\PaymentType;
use App\Models\Product;
use App\Models\ProductHistory;
use App\Models\Register;
use App\Models\TransactionAccount;
use App\Services\ProductService;
use Tests\TestCase;
use Tests\Traits\WithAuthentication;

class PosPendingOrderEnhancementTest extends TestCase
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

        PaymentType::firstOrCreate(
            [ 'identifier' => OrderPayment::PAYMENT_CASH ],
            [
                'label' => 'Cash',
                'active' => true,
                'author_id' => auth()->id(),
            ]
        );

        ns()->option->set( 'ns_pos_registers_enabled', 'no' );
        ns()->option->set( 'ns_orders_allow_partial', 'yes' );
        ns()->option->set( 'ns_orders_allow_incomplete', 'yes' );
        ns()->option->set( 'ns_pos_allow_negative_stock', 'no' );
    }

    protected function orderPayload( array $payments = [], ?string $paymentStatus = Order::PAYMENT_HOLD, float $discount = 0 ): array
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

    protected function createOrder( array $payments = [], ?string $paymentStatus = Order::PAYMENT_HOLD, float $discount = 0 ): Order
    {
        $response = $this->json( 'POST', 'api/orders', $this->orderPayload( $payments, $paymentStatus, $discount ) );
        $response->assertOk()->assertJsonPath( 'status', 'success' );

        return Order::findOrFail( $response->json( 'data.order.id' ) );
    }

    public function test_partial_put_with_only_details_is_rejected_without_damaging_order(): void
    {
        $order = $this->createOrder();
        $ordersCount = Order::count();

        $response = $this->json( 'PUT', 'api/orders/' . $order->id, [ 'title' => 'Should Not Apply' ] );
        $this->assertTrue( $response->isClientError() || $response->isServerError() );

        $order->refresh();

        $this->assertNull( $order->title );
        $this->assertEquals( Order::PAYMENT_HOLD, $order->payment_status );
        $this->assertEquals( 100, $order->total );
        $this->assertCount( 1, $order->products );
        $this->assertCount( 0, $order->payments );
        $this->assertEquals( $ordersCount, Order::count() );
    }

    public function test_patch_details_updates_title_and_note_without_affecting_order_data(): void
    {
        $order = $this->createOrder( [], Order::PAYMENT_HOLD, 10 );

        $this->json( 'PATCH', 'api/orders/' . $order->id, [
            'title' => 'Table 12',
            'note' => 'No onions',
        ] )
            ->assertOk()
            ->assertJsonPath( 'status', 'success' );

        $order->refresh();
        $this->assertEquals( 'Table 12', $order->title );
        $this->assertEquals( 'No onions', $order->note );
        $this->assertEquals( 10, $order->discount );
        $this->assertEquals( 90, $order->total );
        $this->assertEquals( Order::PAYMENT_HOLD, $order->payment_status );
        $this->assertCount( 1, $order->products );
        $this->assertCount( 0, $order->payments );

        $this->json( 'PATCH', 'api/orders/' . $order->id, [ 'note' => 'Extra spicy' ] )
            ->assertOk()
            ->assertJsonPath( 'status', 'success' );

        $order->refresh();
        $this->assertEquals( 'Table 12', $order->title );
        $this->assertEquals( 'Extra spicy', $order->note );
        $this->assertEquals( 90, $order->total );
    }

    public function test_patch_discount_recomputes_total_and_rejects_invalid_or_paid_orders(): void
    {
        $order = $this->createOrder();

        $this->json( 'PATCH', 'api/orders/' . $order->id . '/discount', [
            'discount_type' => 'flat',
            'discount' => 20,
            'discount_percentage' => 0,
        ] )
            ->assertOk()
            ->assertJsonPath( 'status', 'success' );

        $order->refresh();
        $this->assertEquals( 'flat', $order->discount_type );
        $this->assertEquals( 20, $order->discount );
        $this->assertEquals( 80, $order->total );
        $this->assertEquals( Order::PAYMENT_HOLD, $order->payment_status );

        $this->json( 'PATCH', 'api/orders/' . $order->id . '/discount', [
            'discount_type' => 'percentage',
            'discount' => 0,
            'discount_percentage' => 10,
        ] )
            ->assertOk()
            ->assertJsonPath( 'status', 'success' );

        $order->refresh();
        $this->assertEquals( 10, $order->discount );
        $this->assertEquals( 90, $order->total );

        $this->json( 'PATCH', 'api/orders/' . $order->id . '/discount', [
            'discount_type' => 'flat',
            'discount' => 999,
            'discount_percentage' => 0,
        ] )->assertStatus( 403 );

        $this->json( 'PATCH', 'api/orders/' . $order->id . '/discount', [
            'discount_type' => 'flat',
            'discount' => -5,
            'discount_percentage' => 0,
        ] )->assertStatus( 403 );

        $this->json( 'PATCH', 'api/orders/' . $order->id . '/discount', [
            'discount_type' => 'percentage',
            'discount' => 0,
            'discount_percentage' => 150,
        ] )->assertStatus( 403 );

        $order->refresh();
        $this->assertEquals( 10, $order->discount );
        $this->assertEquals( 90, $order->total );

        $unpaid = $this->createOrder( [], Order::PAYMENT_UNPAID );
        $this->json( 'PATCH', 'api/orders/' . $unpaid->id . '/discount', [
            'discount_type' => 'flat',
            'discount' => 10,
            'discount_percentage' => 0,
        ] )->assertStatus( 403 );
    }

    public function test_add_product_to_hold_order_recomputes_total_and_checks_stock(): void
    {
        $product = Product::withStockEnabled()->notGrouped()->with( 'unit_quantities' )->firstOrFail();
        $unitQuantity = $product->unit_quantities->firstOrFail();
        $originalQuantity = (float) $unitQuantity->quantity;
        $productService = app( ProductService::class );
        $productService->setQuantity( $product->id, $unitQuantity->unit_id, 10 );

        try {
            $order = $this->createOrder();
            $productPayload = [
                'product_id' => $product->id,
                'unit_quantity_id' => $unitQuantity->id,
                'unit_id' => $unitQuantity->unit_id,
                'unit_name' => $unitQuantity->unit->name,
                'name' => $product->name,
                'mode' => 'normal',
                'quantity' => 2,
                'unit_price' => 10,
                'total_price' => 20,
                'discount_type' => 'none',
                'discount_percentage' => 0,
                'tax_type' => 'disabled',
                'tax_group_id' => 0,
                'tax_value' => 0,
            ];

            $this->json( 'POST', 'api/orders/' . $order->id . '/products', [ 'products' => [ $productPayload ] ] )
                ->assertOk()
                ->assertJsonPath( 'status', 'success' );

            $order->refresh();
            $this->assertCount( 2, $order->products );
            $this->assertEquals( 120, $order->total );
            $this->assertEquals( 10, $productService->getQuantity( $product->id, $unitQuantity->unit_id ) );
            $this->assertEquals( 0, ProductHistory::where( 'order_id', $order->id )->count() );

            $productPayload[ 'quantity' ] = 999;
            $productPayload[ 'total_price' ] = 9990;

            $this->json( 'POST', 'api/orders/' . $order->id . '/products', [ 'products' => [ $productPayload ] ] )
                ->assertStatus( 500 );

            $order->refresh();
            $this->assertCount( 2, $order->products );
            $this->assertEquals( 120, $order->total );
        } finally {
            $productService->setQuantity( $product->id, $unitQuantity->unit_id, $originalQuantity );
        }
    }

    public function test_hold_order_edit_then_restore_and_payment_keeps_same_order_id(): void
    {
        $ordersCount = Order::count();
        $order = $this->createOrder();

        $this->json( 'PATCH', 'api/orders/' . $order->id, [
            'title' => 'Edited Hold',
            'note' => 'Keep this note',
        ] )->assertOk();

        $this->json( 'PATCH', 'api/orders/' . $order->id . '/discount', [
            'discount_type' => 'flat',
            'discount' => 10,
            'discount_percentage' => 0,
        ] )->assertOk();

        $orderId = $order->id;
        $order->refresh();

        /**
         * POS.loadOrder() sends existing order products with their id,
         * so the subsequent PUT updates the same order rather than replacing it.
         */
        $existingProducts = $order->products->map( fn( $product ) => [
            'id' => $product->id,
            'name' => $product->name,
            'unit_name' => $product->unit_name,
            'quantity' => $product->quantity,
            'unit_price' => $product->unit_price,
            'total_price' => $product->total_price,
            'tax_type' => $product->tax_type,
            'tax_value' => $product->tax_value,
            'discount' => 0,
        ] )->toArray();

        $this->json( 'PUT', 'api/orders/' . $orderId, array_merge( $this->orderPayload( [
            [ 'identifier' => OrderPayment::PAYMENT_CASH, 'value' => 100 ],
        ], null, 10 ), [
            'title' => 'Edited Hold',
            'note' => 'Keep this note',
            'products' => $existingProducts,
        ] ) )
            ->assertOk()
            ->assertJsonPath( 'status', 'success' );

        $updated = Order::findOrFail( $orderId );

        $this->assertEquals( $ordersCount + 1, Order::count() );
        $this->assertEquals( 'Edited Hold', $updated->title );
        $this->assertEquals( 'Keep this note', $updated->note );
        $this->assertEquals( 10, $updated->discount );
        $this->assertEquals( 90, $updated->total );
        $this->assertEquals( 100, $updated->tendered );
        $this->assertEquals( 10, $updated->change );
        $this->assertEquals( Order::PAYMENT_PAID, $updated->payment_status );
        $this->assertCount( 1, $updated->products );
        $this->assertCount( 1, $updated->payments );
    }

    public function test_unpaid_and_partially_paid_allow_details_only(): void
    {
        $unpaid = $this->createOrder( [], Order::PAYMENT_UNPAID );
        $partially = $this->createOrder( [
            [ 'identifier' => OrderPayment::PAYMENT_CASH, 'value' => 30 ],
        ], null );

        foreach ( [ $unpaid, $partially ] as $order ) {
            $this->json( 'PATCH', 'api/orders/' . $order->id, [ 'title' => 'Labelled', 'note' => 'Checked' ] )
                ->assertOk()
                ->assertJsonPath( 'status', 'success' );

            $order->refresh();
            $this->assertEquals( 'Labelled', $order->title );
            $this->assertEquals( 'Checked', $order->note );
            $this->assertEquals( 100, $order->total );

            $this->json( 'PATCH', 'api/orders/' . $order->id . '/discount', [
                'discount_type' => 'flat',
                'discount' => 10,
                'discount_percentage' => 0,
            ] )->assertStatus( 403 );

            $this->json( 'POST', 'api/orders/' . $order->id . '/products', [ 'products' => [ [
                'name' => 'Extra',
                'unit_name' => 'pcs',
                'quantity' => 1,
                'unit_price' => 10,
                'total_price' => 10,
            ] ] ] )->assertStatus( 403 );
        }
    }

    public function test_pos_order_detail_returns_cashier_register_and_refunds(): void
    {
        $order = $this->createOrder( [
            [ 'identifier' => OrderPayment::PAYMENT_CASH, 'value' => 100 ],
        ], Order::PAYMENT_PAID );

        $register = new Register;
        $register->name = 'POS Detail Register';
        $register->status = Register::STATUS_CLOSED;
        $register->author_id = auth()->id();
        $register->balance = 0;
        $register->save();

        $order->register_id = $register->id;
        $order->save();

        $refund = new OrderRefund;
        $refund->order_id = $order->id;
        $refund->author_id = auth()->id();
        $refund->total = 10;
        $refund->shipping = 0;
        $refund->tax_value = 0;
        $refund->payment_method = OrderPayment::PAYMENT_CASH;
        $refund->created_at = now();
        $refund->updated_at = now();
        $refund->save();

        $orderProduct = $order->products->firstOrFail();
        $refundedProduct = new OrderProductRefund;
        $refundedProduct->order_id = $order->id;
        $refundedProduct->order_refund_id = $refund->id;
        $refundedProduct->order_product_id = $orderProduct->id;
        $refundedProduct->unit_id = $orderProduct->unit_id;
        $refundedProduct->product_id = $orderProduct->product_id;
        $refundedProduct->unit_price = $orderProduct->unit_price;
        $refundedProduct->tax_value = 0;
        $refundedProduct->quantity = 1;
        $refundedProduct->total_price = $orderProduct->unit_price;
        $refundedProduct->condition = OrderProductRefund::CONDITION_UNSPOILED;
        $refundedProduct->author_id = auth()->id();
        $refundedProduct->save();

        $this->json( 'GET', 'api/orders/' . $order->id . '/pos' )
            ->assertOk()
            ->assertJsonPath( 'id', $order->id )
            ->assertJsonPath( 'code', $order->code )
            ->assertJsonPath( 'user.id', auth()->id() )
            ->assertJsonPath( 'user.username', auth()->user()->username )
            ->assertJsonPath( 'register.id', $register->id )
            ->assertJsonPath( 'register.name', 'POS Detail Register' )
            ->assertJsonPath( 'payments.0.identifier', OrderPayment::PAYMENT_CASH )
            ->assertJsonPath( 'products.0.name', 'Counter Product' )
            ->assertJsonPath( 'customer.id', $order->customer_id )
            ->assertJsonPath( 'tendered', 100 )
            ->assertJsonPath( 'total', 100 )
            ->assertJsonPath( 'refunds.0.id', $refund->id )
            ->assertJsonPath( 'refunds.0.total', 10 )
            ->assertJsonPath( 'refunds.0.payment_method', OrderPayment::PAYMENT_CASH )
            ->assertJsonPath( 'refunds.0.author.id', auth()->id() )
            ->assertJsonPath( 'refunds.0.refunded_products.0.quantity', 1 )
            ->assertJsonStructure( [
                'id',
                'code',
                'type',
                'payment_status',
                'subtotal',
                'total',
                'tendered',
                'change',
                'change_payment_type',
                'payments',
                'products',
                'customer',
                'taxes',
                'coupons',
                'user',
                'register',
                'refunds',
            ] );

        /**
         * Existing endpoints must remain unchanged.
         */
        $this->json( 'GET', 'api/orders/' . $order->id )->assertOk()
            ->assertJsonPath( 'id', $order->id )
            ->assertJsonPath( 'payments.0.identifier', OrderPayment::PAYMENT_CASH );

        $this->json( 'GET', 'api/orders/' . $order->id . '/refunds' )->assertOk()
            ->assertJsonPath( 'refunds.0.id', $refund->id );
    }

    public function test_pos_order_detail_returns_payment_accounting_account(): void
    {
        $account = new TransactionAccount;
        $account->name = 'Cash Drawer';
        $account->account = '1002';
        $account->category_identifier = 'assets';
        $account->author_id = auth()->id();
        $account->active = true;
        $account->save();

        $paymentType = PaymentType::where( 'identifier', OrderPayment::PAYMENT_CASH )->firstOrFail();
        $paymentType->accounting_account_id = $account->id;
        $paymentType->save();

        $order = $this->createOrder( [
            [ 'identifier' => OrderPayment::PAYMENT_CASH, 'value' => 100 ],
        ], Order::PAYMENT_PAID );

        $this->json( 'GET', 'api/orders/' . $order->id . '/pos' )
            ->assertOk()
            ->assertJsonPath( 'payments.0.identifier', OrderPayment::PAYMENT_CASH )
            ->assertJsonPath( 'payments.0.type.label', 'Cash' )
            ->assertJsonPath( 'payments.0.type.accounting_account.name', 'Cash Drawer' );

        /**
         * Existing endpoints must remain unchanged.
         */
        $this->json( 'GET', 'api/orders/' . $order->id )
            ->assertOk()
            ->assertJsonPath( 'payments.0.identifier', OrderPayment::PAYMENT_CASH )
            ->assertJsonMissingPath( 'payments.0.type' );
    }
}
