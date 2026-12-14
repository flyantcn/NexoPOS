<?php

namespace Modules\NsMultiStore\Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductSalesStats;
use App\Models\Role;
use App\Models\User;
use App\Services\ProductSalesStatsService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Services\StoreService;
use Modules\NsMultiStore\Tests\Traits\WithEmployees;
use Tests\TestCase;

class ProductSalesStatsTest extends TestCase
{
    use WithEmployees;

    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call( 'modules:migrate', [ 'moduleNamespace' => 'NsMultiStore' ] );

        /**
         * The suite rebuilds its SQLite file from scratch and does not load
         * database/migrations/update automatically, so apply this migration
         * explicitly. It is idempotent via the migrations table and guards.
         */
        DB::table( 'migrations' )
            ->where( 'migration', 'like', '%create_product_sales_stats%' )
            ->delete();

        Artisan::call( 'migrate', [
            '--path' => 'database/migrations/update/2026_12_13_000000_create_product_sales_stats_and_add_sales_indexes.php',
            '--force' => true,
        ] );

        ns()->registerGatePermissions();

        app( StoreService::class )->defineCurrentStore( null );

        DB::table( 'nexopos_orders_products' )->delete();
        DB::table( 'nexopos_orders' )->delete();
        ProductSalesStats::query()->delete();
    }

    private function makeStore(): Store
    {
        return Store::factory()->create( [ 'status' => Store::STATUS_ACTIVE ] );
    }

    private function makeCategory(): ProductCategory
    {
        return ProductCategory::forceCreate( [
            'name' => 'Sales Stats ' . Str::random( 8 ),
            'author_id' => User::query()->first()->id,
            'store_id' => null,
            'parent_id' => null,
            'displays_on_pos' => 1,
        ] );
    }

    private function makeProduct( ProductCategory $category, int $position = 0 ): Product
    {
        return Product::forceCreate( Product::factory()->raw( [
            'name' => 'Sales Product ' . Str::random( 8 ),
            'category_id' => $category->id,
            'scope' => 'platform',
            'store_id' => null,
            'status' => 'available',
            'stock_management' => Product::STOCK_MANAGEMENT_DISABLED,
            'accurate_tracking' => false,
            'position' => $position,
        ] ) );
    }

    private function activateInStore( Product $product, Store $store ): void
    {
        DB::table( 'nexopos_store_products' )->updateOrInsert(
            [ 'store_id' => $store->id, 'product_id' => $product->id ],
            [ 'is_active' => 1 ]
        );
    }

    private function makeOrder( Store $store, string $paymentStatus ): Order
    {
        return Order::forceCreate( [
            'code' => 'SALES-' . Str::random( 10 ),
            'type' => Order::TYPE_TAKEAWAY,
            'payment_status' => $paymentStatus,
            'customer_id' => User::query()->first()->id,
            'author_id' => User::query()->first()->id,
            'total' => 0,
            'tendered' => 0,
            'change' => 0,
            'store_id' => $store->id,
        ] );
    }

    private function addOrderProduct( Order $order, Product $product, float $quantity, float $totalPrice ): void
    {
        DB::table( 'nexopos_orders_products' )->insert( [
            'name' => $product->name,
            'unit_name' => 'unit',
            'mode' => 'normal',
            'product_type' => 'product',
            'product_id' => $product->id,
            'order_id' => $order->id,
            'unit_id' => 1,
            'unit_quantity_id' => 1,
            'product_category_id' => $product->category_id,
            'tax_group_id' => 1,
            'tax_type' => 'exclusive',
            'status' => 'available',
            'discount_type' => 'percentage',
            'discount' => 0,
            'quantity' => $quantity,
            'discount_percentage' => 0,
            'unit_price' => $totalPrice / max( $quantity, 1 ),
            'price_gross' => $totalPrice,
            'price_net' => $totalPrice,
            'wholesale_tax_value' => 0,
            'sale_tax_value' => 0,
            'tax_value' => 0,
            'rate' => 1,
            'total_price' => $totalPrice,
            'total_price_gross' => $totalPrice,
            'total_price_net' => $totalPrice,
            'total_purchase_price' => 0,
            'store_id' => $order->store_id,
        ] );
    }

    public function test_paid_order_increments_per_store_stats(): void
    {
        $storeA = $this->makeStore();
        $category = $this->makeCategory();
        $product = $this->makeProduct( $category );

        $order = $this->makeOrder( $storeA, Order::PAYMENT_UNPAID );
        $this->addOrderProduct( $order, $product, 3, 30 );

        $order->payment_status = Order::PAYMENT_PAID;
        $order->save();

        $stats = ProductSalesStats::where( 'product_id', $product->id )
            ->where( 'store_id', $storeA->id )
            ->first();

        $this->assertNotNull( $stats );
        $this->assertEquals( 3, $stats->total_sold );
        $this->assertEquals( 30, $stats->total_sales );
    }

    public function test_stats_are_isolated_per_store(): void
    {
        $storeA = $this->makeStore();
        $storeB = $this->makeStore();
        $category = $this->makeCategory();
        $product = $this->makeProduct( $category );

        $service = app( ProductSalesStatsService::class );
        $items = [ [ 'product_id' => $product->id, 'quantity' => 2, 'total_price' => 20 ] ];

        $service->updateStats( $storeA->id, $items );
        $service->updateStats( $storeB->id, $items );

        $this->assertEquals( 2, ProductSalesStats::where( 'product_id', $product->id )->where( 'store_id', $storeA->id )->value( 'total_sold' ) );
        $this->assertEquals( 2, ProductSalesStats::where( 'product_id', $product->id )->where( 'store_id', $storeB->id )->value( 'total_sold' ) );
        $this->assertEquals( 2, ProductSalesStats::where( 'product_id', $product->id )->count() );
    }

    public function test_refund_decrements_stats_and_never_goes_below_zero(): void
    {
        $storeA = $this->makeStore();
        $category = $this->makeCategory();
        $product = $this->makeProduct( $category );

        $service = app( ProductSalesStatsService::class );
        $service->updateStats( $storeA->id, [ [ 'product_id' => $product->id, 'quantity' => 5, 'total_price' => 50 ] ] );
        $service->updateStats( $storeA->id, [ [ 'product_id' => $product->id, 'quantity' => 2, 'total_price' => 20 ] ], true );

        $stats = ProductSalesStats::where( 'product_id', $product->id )->where( 'store_id', $storeA->id )->first();
        $this->assertEquals( 3, $stats->total_sold );
        $this->assertEquals( 30, $stats->total_sales );

        $service->updateStats( $storeA->id, [ [ 'product_id' => $product->id, 'quantity' => 99, 'total_price' => 999 ] ], true );

        $stats->refresh();
        $this->assertEquals( 0, $stats->total_sold );
        $this->assertEquals( 0, $stats->total_sales );
    }

    public function test_rebuild_command_aggregates_paid_orders_by_product_and_store(): void
    {
        $storeA = $this->makeStore();
        $storeB = $this->makeStore();
        $category = $this->makeCategory();
        $product = $this->makeProduct( $category );

        $first = $this->makeOrder( $storeA, Order::PAYMENT_PAID );
        $this->addOrderProduct( $first, $product, 2, 20 );

        $second = $this->makeOrder( $storeA, Order::PAYMENT_PAID );
        $this->addOrderProduct( $second, $product, 3, 30 );

        $other = $this->makeOrder( $storeB, Order::PAYMENT_PAID );
        $this->addOrderProduct( $other, $product, 7, 70 );

        $unpaid = $this->makeOrder( $storeA, Order::PAYMENT_UNPAID );
        $this->addOrderProduct( $unpaid, $product, 100, 1000 );

        Artisan::call( 'ns-multistore:rebuild-product-sales-stats' );

        $this->assertEquals( 5, ProductSalesStats::where( 'product_id', $product->id )->where( 'store_id', $storeA->id )->value( 'total_sold' ) );
        $this->assertEquals( 50, ProductSalesStats::where( 'product_id', $product->id )->where( 'store_id', $storeA->id )->value( 'total_sales' ) );
        $this->assertEquals( 7, ProductSalesStats::where( 'product_id', $product->id )->where( 'store_id', $storeB->id )->value( 'total_sold' ) );
        $this->assertEquals( 2, ProductSalesStats::count() );
    }

    public function test_pos_sales_sorting_uses_only_current_store_stats(): void
    {
        $storeA = $this->makeStore();
        $storeB = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $storeA ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $storeA );

        $previousHideExhausted = ns()->option->get( 'ns_pos_hide_exhausted_products' );
        $previousHideEmpty = ns()->option->get( 'ns_pos_hide_empty_categories' );
        ns()->option->set( 'ns_pos_hide_exhausted_products', 'no' );
        ns()->option->set( 'ns_pos_hide_empty_categories', 'no' );

        $category = $this->makeCategory();
        $low = $this->makeProduct( $category, 1 );
        $high = $this->makeProduct( $category, 2 );
        $otherStore = $this->makeProduct( $category, 3 );
        $this->activateInStore( $low, $storeA );
        $this->activateInStore( $high, $storeA );
        $this->activateInStore( $otherStore, $storeA );

        app( ProductSalesStatsService::class )->updateStats( $storeA->id, [
            [ 'product_id' => $low->id, 'quantity' => 2, 'total_price' => 20 ],
            [ 'product_id' => $high->id, 'quantity' => 9, 'total_price' => 90 ],
        ] );
        app( ProductSalesStatsService::class )->updateStats( $storeB->id, [
            [ 'product_id' => $otherStore->id, 'quantity' => 100, 'total_price' => 1000 ],
        ] );

        $response = $this->getJson( 'api/categories/pos/' . $category->id . '?sort_by=sales_volume_desc' );
        $response->assertStatus( 200 );

        $payload = $response->json( 'data' ) ?? $response->json();
        $ids = collect( $payload[ 'products' ] ?? [] )->pluck( 'id' )->map( fn ( $id ) => (int) $id )->all();

        $this->assertContains( $low->id, $ids );
        $this->assertContains( $high->id, $ids );
        $this->assertTrue( array_search( $high->id, $ids, true ) < array_search( $low->id, $ids, true ) );
        $this->assertTrue( array_search( $otherStore->id, $ids, true ) > array_search( $low->id, $ids, true ) );

        ns()->option->set( 'ns_pos_hide_exhausted_products', $previousHideExhausted );
        ns()->option->set( 'ns_pos_hide_empty_categories', $previousHideEmpty );
    }

    public function test_pos_sales_amount_sorting_uses_totals(): void
    {
        $storeA = $this->makeStore();
        $storeAdmin = $this->createEmployee( [ $storeA ], Role::STOREADMIN );
        $this->actingAs( $storeAdmin );
        app( StoreService::class )->defineCurrentStore( $storeA );

        $previousHideExhausted = ns()->option->get( 'ns_pos_hide_exhausted_products' );
        $previousHideEmpty = ns()->option->get( 'ns_pos_hide_empty_categories' );
        ns()->option->set( 'ns_pos_hide_exhausted_products', 'no' );
        ns()->option->set( 'ns_pos_hide_empty_categories', 'no' );

        $category = $this->makeCategory();
        $small = $this->makeProduct( $category, 1 );
        $big = $this->makeProduct( $category, 2 );
        $this->activateInStore( $small, $storeA );
        $this->activateInStore( $big, $storeA );

        app( ProductSalesStatsService::class )->updateStats( $storeA->id, [
            [ 'product_id' => $small->id, 'quantity' => 100, 'total_price' => 10 ],
            [ 'product_id' => $big->id, 'quantity' => 1, 'total_price' => 500 ],
        ] );

        $response = $this->getJson( 'api/categories/pos/' . $category->id . '?sort_by=sales_amount_desc' );
        $response->assertStatus( 200 );

        $payload = $response->json( 'data' ) ?? $response->json();
        $ids = collect( $payload[ 'products' ] ?? [] )->pluck( 'id' )->map( fn ( $id ) => (int) $id )->all();

        $this->assertTrue( array_search( $big->id, $ids, true ) < array_search( $small->id, $ids, true ) );

        ns()->option->set( 'ns_pos_hide_exhausted_products', $previousHideExhausted );
        ns()->option->set( 'ns_pos_hide_empty_categories', $previousHideEmpty );
    }
}
