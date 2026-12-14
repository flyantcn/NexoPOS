<?php

namespace Modules\NsMultiStore\Console\Commands;

use App\Models\Order;
use App\Models\ProductSalesStats;
use App\Services\ProductSalesStatsService;
use Illuminate\Console\Command;

class RebuildProductSalesStatsCommand extends Command
{
    protected $signature = 'ns-multistore:rebuild-product-sales-stats
                            {--store= : 只回填指定门店，不传则回填全部门店}';

    protected $description = '根据已支付订单重建各门店商品销量与销售额统计';

    public function handle( ProductSalesStatsService $service ): int
    {
        $storeOption = $this->option( 'store' );
        $storeId = null;

        if ( $storeOption !== null && $storeOption !== '' ) {
            $storeId = filter_var( $storeOption, FILTER_VALIDATE_INT );

            if ( $storeId === false || $storeId <= 0 ) {
                $this->error( '--store 必须是正整数。' );

                return self::FAILURE;
            }
        }

        ProductSalesStats::query()->truncate();

        $query = Order::query()->where( 'payment_status', Order::PAYMENT_PAID );

        if ( $storeId !== null ) {
            $query->where( 'store_id', $storeId );
        }

        $processedOrders = 0;

        $query->with( 'products' )->chunkById( 500, function ( $orders ) use ( $service, &$processedOrders ) {
            $batch = [];

            foreach ( $orders as $order ) {
                $processedOrders++;
                $orderStoreId = (int) $order->store_id;

                if ( $orderStoreId <= 0 ) {
                    continue;
                }

                foreach ( $order->products as $product ) {
                    if ( $product->status === 'returned' ) {
                        continue;
                    }

                    $productId = (int) $product->product_id;

                    if ( $productId <= 0 ) {
                        continue;
                    }

                    if ( ! isset( $batch[ $orderStoreId ][ $productId ] ) ) {
                        $batch[ $orderStoreId ][ $productId ] = [
                            'product_id' => $productId,
                            'quantity' => 0,
                            'total_price' => 0,
                        ];
                    }

                    $batch[ $orderStoreId ][ $productId ][ 'quantity' ] += (float) $product->quantity;
                    $batch[ $orderStoreId ][ $productId ][ 'total_price' ] += (float) $product->total_price;
                }
            }

            foreach ( $batch as $batchStoreId => $items ) {
                $service->updateStats( (int) $batchStoreId, array_values( $items ), false );
            }
        } );

        $this->info( sprintf(
            '重建完成：处理订单 %d 笔，统计记录 %d 条。',
            $processedOrders,
            ProductSalesStats::query()->count()
        ) );

        return self::SUCCESS;
    }
}
