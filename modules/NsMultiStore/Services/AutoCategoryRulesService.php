<?php

namespace Modules\NsMultiStore\Services;

use App\Exceptions\NotAllowedException;
use App\Jobs\ComputeCategoryProductsJob;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\ProductCategoryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Store-scoped automatic category reclassification rules.
 *
 * Rules are persisted in the current store's options as JSON and executed
 * manually (preview -> execute). Only products belonging to the current store
 * (scope=store, store_id=current_store_id) are ever touched.
 */
class AutoCategoryRulesService
{
    const MODE_INCLUDE = 'include';

    const MODE_EXCLUDE = 'exclude';

    const CHUNK_SIZE = 500;

    public function __construct(
        protected StoreOptionService $storeOptions,
        protected ProductCategoryService $categoryService
    ) {}

    /**
     * Read the saved rule for the current store.
     */
    public function getRule(): ?array
    {
        $raw = $this->storeOptions->get( StoreOptionService::KEY_AUTO_CATEGORY_RULES );

        if ( ! is_string( $raw ) || trim( $raw ) === '' ) {
            return null;
        }

        $decoded = json_decode( $raw, true );

        return is_array( $decoded ) ? $this->normalizeRule( $decoded ) : null;
    }

    /**
     * Persist a rule for the current store.
     */
    public function saveRule( array $input ): array
    {
        $rule = $this->normalizeRule( $input );

        $this->validateRule( $rule );

        $this->storeOptions->set(
            StoreOptionService::KEY_AUTO_CATEGORY_RULES,
            json_encode( $rule )
        );

        return $rule;
    }

    /**
     * Normalize client input into the canonical rule shape.
     */
    public function normalizeRule( array $input ): array
    {
        $mode = in_array( $input[ 'mode' ] ?? null, [ self::MODE_INCLUDE, self::MODE_EXCLUDE ], true )
            ? $input[ 'mode' ]
            : self::MODE_INCLUDE;

        $rawIds = $input[ 'category_ids' ] ?? [];

        if ( ! is_array( $rawIds ) ) {
            $rawIds = [];
        }

        $categoryIds = array_values( array_unique( array_filter(
            array_map( fn( $id ) => (int) $id, $rawIds ),
            fn( $id ) => $id > 0
        ) ) );

        $targetId = (int) ( $input[ 'target_category_id' ] ?? 0 );

        return [
            'mode' => $mode,
            'category_ids' => $categoryIds,
            'include_children' => array_key_exists( 'include_children', $input )
                ? filter_var( $input[ 'include_children' ], FILTER_VALIDATE_BOOLEAN )
                : true,
            'target_category_id' => $targetId > 0 ? $targetId : null,
        ];
    }

    /**
     * Validate store context, category visibility and cycle safety.
     */
    public function validateRule( array $rule ): void
    {
        $storeId = $this->currentStoreId();

        if ( empty( $rule[ 'category_ids' ] ) ) {
            throw new InvalidArgumentException( __( 'Please select at least one source category.' ) );
        }

        if ( empty( $rule[ 'target_category_id' ] ) ) {
            throw new InvalidArgumentException( __( 'Please select a target category.' ) );
        }

        $visibleIds = ProductCategory::visibleToCurrentStore()->pluck( 'id' )->map( fn( $id ) => (int) $id )->all();

        foreach ( $rule[ 'category_ids' ] as $id ) {
            if ( ! in_array( $id, $visibleIds, true ) ) {
                throw new NotAllowedException( __( 'One or more selected categories are not visible in this store.' ) );
            }
        }

        if ( ! in_array( (int) $rule[ 'target_category_id' ], $visibleIds, true ) ) {
            throw new NotAllowedException( __( 'The target category is not visible in this store.' ) );
        }

        $selectionIds = $this->resolveSelectionIds( $rule );

        if ( in_array( (int) $rule[ 'target_category_id' ], $selectionIds, true ) ) {
            throw new InvalidArgumentException( __( 'The target category cannot be a source category or its descendant.' ) );
        }

        Log::debug( 'category_auto_rules_validate', [
            'store_id' => $storeId,
            'mode' => $rule[ 'mode' ],
            'selection_ids' => $selectionIds,
            'target_category_id' => $rule[ 'target_category_id' ],
        ] );
    }

    /**
     * Preview affected products (read only).
     */
    public function preview( array $rule, int $page = 1, int $perPage = 15 ): array
    {
        $rule = $this->normalizeRule( $rule );
        $this->validateRule( $rule );

        $query = $this->affectedProductsQuery( $rule );
        $total = $query->count();

        $items = $query->with( 'category' )
            ->orderBy( 'id' )
            ->forPage( max( 1, $page ), min( 100, max( 1, $perPage ) ) )
            ->get()
            ->map( fn( Product $product ) => [
                'id' => (int) $product->id,
                'name' => $product->name,
                'barcode' => $product->barcode,
                'category_id' => (int) $product->category_id,
                'category_name' => $product->category?->name ?? __( 'Unassigned' ),
                'store_id' => $product->store_id === null ? null : (int) $product->store_id,
            ] )
            ->all();

        return [
            'rule' => $rule,
            'total' => $total,
            'page' => max( 1, $page ),
            'per_page' => min( 100, max( 1, $perPage ) ),
            'items' => $items,
        ];
    }

    /**
     * Execute the reclassification using chunked direct updates.
     */
    public function execute( array $rule, int $operatorId ): array
    {
        $rule = $this->normalizeRule( $rule );
        $this->validateRule( $rule );

        $storeId = $this->currentStoreId();
        $targetId = (int) $rule[ 'target_category_id' ];

        $query = $this->affectedProductsQuery( $rule );
        $total = $query->count();
        $oldCategoryIds = $query->distinct()->pluck( 'category_id' )->map( fn( $id ) => (int) $id )->all();

        $success = 0;
        $failed = 0;
        $updatedChunks = 0;

        $lastId = 0;

        while ( true ) {
            $products = ( clone $query )
                ->where( 'id', '>', $lastId )
                ->orderBy( 'id' )
                ->limit( self::CHUNK_SIZE )
                ->get();

            if ( $products->isEmpty() ) {
                break;
            }

            $ids = $products->pluck( 'id' )->all();

            try {
                DB::transaction( function () use ( $ids, $targetId ): void {
                    Product::withoutGlobalScopes()
                        ->whereIn( 'id', $ids )
                        ->where( 'category_id', '!=', $targetId )
                        ->update( [ 'category_id' => $targetId ] );
                } );

                $success += count( $ids );
                $updatedChunks++;
            } catch ( \Throwable $exception ) {
                $failed += count( $ids );

                Log::error( 'category_auto_rules_execute_chunk_failed', [
                    'store_id' => $this->currentStoreId(),
                    'product_ids' => $ids,
                    'error' => $exception->getMessage(),
                ] );

                // Stop further chunks; previously committed chunks remain (partial success, idempotent retry).
                break;
            }

            $lastId = (int) end( $ids );
        }

        $affectedCategories = array_values( array_unique( array_merge( $oldCategoryIds, [ $targetId ] ) ) );

        foreach ( $affectedCategories as $categoryId ) {
            $category = ProductCategory::find( $categoryId );

            if ( $category instanceof ProductCategory ) {
                ComputeCategoryProductsJob::dispatch( $category );
            }
        }

        Log::info( 'category_auto_rules_execute', [
            'operator_id' => $operatorId,
            'store_id' => $storeId,
            'rule' => $rule,
            'total' => $total,
            'success' => $success,
            'failed' => $failed,
            'updated_chunks' => $updatedChunks,
            'affected_categories' => $affectedCategories,
        ] );

        return [
            'success' => $success,
            'failed' => $failed,
            'total' => $total,
            'affected_categories' => $affectedCategories,
        ];
    }

    /**
     * Build the query selecting products that should be moved.
     */
    protected function affectedProductsQuery( array $rule ): Builder
    {
        $selectionIds = $this->resolveSelectionIds( $rule );
        $targetId = (int) $rule[ 'target_category_id' ];

        $query = Product::withoutGlobalScopes()
            ->where( 'scope', 'store' )
            ->where( 'store_id', $this->currentStoreId() )
            ->where( 'category_id', '!=', $targetId );

        if ( $rule[ 'mode' ] === self::MODE_EXCLUDE ) {
            $query->whereNotIn( 'category_id', $selectionIds );
        } else {
            $query->whereIn( 'category_id', $selectionIds );
        }

        return $query;
    }

    /**
     * Resolve selected categories into the concrete set of category ids.
     */
    protected function resolveSelectionIds( array $rule ): array
    {
        $ids = $rule[ 'category_ids' ];

        if ( empty( $rule[ 'include_children' ] ) ) {
            return $ids;
        }

        $all = [];

        foreach ( $ids as $id ) {
            $all = array_merge( $all, $this->categoryService->getCategoryChildrens( $id ) );
        }

        return array_values( array_unique( array_map( 'intval', $all ) ) );
    }

    /**
     * Resolve the current store id from the request context.
     */
    protected function currentStoreId(): int
    {
        $storeId = app()->bound( 'current_store_id' ) ? app( 'current_store_id' ) : null;

        if ( $storeId === null ) {
            throw new NotAllowedException( __( '无法识别当前店铺上下文，请刷新页面后重新选择店铺。' ) );
        }

        return (int) $storeId;
    }
}
