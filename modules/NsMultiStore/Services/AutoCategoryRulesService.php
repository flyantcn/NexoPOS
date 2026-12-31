<?php

namespace Modules\NsMultiStore\Services;

use App\Exceptions\NotAllowedException;
use App\Jobs\ComputeCategoryProductsJob;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\ProductCategoryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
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

    const TARGET_MANUAL = 'manual';

    const TARGET_SUGGESTED = 'suggested';

    const CHUNK_SIZE = 500;

    const PROGRESS_TTL_SECONDS = 3600;

    public function __construct(
        protected StoreOptionService $storeOptions,
        protected ProductCategoryService $categoryService,
        protected CategorySuggestionService $suggestions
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

        $rule = [
            'mode' => $mode,
            'category_ids' => $categoryIds,
            'include_children' => array_key_exists( 'include_children', $input )
                ? filter_var( $input[ 'include_children' ], FILTER_VALIDATE_BOOLEAN )
                : true,
            'target_category_id' => $targetId > 0 ? $targetId : null,
        ];

        // Suggested-mode fields are only added when used, keeping legacy manual rules byte-identical.
        if ( ( $input[ 'target_mode' ] ?? null ) === self::TARGET_SUGGESTED ) {
            $rule[ 'target_mode' ] = self::TARGET_SUGGESTED;
        }

        if ( isset( $input[ 'target_scope' ] ) && in_array( $input[ 'target_scope' ], [ CategorySuggestionService::SCOPE_STANDARD, CategorySuggestionService::SCOPE_LEGACY ], true ) ) {
            $rule[ 'target_scope' ] = $input[ 'target_scope' ];
        }

        if ( isset( $input[ 'keyword_overrides' ] ) && is_array( $input[ 'keyword_overrides' ] ) ) {
            $overrides = [];

            foreach ( $input[ 'keyword_overrides' ] as $categoryId => $keywords ) {
                if ( ! is_array( $keywords ) ) {
                    continue;
                }

                $clean = array_values( array_unique( array_filter(
                    array_map( fn( $keyword ) => trim( (string) $keyword ), $keywords ),
                    fn( $keyword ) => $keyword !== ''
                ) ) );

                if ( $clean !== [] ) {
                    $overrides[ (int) $categoryId ] = $clean;
                }
            }

            if ( $overrides !== [] ) {
                $rule[ 'keyword_overrides' ] = $overrides;
            }
        }

        if ( isset( $input[ 'suggestion_snapshot' ] ) && is_array( $input[ 'suggestion_snapshot' ] ) ) {
            $snapshot = [];

            foreach ( $input[ 'suggestion_snapshot' ] as $productId => $targetCategoryId ) {
                $productId = (int) $productId;

                if ( $productId <= 0 ) {
                    continue;
                }

                $snapshot[ $productId ] = $targetCategoryId === null || $targetCategoryId === ''
                    ? null
                    : (int) $targetCategoryId;
            }

            if ( $snapshot !== [] ) {
                $rule[ 'suggestion_snapshot' ] = $snapshot;
            }
        }

        return $rule;
    }

    /**
     * Validate store context, category visibility and cycle safety.
     */
    public function validateRule( array $rule ): void
    {
        $storeId = $this->currentStoreId();

        if ( ( $rule[ 'target_mode' ] ?? self::TARGET_MANUAL ) === self::TARGET_SUGGESTED ) {
            $this->validateSuggestedRule( $rule, $storeId );

            return;
        }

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
     * Validate a suggested-mode rule: source scope, optional fallback target and snapshot targets.
     */
    protected function validateSuggestedRule( array $rule, int $storeId ): void
    {
        if ( empty( $rule[ 'category_ids' ] ) ) {
            throw new InvalidArgumentException( __( 'Please select at least one source category.' ) );
        }

        $scope = $rule[ 'target_scope' ] ?? CategorySuggestionService::SCOPE_STANDARD;

        if ( ! in_array( $scope, [ CategorySuggestionService::SCOPE_STANDARD, CategorySuggestionService::SCOPE_LEGACY ], true ) ) {
            throw new InvalidArgumentException( __( 'Invalid target category scope.' ) );
        }

        $visibleIds = ProductCategory::visibleToCurrentStore()->pluck( 'id' )->map( fn( $id ) => (int) $id )->all();

        foreach ( $rule[ 'category_ids' ] as $id ) {
            if ( ! in_array( (int) $id, $visibleIds, true ) ) {
                throw new NotAllowedException( __( 'One or more selected categories are not visible in this store.' ) );
            }
        }

        $selectionIds = $this->resolveSelectionIds( $rule );

        if ( ! empty( $rule[ 'target_category_id' ] ) ) {
            $fallbackId = (int) $rule[ 'target_category_id' ];

            if ( ! in_array( $fallbackId, $visibleIds, true ) ) {
                throw new NotAllowedException( __( 'The target category is not visible in this store.' ) );
            }

            if ( in_array( $fallbackId, $selectionIds, true ) ) {
                throw new InvalidArgumentException( __( 'The target category cannot be a source category or its descendant.' ) );
            }
        }

        $targets = $this->suggestions->availableTargets( $scope, $storeId );

        foreach ( $rule[ 'suggestion_snapshot' ] ?? [] as $targetId ) {
            if ( $targetId !== null && ! isset( $targets[ (int) $targetId ] ) ) {
                throw new NotAllowedException( __( 'The target category is not visible in this store.' ) );
            }
        }

        Log::debug( 'category_auto_rules_validate', [
            'store_id' => $storeId,
            'mode' => $rule[ 'mode' ],
            'target_mode' => self::TARGET_SUGGESTED,
            'target_scope' => $scope,
            'selection_ids' => $selectionIds,
        ] );
    }

    /**
     * Preview affected products (read only).
     */
    public function preview( array $rule, int $page = 1, int $perPage = 15, string $confidence = 'all' ): array
    {
        $rule = $this->normalizeRule( $rule );
        $this->validateRule( $rule );

        if ( ( $rule[ 'target_mode' ] ?? self::TARGET_MANUAL ) === self::TARGET_SUGGESTED ) {
            return $this->previewSuggested( $rule, $page, $perPage, $confidence );
        }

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
     * Cache key holding progress for a queued reclassification token.
     */
    public static function progressCacheKey( string $token ): string
    {
        return 'category-auto-rules-progress:' . $token;
    }

    /**
     * Validate the rule and snapshot its total so the controller can dispatch
     * a queued job and return a progress token immediately.
     */
    public function prepareExecution( array $rule, int $operatorId ): array
    {
        $rule = $this->normalizeRule( $rule );
        $this->validateRule( $rule );

        if ( ( $rule[ 'target_mode' ] ?? self::TARGET_MANUAL ) === self::TARGET_SUGGESTED ) {
            $total = count( $this->suggestionRows( $rule ) );
        } else {
            $total = $this->affectedProductsQuery( $rule )->count();
        }

        $token = Str::random( 24 );

        Cache::put( self::progressCacheKey( $token ), [
            'token' => $token,
            'status' => 'queued',
            'total' => $total,
            'processed' => 0,
            'success' => 0,
            'failed' => 0,
            'updated_chunks' => 0,
            'started_at' => null,
            'updated_at' => now()->toIso8601String(),
        ], now()->addSeconds( self::PROGRESS_TTL_SECONDS ) );

        return [
            'token' => $token,
            'total' => $total,
            'rule' => $rule,
            'store_id' => $this->currentStoreId(),
            'operator_id' => $operatorId,
        ];
    }

    /**
     * Return the progress state for a token, or null when it does not exist.
     */
    public function getProgress( string $token ): ?array
    {
        $state = Cache::get( self::progressCacheKey( $token ) );

        return is_array( $state ) ? $state : null;
    }

    /**
     * Merge the latest chunk counters into the progress cache.
     */
    public function updateProgress( string $token, string $status, int $processed, int $success, int $failed, int $updatedChunks, array $extra = [] ): void
    {
        $key = self::progressCacheKey( $token );
        $state = Cache::get( $key );
        $payload = is_array( $state ) ? $state : [ 'token' => $token ];

        Cache::put( $key, array_merge( $payload, [
            'status' => $status,
            'processed' => $processed,
            'success' => $success,
            'failed' => $failed,
            'updated_chunks' => $updatedChunks,
            'started_at' => $payload[ 'started_at' ] ?? ( $status === 'running' ? now()->toIso8601String() : null ),
            'updated_at' => now()->toIso8601String(),
        ], $extra ), now()->addSeconds( self::PROGRESS_TTL_SECONDS ) );
    }

    /**
     * Execute the reclassification using chunked direct updates.
     * When a progress token is supplied, each chunk updates the progress cache.
     */
    public function execute( array $rule, int $operatorId, ?string $progressToken = null ): array
    {
        $rule = $this->normalizeRule( $rule );
        $this->validateRule( $rule );

        if ( ( $rule[ 'target_mode' ] ?? self::TARGET_MANUAL ) === self::TARGET_SUGGESTED ) {
            return $this->executeSuggested( $rule, $operatorId, $progressToken );
        }

        if ( $progressToken !== null ) {
            $this->updateProgress( $progressToken, 'running', 0, 0, 0, 0 );
        }

        $storeId = $this->currentStoreId();
        $targetId = (int) $rule[ 'target_category_id' ];

        $query = $this->affectedProductsQuery( $rule );
        $total = $query->count();
        $oldCategoryIds = $query->distinct()->pluck( 'category_id' )->map( fn( $id ) => (int) $id )->all();

        $success = 0;
        $failed = 0;
        $updatedChunks = 0;
        $processed = 0;
        $chunkError = null;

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
                $processed += count( $ids );

                if ( $progressToken !== null ) {
                    $this->updateProgress( $progressToken, 'running', $processed, $success, $failed, $updatedChunks );
                }
            } catch ( \Throwable $exception ) {
                $failed += count( $ids );
                $processed += count( $ids );
                $chunkError = $exception->getMessage();

                Log::error( 'category_auto_rules_execute_chunk_failed', [
                    'store_id' => $this->currentStoreId(),
                    'product_ids' => $ids,
                    'error' => $exception->getMessage(),
                ] );

                if ( $progressToken !== null ) {
                    $this->updateProgress( $progressToken, 'failed', $processed, $success, $failed, $updatedChunks, [
                        'error' => $exception->getMessage(),
                    ] );
                }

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

        if ( $progressToken !== null ) {
            $extra = [
                'affected_categories' => $affectedCategories,
                'target_mode' => self::TARGET_MANUAL,
            ];

            if ( $chunkError !== null ) {
                $extra[ 'error' ] = $chunkError;
            }

            $this->updateProgress(
                $progressToken,
                $chunkError !== null ? 'failed' : 'completed',
                $processed,
                $success,
                $failed,
                $updatedChunks,
                $extra
            );
        }

        return [
            'success' => $success,
            'failed' => $failed,
            'total' => $total,
            'affected_categories' => $affectedCategories,
        ];
    }

    /**
     * Return suggestion configuration: targets, editable dictionary and gap categories.
     */
    public function suggestionConfig(): array
    {
        $storeId = $this->currentStoreId();
        $rule = $this->getRule() ?? [];
        $scope = $rule[ 'target_scope' ] ?? CategorySuggestionService::SCOPE_STANDARD;
        $gapCategories = [];

        foreach ( $this->suggestions->gapDefinitions() as $key => $definition ) {
            if ( (int) $definition[ 'parent_id' ] === 0 ) {
                $gapCategories[ $key ] = null;

                continue;
            }

            $existing = ProductCategory::where( 'store_id', $storeId )
                ->where( 'parent_id', $definition[ 'parent_id' ] )
                ->where( 'name', $definition[ 'name' ] )
                ->first();

            $gapCategories[ $key ] = $existing instanceof ProductCategory ? [
                'id' => (int) $existing->id,
                'name' => $existing->name,
                'parent_id' => (int) $existing->parent_id,
            ] : null;
        }

        return [
            'scope' => $scope,
            'standard_roots' => $this->suggestions->standardRootIds(),
            'targets' => array_values( $this->suggestions->availableTargets( $scope, $storeId ) ),
            'dictionary' => $this->suggestions->dictionaryForDisplay( $rule, $storeId ),
            'gap_definitions' => $this->suggestions->gapDefinitions(),
            'gap_categories' => $gapCategories,
            'confidence_levels' => [
                CategorySuggestionService::CONFIDENCE_HIGH,
                CategorySuggestionService::CONFIDENCE_MEDIUM,
                CategorySuggestionService::CONFIDENCE_LOW,
            ],
        ];
    }

    /**
     * Create store-private level-2 categories for the standard tree gaps.
     */
    public function createGapCategories(): array
    {
        return $this->suggestions->ensureGapCategories( $this->currentStoreId(), auth()->id() );
    }

    /**
     * Build suggestion rows for every affected product (read only).
     */
    protected function suggestionRows( array $rule ): array
    {
        $storeId = $this->currentStoreId();
        $scope = $rule[ 'target_scope' ] ?? CategorySuggestionService::SCOPE_STANDARD;
        $targets = $this->suggestions->availableTargets( $scope, $storeId );

        $products = $this->affectedProductsQuery( $rule )
            ->with( 'category' )
            ->orderBy( 'id' )
            ->get();

        return $this->suggestions->suggestCollection( $products, $rule, $storeId, $targets );
    }

    /**
     * Suggested-mode preview with pagination, confidence filter and unmatched list.
     */
    protected function previewSuggested( array $rule, int $page, int $perPage, string $confidence ): array
    {
        $storeId = $this->currentStoreId();
        $scope = $rule[ 'target_scope' ] ?? CategorySuggestionService::SCOPE_STANDARD;
        $rows = $this->suggestionRows( $rule );
        $stats = $this->suggestions->summarize( $rows );

        $filtered = array_values( array_filter( $rows, function ( array $row ) use ( $confidence ): bool {
            if ( $confidence === 'unmatched' ) {
                return ! empty( $row[ 'unmatched' ] );
            }

            if ( in_array( $confidence, [ CategorySuggestionService::CONFIDENCE_HIGH, CategorySuggestionService::CONFIDENCE_MEDIUM, CategorySuggestionService::CONFIDENCE_LOW ], true ) ) {
                return empty( $row[ 'unmatched' ] ) && ( $row[ 'confidence' ] ?? null ) === $confidence;
            }

            return true;
        } ) );

        $perPage = min( 100, max( 1, $perPage ) );
        $page = max( 1, $page );
        $items = array_slice( $filtered, ( $page - 1 ) * $perPage, $perPage );
        $unmatched = array_values( array_filter( $rows, fn( array $row ) => ! empty( $row[ 'unmatched' ] ) && empty( $row[ 'skipped' ] ) ) );

        return [
            'rule' => $rule,
            'total' => count( $filtered ),
            'page' => $page,
            'per_page' => $perPage,
            'items' => $items,
            'stats' => $stats,
            'unmatched_total' => count( $unmatched ),
            'unmatched_items' => array_slice( $unmatched, 0, 50 ),
            'targets' => array_values( $this->suggestions->availableTargets( $scope, $storeId ) ),
            'dictionary' => $this->suggestions->dictionaryForDisplay( $rule, $storeId ),
            'confidence' => $confidence,
        ];
    }

    /**
     * Suggested-mode execution: apply snapshot/suggestions in 500-row chunks, skip unmatched.
     */
    protected function executeSuggested( array $rule, int $operatorId, ?string $progressToken = null ): array
    {
        if ( $progressToken !== null ) {
            $this->updateProgress( $progressToken, 'running', 0, 0, 0, 0 );
        }

        $storeId = $this->currentStoreId();
        $scope = $rule[ 'target_scope' ] ?? CategorySuggestionService::SCOPE_STANDARD;
        $rows = $this->suggestionRows( $rule );
        $stats = $this->suggestions->summarize( $rows );
        $oldCategoryIds = array_values( array_unique( array_map( fn( array $row ) => (int) $row[ 'category_id' ], $rows ) ) );

        $success = 0;
        $failed = 0;
        $updatedChunks = 0;
        $processed = 0;
        $chunkError = null;
        $newCategoryIds = [];

        foreach ( array_chunk( $rows, self::CHUNK_SIZE ) as $chunk ) {
            $updates = [];

            foreach ( $chunk as $row ) {
                if ( ! empty( $row[ 'unmatched' ] ) || empty( $row[ 'suggested_category_id' ] ) ) {
                    continue;
                }

                $targetId = (int) $row[ 'suggested_category_id' ];

                if ( (int) $row[ 'category_id' ] === $targetId ) {
                    continue;
                }

                $updates[ $targetId ][] = (int) $row[ 'id' ];
            }

            $processed += count( $chunk );

            if ( $updates === [] ) {
                if ( $progressToken !== null ) {
                    $this->updateProgress( $progressToken, 'running', $processed, $success, $failed, $updatedChunks );
                }

                continue;
            }

            try {
                DB::transaction( function () use ( $updates ): void {
                    foreach ( $updates as $targetId => $ids ) {
                        Product::withoutGlobalScopes()
                            ->whereIn( 'id', $ids )
                            ->where( 'category_id', '!=', $targetId )
                            ->update( [ 'category_id' => $targetId ] );
                    }
                } );

                foreach ( $updates as $targetId => $ids ) {
                    $newCategoryIds[ (int) $targetId ] = true;
                    $success += count( $ids );
                }

                $updatedChunks++;

                if ( $progressToken !== null ) {
                    $this->updateProgress( $progressToken, 'running', $processed, $success, $failed, $updatedChunks );
                }
            } catch ( \Throwable $exception ) {
                $failed += array_sum( array_map( 'count', $updates ) );
                $chunkError = $exception->getMessage();

                Log::error( 'category_auto_rules_execute_chunk_failed', [
                    'store_id' => $storeId,
                    'product_ids' => array_merge( ...array_values( $updates ) ),
                    'error' => $exception->getMessage(),
                ] );

                if ( $progressToken !== null ) {
                    $this->updateProgress( $progressToken, 'failed', $processed, $success, $failed, $updatedChunks, [
                        'error' => $exception->getMessage(),
                    ] );
                }

                // Previously committed chunks remain, so retrying the same snapshot is idempotent.
                break;
            }
        }

        $affectedCategories = array_values( array_unique( array_merge( $oldCategoryIds, array_keys( $newCategoryIds ) ) ) );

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
            'target_mode' => self::TARGET_SUGGESTED,
            'target_scope' => $scope,
            'total' => $stats[ 'total' ],
            'success' => $success,
            'failed' => $failed,
            'unmatched' => $stats[ 'unmatched' ],
            'confidence' => $stats[ 'confidence' ],
            'suggested_summary' => $stats[ 'by_category' ],
            'updated_chunks' => $updatedChunks,
            'affected_categories' => $affectedCategories,
        ] );

        if ( $progressToken !== null ) {
            $extra = [
                'affected_categories' => $affectedCategories,
                'target_mode' => self::TARGET_SUGGESTED,
                'unmatched' => $stats[ 'unmatched' ],
            ];

            if ( $chunkError !== null ) {
                $extra[ 'error' ] = $chunkError;
            }

            $this->updateProgress(
                $progressToken,
                $chunkError !== null ? 'failed' : 'completed',
                $processed,
                $success,
                $failed,
                $updatedChunks,
                $extra
            );
        }

        return [
            'success' => $success,
            'failed' => $failed,
            'total' => $stats[ 'total' ],
            'unmatched' => $stats[ 'unmatched' ],
            'affected_categories' => $affectedCategories,
            'target_mode' => self::TARGET_SUGGESTED,
        ];
    }

    /**
     * Build the query selecting products that should be moved.
     */
    protected function affectedProductsQuery( array $rule ): Builder
    {
        $selectionIds = $this->resolveSelectionIds( $rule );

        $query = Product::withoutGlobalScopes()
            ->where( 'scope', 'store' )
            ->where( 'store_id', $this->currentStoreId() );

        if ( ( $rule[ 'target_mode' ] ?? self::TARGET_MANUAL ) === self::TARGET_MANUAL ) {
            $query->where( 'category_id', '!=', (int) $rule[ 'target_category_id' ] );
        }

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
