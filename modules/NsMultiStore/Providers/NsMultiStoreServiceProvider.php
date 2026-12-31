<?php

namespace Modules\NsMultiStore\Providers;

use App\Classes\Hook;
use App\Crud\ProductCategoryCrud;
use App\Crud\ProductCrud;
use App\Events\CrudHookEvent;
use App\Models\Customer;
use App\Models\CustomerAccountHistory;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRoleRelation;
use App\Services\Helper;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;
use Modules\NsMultiStore\Console\Commands\CleanupImportFilesCommand;
use Modules\NsMultiStore\Console\Commands\FlushStoreAdminPermissionsCommand;
use Modules\NsMultiStore\Console\Commands\RebuildProductSalesStatsCommand;
use Modules\NsMultiStore\Console\Commands\SyncGlobalProductsCommand;
use Modules\NsMultiStore\Filters\CustomerCrudFilter;
use Modules\NsMultiStore\Filters\DashboardMenusFilter;
use Modules\NsMultiStore\Filters\ProductCrudFilter;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Models\StoreProduct;
use Modules\NsMultiStore\Models\UserStoreRelation;
use Modules\NsMultiStore\Scopes\StoreScope;
use Modules\NsMultiStore\Services\MemberService;
use Modules\NsMultiStore\Services\ProductIsolationService;
use Modules\NsMultiStore\Services\StoreOptionService;
use Modules\NsMultiStore\Services\StoreService;
use Modules\NsMultiStore\Services\StoreSwitcher;

class NsMultiStoreServiceProvider extends ServiceProvider
{
    /**
     * Prevent duplicate hook registration across multiple register() calls.
     */
    private bool $hooksRegistered = false;

    /**
     * Prevent duplicate Store model event registration across boot() calls.
     * register() already owns $hooksRegistered, so boot() needs its own flag.
     */
    private bool $storeFieldHooksRegistered = false;

    /**
     * Snapshot of the product scope before an update, keyed by product id.
     *
     * @var array<int, string|null>
     */
    private static array $scopeBeforeUpdate = [];

    public static function resetScopeBeforeUpdate(): void
    {
        self::$scopeBeforeUpdate = [];
    }

    /**
     * Register the module services.
     */
    public function register(): void
    {
        if ( $this->hooksRegistered ) {
            return;
        }
        $this->hooksRegistered = true;
        $this->app->singleton( StoreService::class );
        $this->app->singleton( StoreOptionService::class );
        $this->app->singleton( ProductIsolationService::class );
        $this->app->singleton( StoreScope::class );
        $this->loadViewsFrom( __DIR__ . '/../Views', 'nsmultistore' );

        /**
         * The store used for the current request. Both values remain "null"
         * until the "ResolveCurrentStore" middleware resolves the store.
         */
        $this->app->bind( 'current_store_id', fn ( $app ) => $app->make( StoreService::class )->getCurrentStoreId() );
        $this->app->bind( 'current_store', fn ( $app ) => $app->make( StoreService::class )->getCurrentStore() );
        $this->app->bind( 'visible_store_ids', fn ( $app ) => $app->make( StoreService::class )->getVisibleStoreIds() );

        Hook::addFilter( 'ns-dashboard-menus', [ DashboardMenusFilter::class, 'register' ], 30 );
        Hook::addFilter( 'ns-dashboard-header-tools', [ StoreSwitcher::class, 'render' ], 10 );

        /**
         * Expose the current store's negative-stock setting to the POS frontend.
         */
        Hook::addFilter( 'ns-pos-options', function ( array $options ): array {
            $options[ 'allowNegativeStock' ] = app( StoreOptionService::class )->get( StoreOptionService::KEY_ALLOW_NEGATIVE_STOCK ) === 'yes';

            return $options;
        }, 10 );

        /**
         * The customers CRUD is a core resource, its "Opening Store" column
         * is injected through the CRUD hooks instead of editing the core class.
         */
        Hook::addFilter( 'App\Crud\CustomerCrud@getColumns', [ CustomerCrudFilter::class, 'addOpeningStoreColumn' ], 10 );
        Event::listen( CrudHookEvent::class, [ CustomerCrudFilter::class, 'joinOpeningStore' ] );

        /**
         * The products CRUD needs store isolation: local products + published global products.
         */
        Event::listen( CrudHookEvent::class, [ ProductCrudFilter::class, 'joinAndFilterProducts' ] );

        Hook::addFilter( ProductCrud::class . '@getHeaderButtons', function ( array $buttons ): array {
            if ( ! ns()->allowedTo( 'nexopos.import.products' ) ) {
                return $buttons;
            }

            $user = Auth::user();
            $storeService = app( StoreService::class );

            if ( ! $user instanceof User ) {
                return $buttons;
            }

            if ( ! $storeService->hasAccessToAllStores( $user ) && $storeService->getUserStores( $user )->isEmpty() ) {
                return $buttons;
            }

            $buttons[] = 'nsProductImportButton';

            return $buttons;
        }, 10 );

        Hook::addFilter( ProductCrud::class . '@getCrudConfig', function ( array $config ): array {
            if ( ns()->allowedTo( 'nexopos.import.products' ) ) {
                $config[ 'productImportUrl' ] = ns()->route( 'ns.dashboard.products.import' );
            }

            return $config;
        }, 10 );

        /**
         * The categories CRUD gets a one-click button for preset category templates.
         */
        Hook::addFilter( ProductCategoryCrud::class . '@getHeaderButtons', function ( array $buttons ): array {
            if ( ns()->allowedTo( 'nexopos.import.category-templates' ) ) {
                $buttons[] = 'nsCategoryTemplateButton';
            }

            return $buttons;
        }, 10 );

        Hook::addFilter( ProductCategoryCrud::class . '@getCrudConfig', function ( array $config ): array {
            if ( ns()->allowedTo( 'nexopos.import.category-templates' ) ) {
                $config[ 'categoryTemplatesUrl' ] = ns()->url( '/api/products/category-templates' );
                $config[ 'categoryTemplatesApplyUrl' ] = ns()->url( '/api/products/category-templates/apply' );
            }

            $config[ 'autoCategoryRulesUrl' ] = ns()->url( '/api/products/category-auto-rules' );
            $config[ 'categoryCleanupUrl' ] = ns()->url( '/api/products/categories/cleanup' );
            $config[ 'canDeleteCategories' ] = ns()->allowedTo( 'nexopos.delete.categories' )
                || ns()->allowedTo( 'nexopos.delete.own-store.categories' );

            return $config;
        }, 10 );

        /**
         * The categories CRUD gets a button for rule-based automatic reclassification.
         */
        Hook::addFilter( ProductCategoryCrud::class . '@getHeaderButtons', function ( array $buttons ): array {
            if ( ns()->allowedTo( 'nexopos.update.categories' ) && ns()->allowedTo( 'nexopos.update.products' ) ) {
                $buttons[] = 'nsAutoCategoryRulesButton';
            }

            if ( ns()->allowedTo( 'nexopos.update.categories' ) ) {
                $buttons[] = 'nsCategoryCleanupButton';
            }

            return $buttons;
        }, 10 );

        /**
         * After product creation: if global product, create store_products records for all stores.
         * Note: filterPostInputs is handled in ProductCrud::filterPostInputs() to run before Hook::filter.
         * afterPost receives: ($unfilteredInputs, $entry, $filteredInputs) as 3 separate args
         */
        Hook::addAction( 'App\Crud\ProductCrud@afterPost', function ( $unfilteredInputs, Product $product, $filteredInputs ) {
            $isGlobal = $product->scope === 'platform';

            if ( $isGlobal && is_null( $product->store_id ) ) {
                $storeIds = Store::where( 'status', Store::STATUS_ACTIVE )->pluck( 'id' )->all();
                $authorId = auth()->id();

                foreach ( $storeIds as $storeId ) {
                    StoreProduct::firstOrCreate(
                        [ 'store_id' => $storeId, 'product_id' => $product->id ],
                        [
                            'is_active' => true,
                            'quantity' => 0,
                            'author_id' => $authorId,
                        ]
                    );
                }
            }
        }, 10, 3 );

        /**
         * After product update: sync store_products when global/local status changes.
         * afterPut receives: ($unfilteredInputs, $entry, $filteredInputs) as 3 separate args
         */
        Hook::addAction( 'App\Crud\ProductCrud@afterPut', function ( $unfilteredInputs, Product $product, $filteredInputs ) {
            $previousScope = self::$scopeBeforeUpdate[ $product->id ] ?? $product->getRawOriginal( 'scope' );
            unset( self::$scopeBeforeUpdate[ $product->id ] );

            $wasGlobal = $previousScope === 'platform';
            $isGlobalNow = $product->scope === 'platform';

            // Only act if global status changed
            if ( $wasGlobal === $isGlobalNow ) {
                return;
            }

            // Local -> Global: create store_products for all active stores
            if ( $isGlobalNow ) {
                $storeIds = Store::where( 'status', Store::STATUS_ACTIVE )->pluck( 'id' )->all();
                $authorId = auth()->id();

                foreach ( $storeIds as $storeId ) {
                    StoreProduct::firstOrCreate(
                        [ 'store_id' => $storeId, 'product_id' => $product->id ],
                        [
                            'is_active' => true,
                            'quantity' => 0,
                            'author_id' => $authorId,
                        ]
                    );
                }
            }
            // Global -> Local: delete store_products records (product now belongs to one store)
            else {
                StoreProduct::where( 'product_id', $product->id )->delete();
            }
        }, 10, 3 );

        /**
         * Inject "is_global_product" field into product form for Chain HQ users.
         * Only visible to users who can manage global products (Chain HQ only).
         * Single stores and franchises can only create local products.
         */
        Hook::addFilter( 'ns-products-crud-form', function ( $form, $entry = null ) {
            $currentStore = app( 'current_store' );
            $canManageGlobal = $currentStore && $currentStore->canManageGlobalProducts();

            if ( ! $canManageGlobal ) {
                return $form; // Only Chain HQ can create global products
            }

            // Add the field at the beginning of identification tab
            $form[ 'variations' ][0][ 'tabs' ][ 'identification' ][ 'fields' ] = array_merge( [
                [
                    'type' => 'switch',
                    'name' => 'is_global_product',
                    'label' => __m( 'Global Product', 'NsMultiStore' ),
                    'description' => __m( 'Create as global product (visible to all stores after publishing). If off, product belongs to current store only.', 'NsMultiStore' ),
                    'options' => Helper::boolToOptions(
                        true: __m( 'Yes', 'NsMultiStore' ),
                        false: __m( 'No', 'NsMultiStore' ),
                    ),
                    'value' => $entry && is_null( $entry->store_id ) ? true : false,
                    'validation' => 'boolean',
                ],
            ], $form[ 'variations' ][0][ 'tabs' ][ 'identification' ][ 'fields' ] );

            return $form;
        }, 20 );

        /**
         * Remove is_global_product from fillable fields to prevent saving to database.
         * This field is a form helper only, not a model attribute.
         */
        Hook::addFilter( 'App\Crud\ProductCrud@getFillable', function ( $fillable ) {
            return array_filter( $fillable, fn ( $field ) => $field !== 'is_global_product' );
        }, 10 );
    }

    /**
     * Boot the module services.
     */
    public function boot(): void
    {

        $this->loadMigrationsFrom( __DIR__ . '/../Migrations' );

        /**
         * Member business rules are applied through model events, so every
         * entry point (dashboard CRUD, POS, API) keeps the same behaviour.
         */
        Customer::creating( fn ( Customer $customer ) => $this->app->make( MemberService::class )->assertCanCreate( $customer ) );
        Customer::updating( fn ( Customer $customer ) => $this->app->make( MemberService::class )->assertCanUpdate( $customer ) );
        CustomerAccountHistory::creating( fn ( CustomerAccountHistory $history ) => $this->app->make( MemberService::class )->prepareHistory( $history ) );

        /**
         * 自动清理权限缓存
         * NexoPOS 核心将用户权限缓存 1 小时。当用户被创建、角色变更、
         * 或者店铺绑定关系变更时，必须踢掉旧缓存，否则新用户首次登录会提示权限不足。
         */
        $clearPermissionCache = function ( $model ) {
            $userId = $model instanceof User ? $model->id : ( $model->user_id ?? null );
            if ( $userId ) {
                Cache::forget( 'ns-all-permissions-' . $userId );
            }
        };

        User::saved( $clearPermissionCache );
        UserRoleRelation::saved( $clearPermissionCache );
        UserRoleRelation::deleted( $clearPermissionCache );
        UserStoreRelation::saved( $clearPermissionCache );
        UserStoreRelation::deleted( $clearPermissionCache );

        /**
         * Last line of defence for store qualification fields. CRUD returns a
         * 422 for store admins, but services/API can bypass CRUD. This event
         * silently reverts and audits instead of throwing, so background jobs
         * and direct model writes never fail unexpectedly.
         */
        if ( ! $this->storeFieldHooksRegistered ) {
            $this->storeFieldHooksRegistered = true;

            Store::updating( function ( Store $store ): void {
                $attempted = array_values( array_filter(
                    StoreService::PROTECTED_STORE_FIELDS,
                    fn ( $field ) => $store->isDirty( $field )
                ) );

                if ( empty( $attempted ) ) {
                    return;
                }

                $user = Auth::user();

                if ( ! $user instanceof User ) {
                    Log::info( 'NsMultiStore: CLI modified protected store fields', [
                        'store_id' => $store->id,
                        'fields' => $attempted,
                    ] );

                    return;
                }

                if ( app( StoreService::class )->hasAccessToAllStores( $user ) ) {
                    return;
                }

                foreach ( $attempted as $field ) {
                    $store->{$field} = $store->getOriginal( $field );
                }

                Log::warning( 'NsMultiStore: protected store fields reverted', [
                    'user_id' => $user->id,
                    'store_id' => $store->id,
                    'fields' => $attempted,
                ] );
            } );
        }

        /**
         * Non super admins can never create an administrator binding, even
         * when a service writes UserStoreRelation directly. CLI/queue writes
         * are allowed and audited.
         */
        UserStoreRelation::creating( function ( UserStoreRelation $relation ): void {
            $user = Auth::user();

            if ( ! $user instanceof User ) {
                Log::info( 'NsMultiStore: CLI created a store employee binding', [
                    'user_id' => $relation->user_id,
                    'store_id' => $relation->store_id,
                    'role_namespace' => $relation->role_namespace,
                ] );

                return;
            }

            if ( app( StoreService::class )->hasAccessToAllStores( $user ) ) {
                return;
            }

            $allowed = [ Role::STORECASHIER, Role::USER ];

            if ( ! in_array( $relation->role_namespace, $allowed, true ) ) {
                Log::warning( 'NsMultiStore: forced a safe store role on employee binding', [
                    'author_id' => $user->id,
                    'user_id' => $relation->user_id,
                    'store_id' => $relation->store_id,
                    'attempted_role' => $relation->role_namespace,
                ] );

                $relation->role_namespace = Role::STORECASHIER;
            }
        } );

        // Register StoreScope for Product model
        Product::addGlobalScope( app( StoreScope::class ) );

        /**
         * 全局商品创建后，自动为所有活跃店铺插入 nexopos_store_products 上架记录。
         * 不侵入核心 ProductService/ProductsController，兜底历史孤儿商品可跑
         * ns-multistore:sync-global-products。
         */
        Product::updating( function ( Product $product ): void {
            if ( $product->isDirty( 'scope' ) ) {
                self::$scopeBeforeUpdate[ $product->id ] = $product->getRawOriginal( 'scope' );
            }
        } );

        /**
         * 统一兜底拦截：防止 API 等绕过 CRUD 层直接创建幽灵商品 (store_id = NULL)
         */
        Product::creating( function ( Product $product ): void {
            // 如果是全局商品（明确指定了 platform），放行
            if ( $product->scope === 'platform' ) {
                return;
            }

            // 如果已经有 store_id，说明上游已经处理好了，放行
            if ( $product->store_id !== null ) {
                return;
            }

            // 兜底推导
            $currentStoreId = app()->bound( 'current_store_id' ) ? app( 'current_store_id' ) : null;
            $currentStore = app()->bound( 'current_store' ) ? app( 'current_store' ) : null;

            if ( $currentStoreId === null || $currentStore === null ) {
                if ( ! app()->runningInConsole() ) {
                    throw ValidationException::withMessages( [
                        'store' => [ __( '无法识别当前店铺上下文，请刷新页面后重新选择店铺。' ) ],
                    ] );
                }

                return;
            }

            if ( $currentStore->isChainHeadquarter() ) {
                $product->scope = 'chain';
            } else {
                $product->scope = 'store';
            }
            $product->store_id = $currentStoreId;
        } );

        Product::created( function ( Product $product ): void {
            if ( $product->scope !== 'platform' ) {
                return;
            }

            try {
                $storeIds = Store::where( 'status', Store::STATUS_ACTIVE )->pluck( 'id' )->all();

                foreach ( $storeIds as $storeId ) {
                    StoreProduct::firstOrCreate(
                        [ 'store_id' => $storeId, 'product_id' => $product->id ],
                        [
                            'is_active' => true,
                            'quantity' => 0,
                            'author_id' => Auth::id(),
                        ]
                    );
                }
            } catch ( \Throwable $e ) {
                Log::error(
                    'NsMultiStore: failed to auto-publish global product',
                    [
                        'product_id' => $product->id,
                        'error' => $e->getMessage(),
                    ]
                );
            }
        } );

        // Load API routes
        Route::middleware( 'api' )
            ->prefix( 'api' )
            ->group( __DIR__ . '/../Routes/api.php' );

        // Register console commands
        if ( $this->app->runningInConsole() ) {
            $this->commands( [
                SyncGlobalProductsCommand::class,
                FlushStoreAdminPermissionsCommand::class,
                CleanupImportFilesCommand::class,
                RebuildProductSalesStatsCommand::class,
            ] );
        }
    }
}
