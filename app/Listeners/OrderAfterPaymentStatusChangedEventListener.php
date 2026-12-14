<?php

namespace App\Listeners;

use App\Events\OrderAfterPaymentStatusChangedEvent;
use App\Jobs\UpdateProductSalesStatsJob;
use App\Models\Order;
use App\Services\AccountingJournalService;
use App\Services\CashRegistersService;
use App\Services\OrdersService;

class OrderAfterPaymentStatusChangedEventListener
{
    public function __construct(
        public OrdersService $ordersService,
        public CashRegistersService $cashRegistersService,
        private AccountingJournalService $accountingJournalService,
    ) {}

    public function handle( OrderAfterPaymentStatusChangedEvent $event ): void
    {
        if (
            in_array( $event->previous, [ null, Order::PAYMENT_HOLD, Order::PAYMENT_UNPAID ], true )
            && in_array( $event->new, [ Order::PAYMENT_PAID, Order::PAYMENT_PARTIALLY, Order::PAYMENT_UNPAID ], true )
        ) {
            $this->ordersService->saveOrderProductHistory( $event->order );
        }

        if ( $event->previous !== Order::PAYMENT_VOID && $event->new === Order::PAYMENT_VOID ) {
            $storeId = (int) ( $event->order->store_id ?? 0 );
            $items = $event->order->products()
                ->where( 'status', '!=', 'returned' )
                ->get( [ 'product_id', 'quantity', 'total_price' ] )
                ->map( fn( $product ) => [
                    'product_id' => (int) $product->product_id,
                    'quantity' => (float) $product->quantity,
                    'total_price' => (float) $product->total_price,
                ] )
                ->all();

            if ( $storeId > 0 && ! empty( $items ) ) {
                UpdateProductSalesStatsJob::dispatch( $storeId, $items, true );
            }

            $this->accountingJournalService->postOrderVoid( $event->order );
            $this->ordersService->returnVoidProducts( $event->order );
        }

        /**
         * Count a sale once, on its first transition to paid. Refunds and
         * voids are handled by their own events and decrement the counters.
         */
        if ( $event->new === Order::PAYMENT_PAID && $event->previous !== Order::PAYMENT_PAID ) {
            $storeId = (int) ( $event->order->store_id ?? 0 );
            $items = $event->order->products()
                ->where( 'status', '!=', 'returned' )
                ->get( [ 'product_id', 'quantity', 'total_price' ] )
                ->map( fn( $product ) => [
                    'product_id' => (int) $product->product_id,
                    'quantity' => (float) $product->quantity,
                    'total_price' => (float) $product->total_price,
                ] )
                ->all();

            if ( $storeId > 0 && ! empty( $items ) ) {
                UpdateProductSalesStatsJob::dispatch( $storeId, $items, false );
            }
        }
    }
}
