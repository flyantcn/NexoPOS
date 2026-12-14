<?php

namespace App\Listeners;

use App\Events\OrderAfterRefundedEvent;
use App\Jobs\DecreaseCustomerPurchasesJob;
use App\Jobs\ReduceCashierStatsFromRefundJob;
use App\Jobs\RefreshOrderJob;
use App\Jobs\UpdateProductSalesStatsJob;
use App\Services\AccountingJournalService;
use Illuminate\Support\Facades\Bus;

class OrderAfterRefundedEventListener
{
    public function __construct( private AccountingJournalService $accountingJournalService ) {}

    public function handle( OrderAfterRefundedEvent $event ): void
    {
        $this->accountingJournalService->postRefund( $event->orderRefund );

        Bus::chain( [
            new RefreshOrderJob( $event->order ),
            new ReduceCashierStatsFromRefundJob( $event->order, $event->orderRefund ),
            new DecreaseCustomerPurchasesJob( $event->order->customer, $event->orderRefund->total ),
        ] )->dispatch();

        $storeId = (int) ( $event->order->store_id ?? 0 );
        $items = $event->orderRefund->refunded_products()
            ->get( [ 'product_id', 'quantity', 'total_price' ] )
            ->map( fn( $refund ) => [
                'product_id' => (int) $refund->product_id,
                'quantity' => (float) $refund->quantity,
                'total_price' => (float) $refund->total_price,
            ] )
            ->all();

        if ( $storeId > 0 && ! empty( $items ) ) {
            UpdateProductSalesStatsJob::dispatch( $storeId, $items, true );
        }
    }
}
