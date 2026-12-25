<?php

namespace Tests\Feature;

use App\Jobs\SaveOrderSettingJob;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\DashboardDay;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\PaymentType;
use App\Models\Product;
use App\Models\ProductUnitQuantity;
use App\Models\TransactionHistory;
use App\Models\Unit;
use App\Services\DateService;
use App\Services\OrdersService;
use App\Services\ProductService;
use App\Services\ReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Traits\WithAuthentication;

class PosCheckoutPerformanceTest extends TestCase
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
    }

    public function test_multiple_transaction_histories_in_one_request_recompute_day_report_once(): void
    {
        app()->instance( 'request', Request::create( '/pos-performance-test', 'GET' ) );

        $reportService = new class( app( DateService::class ), app( ProductService::class ) ) extends ReportService
        {
            public int $calls = 0;

            public function computeDayReport( ?string $dateStart = null, ?string $dateEnd = null ): DashboardDay
            {
                $this->calls++;

                return parent::computeDayReport( $dateStart, $dateEnd );
            }
        };

        app()->instance( ReportService::class, $reportService );

        $createdIds = [];

        try {
            DB::transaction( function () use ( &$createdIds ) {
                for ( $index = 0; $index < 3; $index++ ) {
                    $history = TransactionHistory::forceCreate( [
                        'operation' => TransactionHistory::OPERATION_DEBIT,
                        'transaction_account_id' => 1,
                        'name' => 'Performance diagnostic',
                        'status' => TransactionHistory::STATUS_ACTIVE,
                        'value' => 1,
                        'trigger_date' => ns()->date->toDateTimeString(),
                        'journal_id' => 999999,
                        'author_id' => auth()->id(),
                    ] );

                    $createdIds[] = $history->id;
                }
            } );

            $this->assertSame( 1, $reportService->calls, 'Three histories in one request should recompute the day report once.' );

            // A distinct HTTP request should recompute again (real-time, no cross-request suppression).
            app()->instance( 'request', Request::create( '/pos-performance-test-next', 'GET' ) );

            $history = TransactionHistory::forceCreate( [
                'operation' => TransactionHistory::OPERATION_DEBIT,
                'transaction_account_id' => 1,
                'name' => 'Performance diagnostic next request',
                'status' => TransactionHistory::STATUS_ACTIVE,
                'value' => 1,
                'trigger_date' => ns()->date->toDateTimeString(),
                'journal_id' => 999999,
                'author_id' => auth()->id(),
            ] );

            $createdIds[] = $history->id;

            $this->assertSame( 2, $reportService->calls );
        } finally {
            TransactionHistory::whereIn( 'id', $createdIds )->delete();
        }
    }

    public function test_order_settings_are_saved_after_deferred_job_runs(): void
    {
        $response = $this->json( 'POST', 'api/orders', [
            'customer_id' => Customer::firstOrFail()->id,
            'type' => [ 'identifier' => 'takeaway' ],
            'discount_type' => 'flat',
            'discount_percentage' => 0,
            'discount' => 0,
            'products' => [
                [
                    'name' => 'Deferred Setting Product',
                    'unit_name' => 'pcs',
                    'quantity' => 1,
                    'unit_price' => 50,
                    'total_price' => 50,
                    'tax_type' => 'inclusive',
                    'tax_value' => 0,
                    'discount' => 0,
                ],
            ],
            'payments' => [
                [ 'identifier' => OrderPayment::PAYMENT_CASH, 'value' => 50 ],
            ],
        ] );

        $response->assertOk()->assertJsonPath( 'status', 'success' );

        $order = Order::findOrFail( $response->json( 'data.order.id' ) );

        // The job is queued instead of dispatchSync; running it must still persist settings.
        app( SaveOrderSettingJob::class, [ 'order' => $order ] )->handle( app( OrdersService::class ) );

        $this->assertDatabaseHas( 'nexopos_orders_settings', [
            'order_id' => $order->id,
            'key' => 'ns_pos_prefered_price',
        ] );
        $this->assertDatabaseHas( 'nexopos_orders_settings', [
            'order_id' => $order->id,
            'key' => 'ns_pos_vat',
        ] );
    }

    public function test_checkout_preserves_stock_deduction_payment_and_hold_defaults(): void
    {
        $product = Product::forceCreate( Product::factory()->raw( [
            'name' => 'Optimized Checkout Stock Product',
            'status' => Product::STATUS_AVAILABLE,
            'stock_management' => Product::STOCK_MANAGEMENT_ENABLED,
            'accurate_tracking' => false,
        ] ) );

        $unit = Unit::firstOrFail();

        $unitQuantity = ProductUnitQuantity::forceCreate( array_merge( ProductUnitQuantity::factory()->raw(), [
            'product_id' => $product->id,
            'unit_id' => $unit->id,
            'type' => 'product',
            'visible' => true,
            'quantity' => 10,
            'sale_price' => 20,
            'sale_price_edit' => 20,
            'sale_price_net' => 20,
            'sale_price_gross' => 20,
        ] ) );

        try {
            $response = $this->json( 'POST', 'api/orders', [
                'customer_id' => Customer::firstOrFail()->id,
                'type' => [ 'identifier' => 'takeaway' ],
                'discount_type' => 'flat',
                'discount_percentage' => 0,
                'discount' => 0,
                'products' => [
                    [
                        'product_id' => $product->id,
                        'unit_quantity_id' => $unitQuantity->id,
                        'unit_id' => $unit->id,
                        'quantity' => 2,
                        'unit_price' => 20,
                        'total_price' => 40,
                        'discount_type' => 'percentage',
                        'discount_percentage' => 0,
                        'discount' => 0,
                    ],
                ],
                'payments' => [
                    [ 'identifier' => OrderPayment::PAYMENT_CASH, 'value' => 40 ],
                ],
            ] );

            $response->assertOk()->assertJsonPath( 'status', 'success' );

            $order = Order::findOrFail( $response->json( 'data.order.id' ) );
            $this->assertEquals( Order::PAYMENT_PAID, $order->payment_status );
            $this->assertEquals( 40, $order->total );
            $this->assertCount( 1, $order->payments );
            $this->assertCount( 1, $order->products );
            $this->assertEquals( 8, $unitQuantity->fresh()->quantity, 'Stock must still be deducted accurately.' );

            $holdResponse = $this->json( 'POST', 'api/orders', [
                'customer_id' => Customer::firstOrFail()->id,
                'type' => [ 'identifier' => 'takeaway' ],
                'payment_status' => Order::PAYMENT_HOLD,
                'title' => 'Hold 2026-12-25 10:00',
                'discount_type' => 'flat',
                'discount_percentage' => 0,
                'discount' => 0,
                'products' => [
                    [
                        'product_id' => $product->id,
                        'unit_quantity_id' => $unitQuantity->id,
                        'unit_id' => $unit->id,
                        'quantity' => 1,
                        'unit_price' => 20,
                        'total_price' => 20,
                        'discount_type' => 'percentage',
                        'discount_percentage' => 0,
                        'discount' => 0,
                    ],
                ],
                'payments' => [],
            ] );

            $holdResponse->assertOk()->assertJsonPath( 'status', 'success' );
            $hold = Order::findOrFail( $holdResponse->json( 'data.order.id' ) );
            $this->assertEquals( Order::PAYMENT_HOLD, $hold->payment_status );
            $this->assertSame( 'Hold 2026-12-25 10:00', $hold->title );
            $this->assertNull( $hold->note );
            $this->assertEquals( 8, $unitQuantity->fresh()->quantity, 'Hold must not deduct stock.' );
        } finally {
            $unitQuantity->delete();
        }
    }
}
