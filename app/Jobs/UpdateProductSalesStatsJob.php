<?php

namespace App\Jobs;

use App\Services\ProductSalesStatsService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class UpdateProductSalesStatsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(
        public int $storeId,
        public array $items,
        public bool $isRefund = false
    ) {}

    public function handle( ProductSalesStatsService $service ): void
    {
        $service->updateStats( $this->storeId, $this->items, $this->isRefund );
    }
}
