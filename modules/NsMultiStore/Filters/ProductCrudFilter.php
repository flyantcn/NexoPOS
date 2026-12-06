<?php

namespace Modules\NsMultiStore\Filters;

use App\Crud\ProductCrud;
use App\Events\CrudHookEvent;
use Modules\NsMultiStore\Services\StoreService;

/**
 * Extends the core products CRUD with the multi store isolation.
 *
 * - Local products (store_id = N): visible only to that store (and chain siblings)
 * - Global products (store_id IS NULL): visible only if published to the store (nexopos_store_products.is_active = true)
 */
class ProductCrudFilter
{
    public function __construct(
        protected StoreService $storeService
    ) {
    }

    /**
     * Join and filter the products query for the current store.
     */
    public function joinAndFilterProducts(CrudHookEvent $event): void
    {
        if (!$event->crud instanceof ProductCrud) {
            return;
        }

        $currentStoreId = app('current_store_id');
        $visibleStoreIds = app('visible_store_ids');

        // 如果是命令行或没绑定的特殊场景，放行（理论上 HTTP 不会走到这）
        if (empty($visibleStoreIds)) {
            return;
        }

        $query = $event->query;

        // 三层 scope 手动过滤
        $query->where(function ($q) use ($visibleStoreIds, $currentStoreId) {
            // 1. platform：全局池 + 已上架
            $q->where(function ($sub) use ($currentStoreId) {
                $sub->where('nexopos_products.scope', 'platform')
                    ->whereNull('nexopos_products.store_id')
                    ->whereExists(function ($exists) use ($currentStoreId) {
                        $exists->from('nexopos_store_products')
                            ->whereColumn('nexopos_store_products.product_id', 'nexopos_products.id')
                            ->where('nexopos_store_products.store_id', $currentStoreId)
                            ->where('nexopos_store_products.is_active', true);
                    });
            });

            // 2. chain：连锁共享
            $q->orWhere(function ($sub) use ($visibleStoreIds) {
                $sub->where('nexopos_products.scope', 'chain')
                    ->whereIn('nexopos_products.store_id', $visibleStoreIds);
            });

            // 3. store：本店私有
            $q->orWhere(function ($sub) use ($currentStoreId) {
                $sub->where('nexopos_products.scope', 'store')
                    ->where('nexopos_products.store_id', $currentStoreId);
            });
        });
    }
}