<?php

namespace Modules\NsMultiStore\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Modules\NsMultiStore\Services\StoreService;

/**
 * Restrict every query of a store scoped model to the stores visible for the
 * current request.
 *
 * The visible stores are resolved from the container, therefore:
 * - on a dashboard request, the stores computed by the "ResolveCurrentStore"
 *   middleware are used. A single or franchise store only sees itself, while
 *   a chain store also sees the other chain stores of its brand so stock can
 *   be shared across them;
 * - on console commands and scheduled tasks, the list is empty and no filter
 *   is applied so that global maintenance operations keep working.
 */
class StoreScope implements Scope
{
    public function __construct(
        protected StoreService $storeService
    ) {}

    public function apply( Builder $builder, Model $model ): void
    {
        $storeIds = app()->bound( 'visible_store_ids' ) ? app( 'visible_store_ids' ) : [];

        if ( empty( $storeIds ) ) {
            // 只有命令行任务（如 sync 脚本、migrate）才放行全表
            if ( app()->runningInConsole() ) {
                return;
            }

            // Web 请求（无论是否登录），只要没有 store 上下文，强制返回空集，绝对防泄露
            $builder->whereRaw( '1 = 0' );

            return;
        }

        if ( ! empty( $storeIds ) ) {
            // 商品表特殊处理：
            // - 本店/连锁店本地商品 (store_id IN visible_store_ids)
            // - 全局商品池 (store_id IS NULL) 必须已上架到当前店
            if ( $model->getTable() === 'nexopos_products' ) {
                $currentStoreId = app()->bound( 'current_store_id' ) ? app( 'current_store_id' ) : null;

                if ( $currentStoreId === null ) {
                    // CLI / 未登录：不过滤
                    return;
                }

                $builder->where( function ( $q ) use ( $storeIds, $currentStoreId ) {
                    // 1. platform：全局池 + 已上架到本店
                    $q->where( function ( $sub ) use ( $currentStoreId ) {
                        $sub->where( 'nexopos_products.scope', 'platform' )
                            ->whereNull( 'nexopos_products.store_id' )
                            ->where( 'nexopos_products.status', 'available' )
                            ->whereExists( function ( $exists ) use ( $currentStoreId ) {
                                $exists->from( 'nexopos_store_products' )
                                    ->whereColumn( 'nexopos_store_products.product_id', 'nexopos_products.id' )
                                    ->where( 'nexopos_store_products.store_id', $currentStoreId )
                                    ->where( 'nexopos_store_products.is_active', true );
                            } );
                    } );

                    // 2. chain：可见连锁体系内的商品
                    $q->orWhere( function ( $sub ) use ( $storeIds ) {
                        $sub->where( 'nexopos_products.scope', 'chain' )
                            ->whereIn( 'nexopos_products.store_id', $storeIds )
                            ->where( 'nexopos_products.status', 'available' );
                    } );

                    // 3. store：仅本店
                    $q->orWhere( function ( $sub ) use ( $currentStoreId ) {
                        $sub->where( 'nexopos_products.scope', 'store' )
                            ->where( 'nexopos_products.store_id', $currentStoreId )
                            ->where( 'nexopos_products.status', 'available' );
                    } );
                } );

                return;
            } else {
                $builder->whereIn( $model->getTable() . '.store_id', $storeIds );
            }
        }
    }
}
