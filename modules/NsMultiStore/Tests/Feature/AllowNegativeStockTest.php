<?php

namespace Modules\NsMultiStore\Tests\Feature;

use App\Exceptions\NotAllowedException;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductHistory;
use App\Models\ProductSubItem;
use App\Models\Role;
use App\Models\User;
use App\Services\OrdersService;
use App\Services\ProductService;
use App\Services\ProcurementService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Models\StoreOption;
use Modules\NsMultiStore\Services\StoreOptionService;
use Modules\NsMultiStore\Services\StoreService;
use Modules\NsMultiStore\Tests\Traits\WithEmployees;
use Tests\TestCase;

class AllowNegativeStockTest extends TestCase
{
    use WithEmployees;

    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call( 'modules:migrate', [ 'moduleNamespace' => 'NsMultiStore' ] );

        ns()->registerGatePermissions();

        StoreOption::query()->delete();

        app()->singleton( StoreService::class );
        app( StoreService::class )->defineCurrentStore( null );
    }

    protected function tearDown(): void
    {
        app()->instance( 'current_store_id', null );

        parent::tearDown();
    }

    protected function bindStore( Store $store ): void
    {
        app()->instance( 'current_store_id', $store->id );
        app( StoreOptionService::class )->forget( StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK );
    }

    protected function actingAsStoreAdminWithStore( Store $store ): User
    {
        $admin = $this->createEmployee( [ $store ], Role::STOREADMIN );

        $this->actingAs( $admin );

        return $admin;
    }

    protected function firstStockedProduct(): Product
    {
        return Product::withStockEnabled()
            ->notGrouped()
            ->notInGroup()
            ->with( 'unit_quantities' )
            ->firstOrFail();
    }

    protected function sell( Product $product, int $quantity, bool $allowNegative ): void
    {
        $unitQuantity = $product->unit_quantities->first();

        app( ProductService::class )->stockAdjustment(
            ProductHistory::ACTION_SOLD,
            [
                'product_id' => $product->id,
                'unit_id' => $unitQuantity->unit_id,
                'unit_price' => $unitQuantity->sale_price,
                'quantity' => $quantity,
                'author' => 1,
            ],
            $allowNegative
        );
    }

    public function test_switch_defaults_to_no_and_can_be_stored_per_store(): void
    {
        $store = Store::factory()->create();
        $this->bindStore( $store );

        $previous = ns()->option->get( StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK );
        ns()->option->set( StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK, 'no' );

        try {
            $this->assertSame( 'no', app( StoreOptionService::class )->get( StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK ) );

            app( StoreOptionService::class )->set( StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK, 'yes' );

            $this->assertSame( 'yes', app( StoreOptionService::class )->get( StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK ) );
            $this->assertSame( 'no', ns()->option->get( StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK ) );

            $this->assertDatabaseHas( 'nsmultistore_store_options', [
                'store_id' => $store->id,
                'key' => StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK,
                'value' => 'yes',
            ] );
        } finally {
            ns()->option->set( StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK, $previous );
        }
    }

    public function test_zero_stock_sale_is_rejected_when_switch_is_off(): void
    {
        $store = Store::factory()->create();
        $this->bindStore( $store );

        app( StoreOptionService::class )->set( StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK, 'no' );

        $product = $this->firstStockedProduct();
        $unitQuantity = $product->unit_quantities->first();
        app( ProductService::class )->setQuantity( $product->id, $unitQuantity->unit_id, 0 );

        $this->assertFalse( app( OrdersService::class )->allowNegativeStock() );

        try {
            $this->sell( $product, 1, app( OrdersService::class )->allowNegativeStock() );
            $this->fail( 'A sale from zero stock should have been rejected.' );
        } catch ( NotAllowedException $exception ) {
            $this->assertNotEmpty( $exception->getMessage() );
        }

        $this->assertEquals( 0, app( ProductService::class )->getQuantity( $product->id, $unitQuantity->unit_id ) );
    }

    public function test_zero_stock_sale_is_allowed_and_logged_when_switch_is_on(): void
    {
        $store = Store::factory()->create();
        $this->bindStore( $store );

        app( StoreOptionService::class )->set( StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK, 'yes' );

        $product = $this->firstStockedProduct();
        $unitQuantity = $product->unit_quantities->first();
        app( ProductService::class )->setQuantity( $product->id, $unitQuantity->unit_id, 0 );

        Log::spy();
        Log::shouldReceive( 'channel' )->andReturnSelf();

        $this->assertTrue( app( OrdersService::class )->allowNegativeStock() );
        $this->sell( $product, 1, app( OrdersService::class )->allowNegativeStock() );

        $this->assertEquals( -1, app( ProductService::class )->getQuantity( $product->id, $unitQuantity->unit_id ) );

        Log::shouldHaveReceived( 'info' )
            ->once()
            ->with( 'negative_stock_sale', \Mockery::on( function ( array $context ) use ( $store, $product ) {
                return $context[ 'store_id' ] === $store->id
                    && $context[ 'product_id' ] === $product->id
                    && $context[ 'before_qty' ] == 0
                    && $context[ 'after_qty' ] == -1
                    && $context[ 'action_type' ] === ProductHistory::ACTION_SOLD
                    && array_key_exists( 'order_id', $context )
                    && array_key_exists( 'operator_id', $context )
                    && array_key_exists( 'unit_id', $context );
            } ) );
    }

    public function test_non_sales_adjustment_still_rejects_negative_stock_when_switch_is_on(): void
    {
        $store = Store::factory()->create();
        $this->bindStore( $store );

        app( StoreOptionService::class )->set( StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK, 'yes' );

        $product = $this->firstStockedProduct();
        $unitQuantity = $product->unit_quantities->first();
        app( ProductService::class )->setQuantity( $product->id, $unitQuantity->unit_id, 0 );

        try {
            app( ProductService::class )->stockAdjustment( ProductHistory::ACTION_REMOVED, [
                'product_id' => $product->id,
                'unit_id' => $unitQuantity->unit_id,
                'unit_price' => $unitQuantity->sale_price,
                'quantity' => 1,
            ] );
            $this->fail( 'A manual stock adjustment should still be rejected.' );
        } catch ( NotAllowedException $exception ) {
            $this->assertNotEmpty( $exception->getMessage() );
        }

        $this->assertEquals( 0, app( ProductService::class )->getQuantity( $product->id, $unitQuantity->unit_id ) );
    }

    public function test_defective_refund_can_go_negative_when_switch_is_on_and_is_logged(): void
    {
        $store = Store::factory()->create();
        $this->bindStore( $store );

        app( StoreOptionService::class )->set( StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK, 'yes' );

        $product = $this->firstStockedProduct();
        $unitQuantity = $product->unit_quantities->first();
        app( ProductService::class )->setQuantity( $product->id, $unitQuantity->unit_id, 0 );

        Log::spy();
        Log::shouldReceive( 'channel' )->andReturnSelf();

        app( ProductService::class )->stockAdjustment( ProductHistory::ACTION_DEFECTIVE, [
            'product_id' => $product->id,
            'unit_id' => $unitQuantity->unit_id,
            'unit_price' => $unitQuantity->sale_price,
            'quantity' => 1,
            'author' => 1,
        ], true );

        $this->assertEquals( -1, app( ProductService::class )->getQuantity( $product->id, $unitQuantity->unit_id ) );

        Log::shouldHaveReceived( 'info' )
            ->once()
            ->with( 'negative_stock_sale', \Mockery::on( function ( array $context ) {
                return $context[ 'action_type' ] === ProductHistory::ACTION_DEFECTIVE;
            } ) );
    }

    public function test_defective_refund_is_rejected_when_switch_is_off(): void
    {
        $store = Store::factory()->create();
        $this->bindStore( $store );

        app( StoreOptionService::class )->set( StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK, 'no' );

        $product = $this->firstStockedProduct();
        $unitQuantity = $product->unit_quantities->first();
        app( ProductService::class )->setQuantity( $product->id, $unitQuantity->unit_id, 0 );

        try {
            app( ProductService::class )->stockAdjustment( ProductHistory::ACTION_DEFECTIVE, [
                'product_id' => $product->id,
                'unit_id' => $unitQuantity->unit_id,
                'unit_price' => $unitQuantity->sale_price,
                'quantity' => 1,
            ] );
            $this->fail( 'A defective refund should still be rejected.' );
        } catch ( NotAllowedException $exception ) {
            $this->assertNotEmpty( $exception->getMessage() );
        }
    }

    public function test_switch_is_isolated_between_stores(): void
    {
        $firstStore = Store::factory()->create();
        $secondStore = Store::factory()->create();

        app()->instance( 'current_store_id', $firstStore->id );
        app( StoreOptionService::class )->set( StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK, 'yes' );

        app()->instance( 'current_store_id', $secondStore->id );
        app( StoreOptionService::class )->forget( StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK );

        $this->assertFalse( app( OrdersService::class )->allowNegativeStock() );

        app()->instance( 'current_store_id', $firstStore->id );
        $this->assertTrue( app( OrdersService::class )->allowNegativeStock() );
    }

    public function test_no_store_context_falls_back_to_global_no(): void
    {
        app()->instance( 'current_store_id', null );

        $previous = ns()->option->get( StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK );
        ns()->option->set( StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK, 'no' );

        try {
            $this->assertFalse( app( OrdersService::class )->allowNegativeStock() );
        } finally {
            ns()->option->set( StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK, $previous );
        }
    }

    public function test_exhausted_product_stays_visible_when_switch_is_on(): void
    {
        $store = Store::factory()->create();
        $this->actingAsStoreAdminWithStore( $store );
        app( StoreOptionService::class )->forget( StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK );

        $previousHide = ns()->option->get( StoreOptionService::KEY_HIDE_EXHAUSTED_PRODUCTS );
        ns()->option->set( StoreOptionService::KEY_HIDE_EXHAUSTED_PRODUCTS, 'yes' );
        ns()->option->set( StoreOptionService::KEY_HIDE_EMPTY_CATEGORIES, 'no' );

        try {
            $category = ProductCategory::forceCreate( [
                'name' => 'Negative Stock Visibility Category',
                'author_id' => 1,
                'store_id' => $store->id,
                'parent_id' => null,
                'displays_on_pos' => 1,
            ] );

            $product = $this->firstStockedProduct();
            $unitQuantity = $product->unit_quantities->first();
            app( ProductService::class )->setQuantity( $product->id, $unitQuantity->unit_id, 0 );
            $product->category_id = $category->id;
            $product->status = 'available';
            $product->accurate_tracking = false;
            $product->scope = 'store';
            $product->store_id = $store->id;
            $product->save();

            $productIds = function () use ( $category ) {
                return collect( $this->getJson( 'api/categories/pos/' . $category->id )->assertStatus( 200 )->json( 'products' ) )
                    ->pluck( 'id' )
                    ->all();
            };

            $this->assertNotContains( $product->id, $productIds() );

            app( StoreOptionService::class )->set( StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK, 'yes' );

            $this->assertContains( $product->id, $productIds() );
        } finally {
            ns()->option->set( StoreOptionService::KEY_HIDE_EXHAUSTED_PRODUCTS, $previousHide );
        }
    }

    public function test_grouped_product_child_stock_goes_negative_when_allowed(): void
    {
        $store = Store::factory()->create();
        $this->bindStore( $store );
        app( StoreOptionService::class )->set( StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK, 'yes' );

        $child = $this->firstStockedProduct();
        $childUnitQuantity = $child->unit_quantities->first();
        app( ProductService::class )->setQuantity( $child->id, $childUnitQuantity->unit_id, 0 );

        $grouped = new Product;
        $grouped->name = 'Negative Stock Grouped Product';
        $grouped->type = Product::TYPE_GROUPED;
        $grouped->status = 'available';
        $grouped->stock_management = 'enabled';
        $grouped->barcode = 'neg-stock-grouped-' . uniqid();
        $grouped->barcode_type = 'code128';
        $grouped->sku = 'neg-stock-grouped-' . uniqid();
        $grouped->unit_group = $childUnitQuantity->unit->group_id ?? 1;
        $grouped->author_id = 1;
        $grouped->save();

        $subItem = new ProductSubItem;
        $subItem->parent_id = $grouped->id;
        $subItem->product_id = $child->id;
        $subItem->unit_id = $childUnitQuantity->unit_id;
        $subItem->unit_quantity_id = $childUnitQuantity->id;
        $subItem->quantity = 1;
        $subItem->sale_price = $childUnitQuantity->sale_price;
        $subItem->author_id = 1;
        $subItem->save();

        $order = \App\Models\Order::withoutEvents( function () {
            $order = new \App\Models\Order;
            $order->code = 'NEG-STOCK-' . uniqid();
            $order->type = 'takeaway';
            $order->payment_status = 'paid';
            $order->customer_id = 1;
            $order->author_id = 1;
            $order->save();

            return $order;
        } );

        $orderProduct = new \App\Models\OrderProduct;
        $orderProduct->name = $grouped->name;
        $orderProduct->order_id = $order->id;
        $orderProduct->product_id = $grouped->id;
        $orderProduct->product_category_id = $grouped->category_id ?: 1;
        $orderProduct->unit_id = $childUnitQuantity->unit_id;
        $orderProduct->unit_quantity_id = $childUnitQuantity->id;
        $orderProduct->quantity = 1;
        $orderProduct->unit_price = $childUnitQuantity->sale_price;
        $orderProduct->total_price = $childUnitQuantity->sale_price;
        $orderProduct->save();

        app( ProductService::class )->stockAdjustment(
            ProductHistory::ACTION_SOLD,
            [
                'product_id' => $grouped->id,
                'unit_id' => $childUnitQuantity->unit_id,
                'unit_price' => $childUnitQuantity->sale_price,
                'quantity' => 1,
                'orderProduct' => $orderProduct,
                'author' => 1,
            ],
            true
        );

        $this->assertLessThan(
            0,
            app( ProductService::class )->getQuantity( $child->id, $childUnitQuantity->unit_id ),
            'Grouped product child stock should go negative when negative stock is allowed.'
        );
    }

    public function test_order_edit_increase_quantity_allows_negative_stock(): void
    {
        $store = Store::factory()->create();
        $this->bindStore( $store );
        app( StoreOptionService::class )->set( StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK, 'yes' );

        $product = $this->firstStockedProduct();
        $unitQuantity = $product->unit_quantities->first();
        app( ProductService::class )->setQuantity( $product->id, $unitQuantity->unit_id, 0 );

        Log::spy();
        Log::shouldReceive( 'channel' )->andReturnSelf();

        app( ProductService::class )->stockAdjustment(
            ProductHistory::ACTION_ADJUSTMENT_SALE,
            [
                'product_id' => $product->id,
                'unit_id' => $unitQuantity->unit_id,
                'unit_price' => $unitQuantity->sale_price,
                'quantity' => 1,
                'author' => 1,
            ],
            app( OrdersService::class )->allowNegativeStock()
        );

        $this->assertEquals( -1, app( ProductService::class )->getQuantity( $product->id, $unitQuantity->unit_id ) );

        Log::shouldHaveReceived( 'info' )
            ->once()
            ->with( 'negative_stock_sale', \Mockery::on( function ( array $context ) {
                return $context[ 'action_type' ] === ProductHistory::ACTION_ADJUSTMENT_SALE;
            } ) );
    }

    public function test_procurement_delete_still_blocks_negative(): void
    {
        $store = Store::factory()->create();
        $this->bindStore( $store );
        app( StoreOptionService::class )->set( StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK, 'yes' );

        $product = $this->firstStockedProduct();
        $unitQuantity = $product->unit_quantities->first();
        app( ProductService::class )->setQuantity( $product->id, $unitQuantity->unit_id, 0 );

        $procurement = \App\Models\Procurement::withoutEvents( function () {
            $procurement = new \App\Models\Procurement;
            $procurement->name = 'Negative Stock Procurement';
            $procurement->provider_id = 1;
            $procurement->delivery_status = \App\Models\Procurement::STOCKED;
            $procurement->author_id = 1;
            $procurement->save();

            return $procurement;
        } );

        \App\Models\ProcurementProduct::withoutEvents( function () use ( $procurement, $product, $unitQuantity ) {
            $procurementProduct = new \App\Models\ProcurementProduct;
            $procurementProduct->name = $product->name;
            $procurementProduct->procurement_id = $procurement->id;
            $procurementProduct->product_id = $product->id;
            $procurementProduct->unit_id = $unitQuantity->unit_id;
            $procurementProduct->quantity = 1;
            $procurementProduct->tax_type = 'inclusive';
            $procurementProduct->author_id = 1;
            $procurementProduct->save();
        } );

        try {
            app( ProcurementService::class )->attemptProductsStockRemoval( $procurement );
            $this->fail( 'Procurement deletion should still be blocked when stock would go negative.' );
        } catch ( NotAllowedException $exception ) {
            $this->assertNotEmpty( $exception->getMessage() );
        }

        $this->assertEquals( 0, app( ProductService::class )->getQuantity( $product->id, $unitQuantity->unit_id ) );
    }

    public function test_pos_settings_accepts_tab_grouped_payload(): void
    {
        $store = Store::factory()->create();
        $this->actingAsStoreAdminWithStore( $store );

        $response = $this->postJson( 'api/ns-multistore/my-store/settings/pos', [
            'display' => [
                StoreOptionService::KEY_HIDE_EXHAUSTED_PRODUCTS => 'no',
                StoreOptionService::KEY_HIDE_EMPTY_CATEGORIES => 'no',
            ],
            'sales' => [
                StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK => 'yes',
            ],
        ] );

        $response->assertStatus( 200 )->assertJson( [ 'status' => 'success' ] );

        $this->assertDatabaseHas( 'nsmultistore_store_options', [
            'store_id' => $store->id,
            'key' => StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK,
            'value' => 'yes',
        ] );
        $this->assertDatabaseHas( 'nsmultistore_store_options', [
            'store_id' => $store->id,
            'key' => StoreOptionService::KEY_HIDE_EXHAUSTED_PRODUCTS,
            'value' => 'no',
        ] );
        $this->assertDatabaseHas( 'nsmultistore_store_options', [
            'store_id' => $store->id,
            'key' => StoreOptionService::KEY_HIDE_EMPTY_CATEGORIES,
            'value' => 'no',
        ] );
    }
}
