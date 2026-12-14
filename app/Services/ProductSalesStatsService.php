<?php

namespace App\Services;

use App\Models\ProductSalesStats;
use Illuminate\Support\Facades\DB;

class ProductSalesStatsService
{
    /**
     * Apply a set of order lines to the per-store sales counters.
     *
     * @param array $items Each entry holds product_id, quantity and total_price.
     */
    public function updateStats( int $storeId, array $items, bool $isRefund = false ): void
    {
        if ( $storeId <= 0 || empty( $items ) ) {
            return;
        }

        DB::transaction( function () use ( $storeId, $items, $isRefund ) {
            foreach ( $items as $item ) {
                $productId = (int) ( $item[ 'product_id' ] ?? 0 );
                $quantity = (int) ( $item[ 'quantity' ] ?? 0 );
                $totalSales = (float) ( $item[ 'total_price' ] ?? 0 );

                if ( $productId <= 0 ) {
                    continue;
                }

                if ( ! $isRefund ) {
                    $stats = ProductSalesStats::firstOrCreate( [
                        'product_id' => $productId,
                        'store_id' => $storeId,
                    ] );

                    if ( $quantity !== 0 ) {
                        $stats->increment( 'total_sold', $quantity );
                    }

                    if ( $totalSales != 0 ) {
                        $stats->increment( 'total_sales', $totalSales );
                    }

                    continue;
                }

                /**
                 * Refunds must never push a counter below zero. Locking the row
                 * keeps concurrent refunds from racing on the clamped value.
                 */
                $stats = ProductSalesStats::where( 'product_id', $productId )
                    ->where( 'store_id', $storeId )
                    ->lockForUpdate()
                    ->first();

                if ( ! $stats ) {
                    continue;
                }

                $stats->total_sold = max( 0, (int) $stats->total_sold - $quantity );
                $stats->total_sales = max( 0, (float) $stats->total_sales - $totalSales );
                $stats->save();
            }
        } );
    }
}
