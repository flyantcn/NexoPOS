<?php

/**
 * NexoPOS Controller
 *
 * @since  1.0
 **/

namespace App\Http\Controllers\Dashboard;

use App\Crud\GlobalProductHistoryCrud;
use App\Crud\ProductCategoryCrud;
use App\Events\ApplyHideCategoriesEvent;
use App\Exceptions\NotAllowedException;
use App\Exceptions\NotFoundException;
use App\Http\Controllers\DashboardController;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\DateService;
use App\Services\PosPinnedProductService;
use App\Services\ProductCategoryService;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Modules\NsMultiStore\Services\PosOrderService;
use Modules\NsMultiStore\Services\StoreOptionService;
use Modules\NsMultiStore\Services\StoreService;

class CategoryController extends DashboardController
{
    public function __construct(
        protected ProductCategoryService $categoryService,
        protected DateService $dateService,
        protected PosPinnedProductService $pinnedProductService
    ) {
        // ...
    }

    public function get( $id = null )
    {
        if ( ! empty( $id ) ) {
            $category = ProductCategory::find( $id );
            if ( ! $category instanceof ProductCategory ) {
                throw new Exception( __( 'Unable to find the category using the provided identifier' ) );
            }

            return $category;
        }

        if ( request()->query( 'parent' ) === 'true' ) {
            return ProductCategory::where( 'parent_id', null )->get();
        }

        return ProductCategory::get();
    }

    /**
     * try to delete a category using the provided
     * id
     *
     * @param number id
     * @return json
     */
    public function delete( $id )
    {
        $category = ProductCategory::find( $id );

        if ( $category instanceof ProductCategory ) {
            /**
             * prevent deleting a category
             * which might have some categories
             * linked to it.
             */
            if ( $category->subCategories->count() > 0 ) {
                throw new NotFoundException( __( 'Can\'t delete a category having sub categories linked to it.' ) );
            }

            $category->delete();

            return [
                'status' => 'success',
                'message' => __( 'The category has been deleted.' ),
            ];
        }

        throw new NotFoundException( __( 'Unable to find the category using the provided identifier.' ) );
    }

    /**
     * create a category using the provided
     * form data
     *
     * @param Request
     * @return json
     */
    public function post( Request $request ) // must be a specific form request with a validation
    {
        /**
         * let's retrieve if the parent exists
         */
        $parentCategory = ProductCategory::find( $request->input( 'parent_id' ) );
        if ( ! $parentCategory instanceof ProductCategory && intval( $request->input( 'parent_id' ) ) !== 0 ) {
            throw new NotFoundException( __( 'Unable to find the attached category parent' ) );
        }

        $fields = $request->only( [ 'name', 'parent_id', 'description', 'media_id' ] );
        if ( empty( $fields ) ) {
            throw new NotFoundException( __( 'Unable to proceed. The request doesn\'t provide enough data which could be handled' ) );
        }

        $category = new ProductCategory;

        foreach ( $fields as $name => $field ) {
            $category->$name = $field;
        }

        $category->author_id = Auth::id();
        $category->save();

        return [
            'status' => 'success',
            'message' => __( 'The category has been correctly saved' ),
            'data' => compact( 'category' ),
        ];
    }

    /**
     * edit existing category using
     * the provided ID
     *
     * @param int category id
     * @return json
     */
    public function put( $id, Request $request ) // must use a specific request which include a validation
    {
        /**
         * @todo we should make sure the parent id
         * is not similar to the current category
         * id. We could also check circular categories
         */
        $category = ProductCategory::find( $id );
        if ( ! $category instanceof ProductCategory && $request->input( 'parent_id' ) !== 0 ) {
            throw new NotFoundException( __( 'Unable to find the category using the provided identifier' ) );
        }

        $fields = $request->only( [ 'name', 'parent_id', 'description', 'media_id' ] );
        if ( empty( $fields ) ) {
            throw new NotFoundException( __( 'Unable to proceed. The request doesn\'t provide enough data which could be handled' ) );
        }

        foreach ( $fields as $name => $field ) {
            $category->$name = $field;
        }

        $category->author_id = Auth::id();
        $category->save();

        return [
            'status' => 'success',
            'message' => __( 'The category has been updated' ),
            'data' => compact( 'category' ),
        ];
    }

    /**
     * Reorder categories
     *
     * @return array
     */
    public function reorderCategories( Request $request )
    {
        $items = $request->input( 'items', [] );

        Validator::make( [ 'items' => $items ], [
            'items' => 'required|array|min:1',
            'items.*.id' => 'required|integer',
        ] )->validate();

        $ids = collect( $items )->pluck( 'id' )->map( fn ( $id ) => (int) $id )->all();

        if ( count( $ids ) !== count( array_unique( $ids ) ) ) {
            throw new NotAllowedException( __( 'A category cannot be reordered twice.' ) );
        }

        $currentStoreId = app()->bound( 'current_store_id' ) ? app( 'current_store_id' ) : null;

        if ( $currentStoreId === null ) {
            throw new NotAllowedException( __( 'Please select a store before reordering items.' ) );
        }

        $categories = ProductCategory::withoutGlobalScopes()
            ->whereIn( 'id', $ids )
            ->get()
            ->keyBy( 'id' );

        foreach ( $ids as $id ) {
            $category = $categories->get( $id );

            if ( ! $category instanceof ProductCategory ) {
                throw new NotAllowedException( __( 'One of the requested categories does not exist.' ) );
            }

            $belongsToOtherStore = $category->store_id !== null
                && (int) $category->store_id !== (int) $currentStoreId;

            if ( $belongsToOtherStore || ! (bool) $category->displays_on_pos ) {
                throw new NotAllowedException( __( 'You are not allowed to reorder this category.' ) );
            }
        }

        $parentIds = $categories->map( fn ( ProductCategory $category ) => (int) ( $category->parent_id ?? 0 ) )->unique()->values();

        if ( $parentIds->count() > 1 ) {
            throw new NotAllowedException( __( 'The requested categories must share the same parent.' ) );
        }

        $parentId = (int) $parentIds->first();
        $bucket = $parentId > 0 ? (string) $parentId : 'root';
        $orderService = app( PosOrderService::class );

        if ( $request->boolean( 'reset' ) ) {
            $orderService->forgetCategoryBucket( $bucket );
        } else {
            $orderService->saveCategoryBucket( $bucket, $ids );
        }

        return [
            'status' => 'success',
            'message' => __( 'Categories have been successfully reordered.' ),
        ];
    }

    /**
     * get a specific category product
     *
     * @param number category id
     * @return json
     */
    public function getCategoriesProducts( $id )
    {
        $category = ProductCategory::find( $id );
        if ( ! $category instanceof ProductCategory ) {
            throw new NotFoundException( __( 'Unable to find the category using the provided identifier' ) );
        }

        return $category->products()
            ->whereIn( 'product_type', [ 'product', 'variation' ] )
            ->onSale()
            ->get();
    }

    /**
     * get a specific category variations
     *
     * @param  int                           $id
     * @return Collection|ProductVariation[]
     */
    public function getCategoriesVariations( $id )
    {
        $category = ProductCategory::find( $id );
        if ( ! $category instanceof ProductCategory ) {
            throw new NotFoundException( __( 'Unable to find the category using the provided identifier' ) );
        }

        return $category->products->products()
            ->whereIn( 'product_type', [ 'variation' ] )
            ->onSale()
            ->get();
    }

    /**
     * Get Model Schema
     * which describe the field expected on post/put
     * requests
     *
     * @return json
     */
    public function schema()
    {
        return [
            'name' => 'string',
            'description' => 'string',
            'media_id' => 'number',
            'parent_id' => 'number',
        ];
    }

    public function listCategories()
    {
        return ProductCategoryCrud::table( [
            'queryParams' => [
                'per_page' => 500,
            ],
        ] );
    }

    public function createCategory()
    {
        return ProductCategoryCrud::form();
    }

    /**
     * Edit an existing category
     */
    public function editCategory( ProductCategory $category )
    {
        ( new ProductCategoryCrud )->assertCanUpdateCategory( $category );

        return ProductCategoryCrud::form( $category );
    }

    public function computeCategoryProducts( ProductCategory $category )
    {
        $this->categoryService->computeProducts( $category );

        return redirect( url()->previous() )
            ->with( 'message', __( 'The category products has been refreshed' ) );
    }

    public function getCategories( Request $request, $id = '0' )
    {
        $sortBy = $request->query( 'sort_by', 'default' );

        if ( ! in_array( $sortBy, [ 'default', 'price_asc', 'sales_volume_desc', 'sales_amount_desc' ], true ) ) {
            $sortBy = 'default';
        }

        $orderService = app( PosOrderService::class );
        $categoryOrder = $orderService->getCategoryOrder();

        $level1Categories = $orderService->sortByBucket(
            $this->rootCategoriesQuery()->get(),
            $categoryOrder,
            'root'
        );
        $selectedCategory = null;

        if ( $id !== '0' ) {
            /**
             * The category tabs are built without the hide-empty filter, so an
             * explicitly selected tab must resolve with the same rules. Re-running
             * applyHideCategories() here made a visible L2 tab fall back to L1
             * whenever its products were out of stock.
             */
            $selectedCategory = ProductCategory::where( 'id', $id )
                ->visibleToCurrentStore()
                ->displayOnPOS()
                ->first();
        }

        if ( $selectedCategory instanceof ProductCategory ) {
            $parentCategory = (int) $selectedCategory->parent_id > 0
                ? ProductCategory::where( 'id', $selectedCategory->parent_id )
                    ->visibleToCurrentStore()
                    ->first()
                : null;
            $currentCategory = $parentCategory instanceof ProductCategory ? $parentCategory : $selectedCategory;
        } else {
            $currentCategory = $level1Categories->first();
            $selectedCategory = $currentCategory;
            $parentCategory = null;
        }

        $level2Categories = $currentCategory instanceof ProductCategory
            ? $orderService->sortByBucket(
                $currentCategory->subCategories()->displayOnPOS()->orderBy( 'position', 'asc' )->orderBy( 'id', 'asc' )->get(),
                $categoryOrder,
                (string) $currentCategory->id
            )
            : collect();

        if ( $currentCategory instanceof ProductCategory ) {
            $currentCategory->setRelation( 'subCategories', $level2Categories );
        }

        $categories = $id === '0' ? $level1Categories : $level2Categories;

        if ( $selectedCategory instanceof ProductCategory ) {
            $products = $this->categoryProductsQuery( $selectedCategory, $sortBy )->get();

            if ( $sortBy === 'default' ) {
                $products = $orderService->sortByBucket(
                    $products,
                    $orderService->getProductOrder(),
                    (string) $selectedCategory->id
                );
            }

            $products = $this->mapProducts( $products );
        } else {
            $products = collect();
        }

        return [
            'products' => $products,
            'categories' => $categories,
            'level1Categories' => $level1Categories,
            'level2Categories' => $level2Categories,
            'currentCategory' => $currentCategory ?: false,
            'selectedCategory' => $selectedCategory ?: false,
            'previousCategory' => $parentCategory ?: false,
            'pinnedProducts' => $this->pinnedProductService->get(),
            'can_reorder_platform' => app( StoreService::class )->currentUserIsSuperAdmin(),
        ];
    }

    /**
     * Query the categories displayed on the first POS level.
     */
    private function rootCategoriesQuery(): Builder
    {
        return ProductCategory::where( function ( $query ) {
            $query->where( 'parent_id', null )
                ->orWhere( 'parent_id', 0 );
        } )
            ->visibleToCurrentStore()
            ->where( function ( $query ) {
                $this->applyHideCategories( $query );
            } )
            ->displayOnPOS()
            ->orderBy( 'position', 'asc' )
            ->orderBy( 'id', 'asc' );
    }

    /**
     * Query the products displayed for a selected category.
     */
    private function categoryProductsQuery( ProductCategory $category, string $sortBy )
    {
        $query = $category->products()
            ->with( [
                'galleries',
                'tax_group.taxes',
                'unit_quantities' => function ( $query ) {
                    $query->where( 'visible', true )->with( 'unit' );
                },
            ] )
            ->onSale()
            ->where( function ( $query ) {
                $this->applyHideProducts( $query );
            } )
            ->trackingDisabled();

        $prefix = DB::getTablePrefix();
        $productsTable = $prefix . 'nexopos_products';

        if ( $sortBy === 'price_asc' ) {
            $column = ns()->option->get( 'ns_pos_vat' ) === 'disabled'
                ? 'sale_price'
                : ( ns()->option->get( 'ns_pos_prefered_price' ) === 'gross_prices' ? 'sale_price_gross' : 'sale_price_net' );
            $unitQuantitiesTable = $prefix . 'nexopos_products_unit_quantities';

            $query->orderBy( DB::raw(
                "(select min( `{$column}` ) from `{$unitQuantitiesTable}` where `{$unitQuantitiesTable}`.`product_id` = `{$productsTable}`.`id` and `{$unitQuantitiesTable}`.`visible` = 1)"
            ), 'asc' );
        } elseif ( in_array( $sortBy, [ 'sales_volume_desc', 'sales_amount_desc' ], true ) ) {
            /**
             * The query builder applies DB_PREFIX itself, so only bare table
             * names belong here. The raw SQL used by price sorting above still
             * needs the explicit prefix.
             */
            $statsTable = 'nexopos_product_sales_stats';
            $currentStoreId = app()->bound( 'current_store_id' ) ? app( 'current_store_id' ) : null;

            $query->select( 'nexopos_products.*' )
                ->leftJoin( $statsTable, function ( $join ) use ( $statsTable, $currentStoreId ) {
                    $join->on( $statsTable . '.product_id', '=', 'nexopos_products.id' );

                    if ( $currentStoreId !== null && (int) $currentStoreId > 0 ) {
                        $join->where( $statsTable . '.store_id', '=', (int) $currentStoreId );
                    } else {
                        $join->whereRaw( '1 = 0' );
                    }
                } );

            $sortingColumn = $sortBy === 'sales_volume_desc' ? 'total_sold' : 'total_sales';

            $query->orderByRaw(
                'COALESCE( ' . DB::getTablePrefix() . $statsTable . '.' . $sortingColumn . ', 0 ) DESC'
            );
        } else {
            $query->orderBy( 'position', 'asc' )->orderBy( 'id', 'asc' );
        }

        return $query;
    }

    /**
     * Keep the unit quantity payload compatible with the POS grid.
     */
    private function mapProducts( $products )
    {
        return $products->map( function ( $product ) {
            /**
             * unit_quantities is eager-loaded by categoryProductsQuery() with
             * the visible filter and the unit relation. Only products with a
             * single visible unit expose it to the POS grid; unsetting the
             * relation keeps the previous JSON payload unchanged.
             */
            if ( $product->unit_quantities->count() === 1 ) {
                return $product;
            }

            $product->unsetRelation( 'unit_quantities' );

            return $product;
        } );
    }

    private function applyHideProducts( $query )
    {
        if ( app( StoreOptionService::class )->get( 'ns_pos_allow_negative_stock' ) === 'yes' ) {
            return;
        }

        $exhaustedHidden = app( StoreOptionService::class )->get( 'ns_pos_hide_exhausted_products' );

        if ( $exhaustedHidden === 'yes' ) {
            $query->where( 'stock_management', Product::STOCK_MANAGEMENT_DISABLED );

            $query->orWhere( function ( $query ) {
                $query->where( 'stock_management', Product::STOCK_MANAGEMENT_ENABLED );

                $query->whereHas( 'unit_quantities', function ( $query ) {
                    $query->where( 'quantity', '>', 0 );
                } );
            } );
        }
    }

    private function applyHideCategories( Builder $query )
    {
        if ( app( StoreOptionService::class )->get( 'ns_pos_allow_negative_stock' ) === 'yes' ) {
            return;
        }

        $exhaustedHidden = app( StoreOptionService::class )->get( 'ns_pos_hide_empty_categories' );

        if ( $exhaustedHidden === 'yes' ) {
            $query->whereHas( 'products', function ( $query ) {
                $query->where( 'stock_management', Product::STOCK_MANAGEMENT_DISABLED );
            } );

            $query->orWhereHas( 'products', function ( $query ) {
                $query->where( 'stock_management', Product::STOCK_MANAGEMENT_ENABLED );

                $query->whereHas( 'unit_quantities', function ( $query ) {
                    $query->where( 'quantity', '>', 0 );
                } );
            } );
        }

        /**
         * We need to allow modules to filter the categories displayed on the POS.
         * This is useful for modules that want to hide certain categories based on specific conditions or criteria.
         */
        ApplyHideCategoriesEvent::dispatch( $query );
    }

    /**
     * Will display the actual stock flow history
     *
     * @return array crud table.
     */
    public function showStockFlowCrud()
    {
        return GlobalProductHistoryCrud::table();
    }
}
