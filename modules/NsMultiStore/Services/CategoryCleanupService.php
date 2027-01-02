<?php

namespace Modules\NsMultiStore\Services;

use App\Events\ProductCategoryBeforeDeletedEvent;
use App\Models\Product;
use App\Models\ProductCategory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Read-only analysis and guarded cleanup of store-visible product categories.
 *
 * Platform / non-store-private categories (store_id = NULL, including the
 * standard 268-318 range and legacy ranges such as 1-53) are always read-only.
 * Deletion additionally requires no product, order snapshot, coupon, child or
 * scale-range references.
 */
class CategoryCleanupService
{
    const PLATFORM_MIN_ID = 268;

    const PLATFORM_MAX_ID = 318;

    const KIND_PLATFORM = 'platform';

    const KIND_NOISE_EMPTY = 'noise-empty';

    const KIND_NOISE_HAS_PRODUCTS = 'noise-has-products';

    const KIND_EMPTY = 'empty';

    const KIND_DUPLICATE = 'duplicate';

    const KIND_IN_USE = 'in-use';

    const ACTION_DISABLE = 'disable';

    const ACTION_DELETE = 'delete';

    /**
     * Noise category name patterns (non-semantic buckets and price buckets).
     */
    const NOISE_PATTERNS = [
        '/测试/u',
        '/扩展/u',
        '/停产/u',
        '/不显示/u',
        '/常用商品/u',
        '/历史活动/u',
        '/^无$/u',
        '/^新分类/u',
        '/^\d+\s*-\s*\d+\s*元$/u',
    ];

    public function isPlatformCategory( ProductCategory $category ): bool
    {
        // Any category without an owning store is not store-private: this covers
        // the standard 268-318 range as well as legacy shared categories (1-53).
        return $category->store_id === null;
    }

    public function isNoiseName( string $name ): bool
    {
        foreach ( self::NOISE_PATTERNS as $pattern ) {
            if ( preg_match( $pattern, $name ) === 1 ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Analyze every category visible to the current store.
     *
     * @return array{items: array<int, array>, summary: array<string, int>}
     */
    public function analyze(): array
    {
        $storeId = app()->bound( 'current_store_id' ) ? (int) app( 'current_store_id' ) : null;
        $categories = ProductCategory::visibleToCurrentStore()->orderBy( 'id' )->get();

        $productCounts = Product::withoutGlobalScopes()
            ->where( 'scope', 'store' )
            ->when( $storeId !== null, fn( $query ) => $query->where( 'store_id', $storeId ) )
            ->selectRaw( 'category_id, COUNT(*) as aggregate' )
            ->groupBy( 'category_id' )
            ->pluck( 'aggregate', 'category_id' );

        $orderRefs = DB::table( 'nexopos_orders_products' )
            ->selectRaw( 'product_category_id, COUNT(*) as aggregate' )
            ->groupBy( 'product_category_id' )
            ->pluck( 'aggregate', 'product_category_id' );

        $couponRefs = DB::table( 'nexopos_coupons_categories' )
            ->selectRaw( 'category_id, COUNT(*) as aggregate' )
            ->groupBy( 'category_id' )
            ->pluck( 'aggregate', 'category_id' );

        $childRefs = ProductCategory::where( 'parent_id', '>', 0 )
            ->selectRaw( 'parent_id, COUNT(*) as aggregate' )
            ->groupBy( 'parent_id' )
            ->pluck( 'aggregate', 'parent_id' );

        $scaleRangeIds = ProductCategory::whereNotNull( 'scale_range_id' )
            ->where( 'scale_range_id', '>', 0 )
            ->pluck( 'id' )
            ->all();

        $names = [];

        foreach ( $categories as $category ) {
            $names[ (int) $category->id ] = (string) $category->name;
        }

        $items = [];
        $summary = [
            'total' => 0,
            'cleanable' => 0,
            'empty' => 0,
            'noise_empty' => 0,
            'noise_has_products' => 0,
            'duplicate' => 0,
            'in_use' => 0,
            'platform' => 0,
        ];

        foreach ( $categories as $category ) {
            $id = (int) $category->id;
            $name = (string) $category->name;
            $productsCount = (int) ( $productCounts[ $id ] ?? 0 );
            $isPlatform = $this->isPlatformCategory( $category );
            $noise = $this->isNoiseName( $name );

            [ $kind, $action, $reason ] = $this->classify(
                $id,
                $name,
                $productsCount,
                $isPlatform,
                $noise,
                $names
            );

            $blockers = $this->deleteBlockers(
                $category,
                $productsCount,
                (int) ( $orderRefs[ $id ] ?? 0 ),
                (int) ( $couponRefs[ $id ] ?? 0 ),
                (int) ( $childRefs[ $id ] ?? 0 ),
                in_array( $id, $scaleRangeIds, true )
            );

            $items[] = [
                'id' => $id,
                'name' => $name,
                'parent_id' => $category->parent_id === null ? null : (int) $category->parent_id,
                'store_id' => $category->store_id === null ? null : (int) $category->store_id,
                'displays_on_pos' => (int) $category->displays_on_pos,
                'products_count' => $productsCount,
                'is_platform' => $isPlatform,
                'analysis_kind' => $kind,
                'recommended_action' => $action,
                'reason' => $reason,
                'can_disable' => ! $isPlatform,
                'can_delete' => $blockers === [],
                'delete_blockers' => $blockers,
            ];

            $summary[ 'total' ]++;

            if ( $kind === self::KIND_PLATFORM ) {
                $summary[ 'platform' ]++;
            } elseif ( $kind === self::KIND_NOISE_EMPTY ) {
                $summary[ 'noise_empty' ]++;
                $summary[ 'cleanable' ]++;
            } elseif ( $kind === self::KIND_NOISE_HAS_PRODUCTS ) {
                $summary[ 'noise_has_products' ]++;
            } elseif ( $kind === self::KIND_EMPTY ) {
                $summary[ 'empty' ]++;
                $summary[ 'cleanable' ]++;
            } elseif ( $kind === self::KIND_DUPLICATE ) {
                $summary[ 'duplicate' ]++;
            } else {
                $summary[ 'in_use' ]++;
            }
        }

        return [
            'items' => $items,
            'summary' => $summary,
        ];
    }

    /**
     * Disable (displays_on_pos = 0) or delete the requested category ids.
     *
     * @return array{success: int, failed: int, details: array<int, array>}
     */
    public function execute( array $ids, string $action, int $operatorId ): array
    {
        $action = $action === self::ACTION_DELETE ? self::ACTION_DELETE : self::ACTION_DISABLE;
        $ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), fn( int $id ) => $id > 0 ) ) );

        $categories = ProductCategory::visibleToCurrentStore()
            ->whereIn( 'id', $ids )
            ->get()
            ->keyBy( 'id' );

        $success = 0;
        $failed = 0;
        $details = [];

        foreach ( $ids as $id ) {
            $category = $categories->get( $id );

            if ( ! $category instanceof ProductCategory ) {
                $failed++;
                $details[] = [ 'id' => $id, 'status' => 'failed', 'reason' => '分类不存在或不属于当前店铺可见范围' ];

                continue;
            }

            if ( $this->isPlatformCategory( $category ) ) {
                $failed++;
                $details[] = [ 'id' => $id, 'name' => $category->name, 'status' => 'failed', 'reason' => '平台级/非店铺私有分类不可操作' ];

                continue;
            }

            if ( $action === self::ACTION_DISABLE ) {
                $category->update( [ 'displays_on_pos' => 0 ] );
                $success++;
                $details[] = [ 'id' => $id, 'name' => $category->name, 'status' => 'success' ];

                continue;
            }

            $productsCount = Product::withoutGlobalScopes()->where( 'category_id', $id )->count();
            $orderCount = DB::table( 'nexopos_orders_products' )->where( 'product_category_id', $id )->count();
            $couponCount = DB::table( 'nexopos_coupons_categories' )->where( 'category_id', $id )->count();
            $childCount = ProductCategory::where( 'parent_id', $id )->count();
            $hasScaleRange = (int) $category->scale_range_id > 0;

            $blockers = $this->deleteBlockers(
                $category,
                $productsCount,
                $orderCount,
                $couponCount,
                $childCount,
                $hasScaleRange
            );

            if ( $blockers !== [] ) {
                $failed++;
                $details[] = [
                    'id' => $id,
                    'name' => $category->name,
                    'status' => 'failed',
                    'reason' => implode( '；', $blockers ),
                ];

                continue;
            }

            // Second check inside a transaction to guard against concurrent product assignment.
            $deleted = DB::transaction( function () use ( $id ): bool {
                $locked = ProductCategory::where( 'id', $id )->lockForUpdate()->first();

                if ( ! $locked instanceof ProductCategory || $this->isPlatformCategory( $locked ) ) {
                    return false;
                }

                if ( Product::withoutGlobalScopes()->where( 'category_id', $id )->exists() ) {
                    return false;
                }

                ProductCategoryBeforeDeletedEvent::dispatch( $locked );

                return (bool) $locked->delete();
            } );

            if ( ! $deleted ) {
                $failed++;
                $details[] = [ 'id' => $id, 'name' => $category->name, 'status' => 'failed', 'reason' => '删除前二次校验未通过，分类可能已被引用' ];

                continue;
            }

            $success++;
            $details[] = [ 'id' => $id, 'name' => $category->name, 'status' => 'success' ];
        }

        Log::info( 'category_cleanup', [
            'action' => $action,
            'ids' => $ids,
            'operator_id' => $operatorId,
            'success' => $success,
            'failed' => $failed,
            'details' => $details,
        ] );

        return [
            'action' => $action,
            'success' => $success,
            'failed' => $failed,
            'details' => $details,
        ];
    }

    /**
     * @param  array<int, string>                  $names
     * @return array{0:string, 1:string, 2:string}
     */
    protected function classify(
        int $id,
        string $name,
        int $productsCount,
        bool $isPlatform,
        bool $noise,
        array $names
    ): array {
        if ( $isPlatform ) {
            return [ self::KIND_PLATFORM, 'none', '平台级/非店铺私有分类，不可停用或删除' ];
        }

        if ( $noise && $productsCount === 0 ) {
            return [ self::KIND_NOISE_EMPTY, 'disable', '噪声类空分类，无商品，建议停用或删除' ];
        }

        if ( $noise ) {
            return [ self::KIND_NOISE_HAS_PRODUCTS, 'none', '噪声类但有商品，停用后 POS 分类筛选不可见此分类商品' ];
        }

        if ( $productsCount === 0 ) {
            return [ self::KIND_EMPTY, 'disable', '空分类，无商品，建议停用（空的可选删除）' ];
        }

        $duplicate = $this->duplicateReason( $id, $name, $names );

        if ( $duplicate !== null ) {
            return [ self::KIND_DUPLICATE, 'none', $duplicate ];
        }

        if ( $id === 2 ) {
            return [ self::KIND_IN_USE, 'keep', '默认分类，有商品，保留' ];
        }

        return [ self::KIND_IN_USE, 'keep', '在用分类，保留' ];
    }

    /**
     * @param array<int, string> $names
     */
    protected function duplicateReason( int $id, string $name, array $names ): ?string
    {
        foreach ( $names as $otherId => $otherName ) {
            if ( $otherId === $id ) {
                continue;
            }

            if ( $otherName === $name ) {
                return sprintf( '名称与 %d %s 重复', $otherId, $otherName );
            }

            if (
                mb_strlen( $name ) >= 2
                && ( $otherName === $name . '类' || $otherName === $name . '品' || $name === $otherName . '类' || $name === $otherName . '品' )
            ) {
                return sprintf( '名称与 %d %s 近似重复', $otherId, $otherName );
            }
        }

        return null;
    }

    /**
     * @return string[]
     */
    protected function deleteBlockers(
        ProductCategory $category,
        int $productsCount,
        int $orderCount,
        int $couponCount,
        int $childCount,
        bool $hasScaleRange
    ): array {
        $blockers = [];

        if ( $this->isPlatformCategory( $category ) ) {
            $blockers[] = '平台级/非店铺私有分类不可删除';
        }

        if ( $productsCount > 0 ) {
            $blockers[] = sprintf( '该分类下有 %d 个商品，无法删除', $productsCount );
        }

        if ( $orderCount > 0 ) {
            $blockers[] = sprintf( '历史订单快照引用 %d 条，无法删除', $orderCount );
        }

        if ( $couponCount > 0 ) {
            $blockers[] = sprintf( '优惠券分类引用 %d 条，无法删除', $couponCount );
        }

        if ( $childCount > 0 ) {
            $blockers[] = sprintf( '存在 %d 个子分类，无法删除', $childCount );
        }

        if ( $hasScaleRange ) {
            $blockers[] = '存在量程引用，无法删除';
        }

        return $blockers;
    }
}
