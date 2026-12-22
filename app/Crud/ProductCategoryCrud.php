<?php

namespace App\Crud;

use App\Classes\FormInput;
use App\Events\ProductCategoryAfterCreatedEvent;
use App\Events\ProductCategoryAfterUpdatedEvent;
use App\Events\ProductCategoryBeforeDeletedEvent;
use App\Exceptions\NotAllowedException;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ScaleRange;
use App\Models\User;
use App\Services\CrudEntry;
use App\Services\CrudService;
use App\Services\Helper;
use App\Services\UsersService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\NsMultiStore\Services\StoreService;
use TorMorten\Eventy\Facades\Events as Hook;

class ProductCategoryCrud extends CrudService
{
    /**
     * Define the autoload status
     */
    const AUTOLOAD = true;

    /**
     * Define the identifier
     */
    const IDENTIFIER = 'ns.products-categories';

    /**
     * define the base table
     */
    protected $table = 'nexopos_products_categories';

    /**
     * base route name
     */
    protected $mainRoute = 'ns.products-categories';

    /**
     * Define namespace
     *
     * @param  string
     */
    protected $namespace = 'ns.products-categories';

    /**
     * Model Used
     */
    protected $model = ProductCategory::class;

    /**
     * Adding relation
     */
    public $relations = [
        'join' => [
            'user' => [ User::class, 'author' ],
        ],
        'leftJoin' => [
            [ 'nexopos_products_categories as parent', 'nexopos_products_categories.parent_id', '=', 'parent.id' ],
        ],
    ];

    protected $pick = [
        'user' => [ 'username' ],
        'parent' => [ 'name' ],
    ];

    protected $permissions = [
        'create' => 'nexopos.create.categories',
        'read' => 'nexopos.read.categories',
        'update' => 'nexopos.update.categories',
        /**
         * true disables the framework-level check in CrudService::allowedTo().
         * All delete authorization is enforced explicitly in beforeDelete(),
         * which handles both the global and the own-store permissions.
         */
        'delete' => true,
    ];

    /**
     * Define where statement
     *
     * @var array
     **/
    protected $listWhere = [];

    /**
     * Define where in statement
     *
     * @var array
     */
    protected $whereIn = [];

    /**
     * Fields which will be filled during post/put
     */
    public $fillable = [
        'name',
        'preview_url',
        'description',
        'parent_id',
        'store_id',
        'displays_on_pos',
        'scale_range_id',
        'author_id',
        'position',
    ];

    /**
     * Define Constructor
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Apply the same visibility rule used by POS and product forms to the
     * CRUD list/search endpoint. Every authenticated user, including a
     * platform super admin, sees public categories plus the current store.
     * A super admin without a selected store falls back to every category.
     * Platform product forms opt into public-only categories with
     * category_context=platform.
     */
    public function hook( $query ): void
    {
        $this->applyHierarchyOrder( $query );

        $this->applyCategoryVisibility( $query, $this->hookTableName( $this->table ) . '.store_id' );
    }

    /**
     * Apply the store visibility rule shared by the list query and the
     * hierarchy-metadata queries. Keeping a single implementation ensures a
     * chevron is never shown for children the current user cannot see.
     */
    private function applyCategoryVisibility( $query, string $storeColumn ): void
    {
        if ( request()->query( 'category_context' ) === 'platform' ) {
            $query->whereNull( $storeColumn );

            return;
        }

        $user = Auth::user();
        $currentStoreId = app()->bound( 'current_store_id' ) ? app( 'current_store_id' ) : null;

        if ( $user instanceof User ) {
            if ( $currentStoreId === null ) {
                if ( app( StoreService::class )->currentUserIsSuperAdmin() ) {
                    return;
                }

                $query->whereRaw( '1 = 0' );

                return;
            }

            $query->where( function ( $builder ) use ( $storeColumn, $currentStoreId ) {
                $builder->whereNull( $storeColumn )
                    ->orWhere( $storeColumn, $currentStoreId );
            } );

            return;
        }

        if ( app()->runningInConsole() ) {
            $query->whereNull( $storeColumn );

            return;
        }

        $query->whereRaw( '1 = 0' );
    }

    /**
     * Keep parent categories immediately followed by their children so the
     * CRUD list can render a readable hierarchy with a simple indent.
     */
    private function applyHierarchyOrder( $query ): void
    {
        $table = DB::getTablePrefix() . $this->hookTableName( $this->table );
        $parentColumn = $table . '.parent_id';
        $positionColumn = $table . '.position';
        $idColumn = $table . '.id';

        $query->orderByRaw(
            "CASE WHEN {$parentColumn} IS NULL OR {$parentColumn} = 0 THEN {$idColumn} ELSE {$parentColumn} END ASC"
        );
        $query->orderByRaw(
            "CASE WHEN {$parentColumn} IS NULL OR {$parentColumn} = 0 THEN 0 ELSE 1 END ASC"
        );
        $query->orderByRaw( "{$positionColumn} ASC" );
        $query->orderByRaw( "{$idColumn} ASC" );
    }

    /**
     * Expose hierarchy metadata used by the collapsible category tree.
     */
    public function getEntries( $config = [] ): array
    {
        $entries = parent::getEntries( $config );

        /**
         * parent::getEntries() returns a paginator array; the rows live
         * under "data" (the top-level keys are scalars such as total and
         * per_page). Check the whole table for children so chevrons stay
         * accurate even when a parent and its children span two pages.
         */
        if ( ! isset( $entries['data'] ) ) {
            return $entries;
        }

        $table = $this->hookTableName( $this->table );
        $parentQuery = DB::table( $table )
            ->whereNotNull( 'parent_id' )
            ->where( 'parent_id', '>', 0 );
        $this->applyCategoryVisibility( $parentQuery, $table . '.store_id' );
        $parentIds = $parentQuery
            ->distinct()
            ->pluck( 'parent_id' )
            ->map( fn ( $id ) => (int) $id )
            ->all();

        /**
         * The last child of each parent uses a "└──" connector instead of
         * "├──" and stops its vertical line at the row midpoint. Only the
         * parents present on this page are considered.
         */
        $visibleParentIds = collect( $entries['data'] )
            ->map( fn ( $entry ) => (int) ( $entry->parent_id ?? 0 ) )
            ->filter( fn ( $id ) => $id > 0 )
            ->unique()
            ->all();

        $lastSiblingIds = [];
        if ( ! empty( $visibleParentIds ) ) {
            $siblingQuery = DB::table( $table )
                ->select( 'id', 'parent_id' )
                ->where( 'parent_id', '>', 0 )
                ->whereIn( 'parent_id', $visibleParentIds );
            $this->applyCategoryVisibility( $siblingQuery, $table . '.store_id' );
            $lastSiblingIds = $siblingQuery
                ->orderBy( 'parent_id' )
                ->orderBy( 'position' )
                ->orderBy( 'id' )
                ->get()
                ->groupBy( 'parent_id' )
                ->map( fn ( $children ) => (int) $children->last()->id )
                ->values()
                ->all();
        }

        foreach ( $entries['data'] as $entry ) {
            $entry->has_children = in_array( (int) $entry->id, $parentIds, true );
            $entry->level = (int) ( $entry->parent_id ?? 0 ) > 0 ? 1 : 0;
            $entry->is_last_sibling = in_array( (int) $entry->id, $lastSiblingIds, true );
        }

        return $entries;
    }

    /**
     * Only the category list renders a collapsible tree.
     */
    public function isCollapsible(): bool
    {
        return true;
    }

    /**
     * The category tree renders as one list, so pagination is disabled.
     */
    public function isPaginated(): bool
    {
        return false;
    }

    /**
     * Return the label used for the crud
     * instance
     *
     * @return array
     **/
    public function getLabels()
    {
        return [
            'list_title' => __( 'Category Products List' ),
            'list_description' => __( 'Display all category products.' ),
            'no_entry' => __( 'No category products has been registered' ),
            'create_new' => __( 'Add a new category product' ),
            'create_title' => __( 'Create a new category product' ),
            'create_description' => __( 'Register a new category product and save it.' ),
            'edit_title' => __( 'Edit category product' ),
            'edit_description' => __( 'Modify  Category Product.' ),
            'back_to_list' => __( 'Return to Category Products' ),
        ];
    }

    /**
     * Check whether a feature is enabled
     *
     **/
    public function isEnabled( $feature ): bool
    {
        return false; // by default
    }

    /**
     * Fields
     *
     * @param  object/null
     * @return array of field
     */
    public function getForm( $entry = null )
    {
        // Get scale ranges for PLU assignment
        $scaleRanges = ScaleRange::all();
        $scaleRangeOptions = $scaleRanges->map( function ( $range ) {
            return [
                'label' => sprintf(
                    '%s (%s-%s)',
                    $range->name,
                    $range->range_start,
                    $range->range_end
                ),
                'value' => $range->id,
            ];
        } )->prepend( [
            'label' => __( 'No PLU Range' ),
            'value' => '',
        ] )->toArray();

        return [
            'main' => [
                'label' => __( 'Name' ),
                'name' => 'name',
                'value' => $entry->name ?? '',
                'description' => __( 'Provide a name to the resource.' ),
                'validation' => 'required',
            ],
            'tabs' => [
                'general' => [
                    'label' => __( 'General' ),
                    'fields' => [
                        [
                            'type' => 'media',
                            'label' => __( 'Preview' ),
                            'name' => 'preview_url',
                            'description' => __( 'Provide a preview url to the category.' ),
                            'value' => $entry->preview_url ?? '',
                        ], [
                            'type' => 'switch',
                            'label' => __( 'Displays On POS' ),
                            'name' => 'displays_on_pos',
                            'description' => __( 'If clicked to no, all products assigned to this category or all sub categories, won\'t appear at the POS.' ),
                            'options' => Helper::kvToJsOptions( [ __( 'No' ), __( 'Yes' ) ] ),
                            'validation' => 'required',
                            'value' => $entry->displays_on_pos ?? 1, // ( $entry !== null && $entry->displays_on_pos ? ( int ) $entry->displays_on_pos : 1 ),
                        ], [
                            'type' => 'search-select',
                            'options' => [
                                'search' => FormInput::searchSelectOptions(
                                    self::IDENTIFIER,
                                    limit: 1000,
                                    moreLabel: __( '+{count} more searchable categories. Type to search.' ),
                                    minLength: 1,
                                    query: [ 'exclude_id' => $entry->id ?? null ],
                                    staticOptions: [ [
                                        'label' => __( 'No Parent' ),
                                        'value' => 0,
                                    ] ],
                                    tree: true,
                                    parentAttribute: 'parent_id',
                                    parentLabelAttribute: 'parent_name',
                                ),
                            ],
                            'name' => 'parent_id',
                            'label' => __( 'Parent' ),
                            'description' => __( 'If this category should be a child category of an existing category' ),
                            'value' => $entry->parent_id ?? '',
                        ], [
                            'type' => 'select',
                            'options' => $scaleRangeOptions,
                            'name' => 'scale_range_id',
                            'label' => __( 'PLU Range' ),
                            'description' => __( 'Select a PLU range to automatically assign PLU codes to weighable products in this category.' ),
                            'value' => $entry->scale_range_id ?? '',
                        ], [
                            'type' => 'number',
                            'name' => 'position',
                            'label' => __( 'Position' ),
                            'description' => __( 'Lower values are displayed first in the POS category list.' ),
                            'validation' => 'numeric|min:0',
                            'value' => $entry->position ?? 0,
                        ], [
                            'type' => 'ckeditor',
                            'name' => 'description',
                            'label' => __( 'Description' ),
                            'value' => $entry->description ?? '',
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Filter POST input fields
     *
     * @param  array of fields
     */
    public function filterPostInputs( $inputs )
    {
        $storeService = app( StoreService::class );
        $user = Auth::user();
        $currentStoreId = app()->bound( 'current_store_id' ) ? app( 'current_store_id' ) : null;

        // Never trust a store_id submitted by the client.
        unset( $inputs[ 'store_id' ] );

        if ( $storeService->currentUserIsSuperAdmin() ) {
            $inputs[ 'store_id' ] = null;
        } elseif ( $user instanceof User ) {
            if ( $currentStoreId === null ) {
                throw new \Exception( __( '无法识别当前店铺上下文，请刷新页面后重新选择店铺。' ) );
            }

            $inputs[ 'store_id' ] = $currentStoreId;
        } elseif ( app()->runningInConsole() ) {
            // CLI / queue jobs create platform public categories by default.
            $inputs[ 'store_id' ] = null;
        } else {
            throw new \Exception( __( '无法识别当前店铺上下文，请刷新页面后重新选择店铺。' ) );
        }

        return $inputs;
    }

    /**
     * Filter PUT input fields
     *
     * @param  array of fields
     */
    public function filterPutInputs( $inputs, ProductCategory $entry )
    {
        // The store owner is immutable. Move/merge operations need a dedicated flow.
        unset( $inputs[ 'store_id' ] );

        // Older clients don't submit position; keep the current value instead of writing NULL.
        if ( array_key_exists( 'position', $inputs ) && ( $inputs[ 'position' ] === null || $inputs[ 'position' ] === '' ) ) {
            $inputs[ 'position' ] = $entry->position ?? 0;
        }

        $this->assertCanUpdateCategory( $entry );

        return $inputs;
    }

    /**
     * Super admins may update any category. Store admins may only update
     * their own store's private categories, never public or other stores'.
     */
    public function assertCanUpdateCategory( ProductCategory $entry ): void
    {
        if ( ns()->allowedTo( 'nexopos.update.categories' ) && app( StoreService::class )->currentUserIsSuperAdmin() ) {
            return;
        }

        if ( ! ns()->allowedTo( 'nexopos.update.categories' ) ) {
            throw new NotAllowedException( __( '您没有修改分类的权限。' ) );
        }

        $currentStoreId = app()->bound( 'current_store_id' ) ? app( 'current_store_id' ) : null;

        if ( $currentStoreId === null || $entry->store_id === null || (int) $entry->store_id !== (int) $currentStoreId ) {
            throw new NotAllowedException( __( '只能修改本店私有分类。' ) );
        }
    }

    /**
     * Before saving a record
     *
     * @param  Request $request
     * @return void
     */
    public function beforePost( $request )
    {
        return $request;
    }

    /**
     * After saving a record
     *
     * @param  Request $request
     * @return void
     */
    public function afterPost( $request, ProductCategory $entry )
    {
        ProductCategoryAfterCreatedEvent::dispatch( $entry );

        return $request;
    }

    /**
     * get
     *
     * @param  string
     * @return mixed
     */
    public function get( $param )
    {
        switch ( $param ) {
            case 'model': return $this->model;
                break;
        }
    }

    /**
     * Before updating a record
     *
     * @param Request $request
     * @param  object entry
     * @return void
     */
    public function beforePut( $request, $entry )
    {
        return $request;
    }

    /**
     * After updating a record
     *
     * @param Request $request
     * @param  object entry
     * @return void
     */
    public function afterPut( $request, ProductCategory $entry )
    {
        if ( $entry->wasChanged( 'displays_on_pos' ) ) {
            $status = (bool) $entry->displays_on_pos
                ? Product::STATUS_AVAILABLE
                : Product::STATUS_UNAVAILABLE;

            $query = null;
            $scope = null;

            if ( app( StoreService::class )->currentUserIsSuperAdmin() ) {
                $query = Product::where( 'category_id', $entry->id )
                    ->where( 'scope', 'platform' );
                $scope = 'platform';
            } elseif ( app()->bound( 'current_store_id' ) && app( 'current_store_id' ) !== null ) {
                $currentStoreId = (int) app( 'current_store_id' );
                $query = Product::where( 'category_id', $entry->id )
                    ->where( 'scope', 'store' )
                    ->where( 'store_id', $currentStoreId );
                $scope = 'store:' . $currentStoreId;
            }

            if ( $query !== null ) {
                $affected = $query->update( [ 'status' => $status ] );

                Log::info( 'Product category displays_on_pos updated', [
                    'operator_id' => auth()->id(),
                    'category_id' => $entry->id,
                    'new_value' => (bool) $entry->displays_on_pos,
                    'affected_count' => $affected,
                    'scope' => $scope,
                ] );
            }
        }

        ProductCategoryAfterUpdatedEvent::dispatch( $entry );

        return $request;
    }

    /**
     * Before Delete
     *
     * @return void
     */
    public function beforeDelete( $namespace, $id, $model )
    {
        if ( $namespace !== 'ns.products-categories' ) {
            return;
        }

        $this->assertDeleteAllowed( $model );

        ProductCategoryBeforeDeletedEvent::dispatch( $model );
    }

    /**
     * Enforce delete authorization in one place. Returning nothing lets the
     * CRUD controller continue with $model->delete(); a non-empty return would
     * be treated as an early response and skip the deletion.
     */
    private function assertDeleteAllowed( ProductCategory $category ): void
    {
        $isSuperAdmin = ns()->allowedTo( 'nexopos.delete.categories' );

        if ( ! $isSuperAdmin ) {
            if ( ! ns()->allowedTo( 'nexopos.delete.own-store.categories' ) ) {
                throw new NotAllowedException( __( '您没有删除分类的权限。' ) );
            }

            $currentStoreId = app()->bound( 'current_store_id' ) ? app( 'current_store_id' ) : null;

            if ( $currentStoreId === null || (int) $category->store_id !== (int) $currentStoreId ) {
                throw new NotAllowedException( __( '只能删除本店私有分类。' ) );
            }
        }

        // Defensive count across every store: a category must not be removed
        // while any product still references it, even from another store.
        $productCount = Product::withoutGlobalScopes()
            ->where( 'category_id', $category->id )
            ->count();

        if ( $productCount > 0 ) {
            throw new NotAllowedException( sprintf(
                '该分类下有 %d 个商品，请先移动商品',
                $productCount
            ) );
        }
    }

    /**
     * Define Columns
     */
    public function getColumns(): array
    {
        return [
            'name' => [
                'label' => __( 'Name' ),
                '$direction' => '',
                '$sort' => true,
            ],
            'parent_name' => [
                'label' => __( 'Parent' ),
                '$direction' => '',
                '$sort' => true,
            ],
            'ownership' => [
                'label' => __( 'Ownership' ),
                '$direction' => '',
                '$sort' => false,
            ],
            'total_items' => [
                'label' => __( 'Total Products' ),
                '$direction' => '',
                '$sort' => true,
            ],
            'position' => [
                'label' => __( 'Position' ),
                '$direction' => '',
                '$sort' => true,
            ],
            'displays_on_pos' => [
                'label' => __( 'Displays On POS' ),
                '$direction' => '',
                '$sort' => false,
            ],
            'user_username' => [
                'label' => __( 'Author' ),
                '$direction' => '',
                '$sort' => false,
            ],
            'created_at' => [
                'label' => __( 'Created At' ),
                '$direction' => '',
                '$sort' => true,
            ],
        ];
    }

    /**
     * Define actions
     */
    public function setActions( CrudEntry $entry ): CrudEntry
    {
        $entry->parent_name = $entry->parent_name === null ? __( 'No Parent' ) : $entry->parent_name;
        $entry->displays_on_pos = (int) $entry->displays_on_pos === 1 ? __( 'Yes' ) : __( 'No' );
        $entry->ownership = $entry->store_id === null ? __( 'Public' ) : __( 'Store Private' );

        if ( (int) $entry->parent_id > 0 ) {
            $entry->addClass( 'ns-category-child' );
        }

        $user = Auth::user();
        $currentStoreId = app()->bound( 'current_store_id' ) ? app( 'current_store_id' ) : null;
        $entryStoreId = $entry->store_id ?? null;

        $canUpdate = ns()->allowedTo( 'nexopos.update.categories' );
        $canEdit = $canUpdate && app( StoreService::class )->currentUserIsSuperAdmin();
        $canEditOwnStore = $canUpdate
            && $user instanceof User
            && $currentStoreId !== null
            && $entryStoreId !== null
            && (int) $entryStoreId === (int) $currentStoreId;

        if ( $canEdit || $canEditOwnStore ) {
            $entry->action(
                identifier: 'edit',
                label: __( 'Edit' ),
                type: 'GOTO',
                url: ns()->url( '/dashboard/' . 'products/categories' . '/edit/' . $entry->id ),
            );
        }

        $entry->action(
            identifier: 'compute',
            label: __( 'Compute Products' ),
            type: 'GOTO',
            url: ns()->url( '/dashboard/' . 'products/categories' . '/compute-products/' . $entry->id ),
        );

        $isSuperAdmin = ns()->allowedTo( 'nexopos.delete.categories' );

        $canDeleteOwnStore = $user instanceof User
            && ns()->allowedTo( 'nexopos.delete.own-store.categories' )
            && $currentStoreId !== null
            && $entryStoreId !== null
            && (int) $entryStoreId === (int) $currentStoreId;

        if ( $isSuperAdmin || $canDeleteOwnStore ) {
            $entry->action(
                identifier: 'delete',
                label: __( 'Delete' ),
                type: 'DELETE',
                url: ns()->url( '/api/crud/ns.products-categories/' . $entry->id ),
                confirm: [
                    'message' => __( 'Would you like to delete this ?' ),
                ],
            );
        }

        return $entry;
    }

    /**
     * Bulk Delete Action
     *
     * @param    object Request with object
     * @return  false/array
     */
    public function bulkAction( Request $request )
    {
        /**
         * Deleting licence is only allowed for admin
         * and supervisor.
         */
        $user = app()->make( UsersService::class );

        if ( ! $user->is( [ 'admin', 'supervisor' ] ) ) {
            return response()->json( [
                'status' => 'error',
                'message' => __( 'You\'re not allowed to do this operation' ),
            ], 403 );
        }

        if ( $request->input( 'action' ) == 'delete_selected' ) {
            $status = [
                'success' => 0,
                'error' => 0,
            ];

            foreach ( $request->input( 'entries' ) as $id ) {
                $entity = $this->model::find( $id );
                if ( $entity instanceof ProductCategory ) {
                    $entity->delete();
                    $status[ 'success' ]++;
                } else {
                    $status[ 'error' ]++;
                }
            }

            return $status;
        }

        return Hook::filter( $this->namespace . '-catch-action', false, $request );
    }

    /**
     * get Links
     *
     * @return array of links
     */
    public function getLinks(): array
    {
        return [
            'list' => ns()->url( 'dashboard/' . 'products/categories' ),
            'create' => ns()->url( 'dashboard/' . 'products/categories/create' ),
            'edit' => ns()->url( 'dashboard/' . 'products/categories/edit/' ),
            'post' => ns()->url( 'api/crud/' . 'ns.products-categories' ),
            'put' => ns()->url( 'api/crud/' . 'ns.products-categories/{id}' . '' ),
        ];
    }

    /**
     * Get Header Buttons
     *
     * @return array of header buttons
     */
    public function getHeaderButtons(): array
    {
        return [ 'nsReorderButton' ];
    }

    /**
     * Get Bulk actions
     *
     * @return array of actions
     **/
    public function getBulkActions(): array
    {
        return Hook::filter( $this->namespace . '-bulk', [
            [
                'label' => __( 'Delete Selected Groups' ),
                'identifier' => 'delete_selected',
                'url' => ns()->route( 'ns.api.crud-bulk-actions', [
                    'namespace' => $this->namespace,
                ] ),
            ],
        ] );
    }

    /**
     * get exports
     *
     * @return array of export formats
     **/
    public function getExports()
    {
        return [];
    }
}
