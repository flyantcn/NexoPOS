<?php

use App\Http\Middleware\ClearRequestCacheMiddleware;
use App\Http\Middleware\NsRestrictMiddleware;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Modules\NsMultiStore\Http\Controllers\AutoCategoryRulesController;
use Modules\NsMultiStore\Http\Controllers\CategoryCleanupController;
use Modules\NsMultiStore\Http\Controllers\CategoryTemplateController;
use Modules\NsMultiStore\Http\Controllers\ProductImportController;
use Modules\NsMultiStore\Http\Controllers\ProductIsolationController;
use Modules\NsMultiStore\Http\Controllers\StorePosSettingsController;

Route::prefix( 'ns-multistore' )->middleware( [
    SubstituteBindings::class,
] )->group( function (): void {
    Route::prefix( 'products' )->middleware( [ 'auth:sanctum', 'ns.store' ] )->group( function (): void {
        Route::get( '/', [ ProductIsolationController::class, 'index' ] )->name( ns()->routeName( 'ns.multistore.products.index' ) );
        Route::get( '/global-pool', [ ProductIsolationController::class, 'globalPool' ] )->name( ns()->routeName( 'ns.multistore.products.global-pool' ) );
        Route::post( '/global', [ ProductIsolationController::class, 'storeGlobal' ] )->name( ns()->routeName( 'ns.multistore.products.store-global' ) );
        Route::post( '/local', [ ProductIsolationController::class, 'storeLocal' ] )->name( ns()->routeName( 'ns.multistore.products.store-local' ) );
        Route::post( '/{product}/publish', [ ProductIsolationController::class, 'publish' ] )->name( ns()->routeName( 'ns.multistore.products.publish' ) );
        Route::post( '/{product}/unpublish', [ ProductIsolationController::class, 'unpublish' ] )->name( ns()->routeName( 'ns.multistore.products.unpublish' ) );
        Route::patch( '/{product}/deactivate', [ ProductIsolationController::class, 'deactivate' ] )->name( ns()->routeName( 'ns.multistore.products.deactivate' ) );
        Route::post( '/{product}/inventory', [ ProductIsolationController::class, 'adjustInventory' ] )->name( ns()->routeName( 'ns.multistore.products.inventory' ) );
    } );
} );

// My-store POS settings. The store is resolved from the request context,
// never from client input, so a store admin can only manage his own store.
Route::prefix( 'ns-multistore/my-store/settings/pos' )->middleware( [
    'auth:sanctum',
    SubstituteBindings::class,
    ClearRequestCacheMiddleware::class,
] )->group( function (): void {
    Route::get( '/', [ StorePosSettingsController::class, 'getForm' ] )
        ->name( ns()->routeName( 'ns.multistore.my-store.settings.pos.form' ) );
    Route::post( '/', [ StorePosSettingsController::class, 'saveForm' ] )
        ->name( ns()->routeName( 'ns.multistore.my-store.settings.pos.save' ) );
} );

// Product import API (kept under /api/products/import for backward compatibility)
// Middleware stack aligned with core api-base.php: auth:sanctum + SubstituteBindings + ClearRequestCache.
Route::middleware( [ 'auth:sanctum', SubstituteBindings::class, ClearRequestCacheMiddleware::class ] )
    ->group( function (): void {
        Route::post( 'products/import/upload', [ ProductImportController::class, 'upload' ] )
            ->middleware( NsRestrictMiddleware::arguments( 'nexopos.import.products' ) );
        Route::post( 'products/import', [ ProductImportController::class, 'import' ] )
            ->middleware( NsRestrictMiddleware::arguments( 'nexopos.import.products' ) );
        Route::get( 'products/import/progress/{token}', [ ProductImportController::class, 'progress' ] )
            ->middleware( NsRestrictMiddleware::arguments( 'nexopos.import.products' ) );
        Route::get( 'products/import/tasks', [ ProductImportController::class, 'listTasks' ] )
            ->middleware( NsRestrictMiddleware::arguments( 'nexopos.import.products' ) )
            ->name( ns()->routeName( 'ns.products.import.tasks' ) );

        Route::get( 'products/category-templates', [ CategoryTemplateController::class, 'index' ] )
            ->middleware( NsRestrictMiddleware::arguments( 'nexopos.import.category-templates' ) );
        Route::post( 'products/category-templates/apply', [ CategoryTemplateController::class, 'apply' ] )
            ->middleware( NsRestrictMiddleware::arguments( 'nexopos.import.category-templates' ) );

        Route::get( 'products/category-auto-rules', [ AutoCategoryRulesController::class, 'getRule' ] )
            ->middleware( NsRestrictMiddleware::arguments( 'nexopos.read.categories' ) );
        Route::put( 'products/category-auto-rules', [ AutoCategoryRulesController::class, 'saveRule' ] )
            ->middleware( NsRestrictMiddleware::arguments( 'nexopos.update.categories' ) );
        Route::post( 'products/category-auto-rules/preview', [ AutoCategoryRulesController::class, 'preview' ] )
            ->middleware( NsRestrictMiddleware::arguments( 'nexopos.update.categories' ) );
        Route::post( 'products/category-auto-rules/execute', [ AutoCategoryRulesController::class, 'execute' ] )
            ->middleware( NsRestrictMiddleware::arguments( 'nexopos.update.categories' ) );
        Route::get( 'products/category-auto-rules/progress/{token}', [ AutoCategoryRulesController::class, 'progress' ] )
            ->middleware( NsRestrictMiddleware::arguments( 'nexopos.update.categories' ) );
        Route::get( 'products/category-auto-rules/suggestion-config', [ AutoCategoryRulesController::class, 'getSuggestionConfig' ] )
            ->middleware( NsRestrictMiddleware::arguments( 'nexopos.read.categories' ) );
        Route::post( 'products/category-auto-rules/gap-categories', [ AutoCategoryRulesController::class, 'createGapCategories' ] )
            ->middleware( NsRestrictMiddleware::arguments( 'nexopos.update.categories' ) );

        Route::post( 'products/categories/cleanup/analyze', [ CategoryCleanupController::class, 'analyze' ] )
            ->middleware( NsRestrictMiddleware::arguments( 'nexopos.update.categories' ) );
        Route::post( 'products/categories/cleanup/execute', [ CategoryCleanupController::class, 'execute' ] )
            ->middleware( NsRestrictMiddleware::arguments( 'nexopos.update.categories' ) );
    } );
