<?php

use App\Http\Middleware\Authenticate;
use App\Http\Middleware\ClearRequestCacheMiddleware;
use App\Http\Middleware\HandleCommonRoutesMiddleware;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Modules\NsMultiStore\Http\Controllers\ProductImportController;
use Modules\NsMultiStore\Http\Controllers\StoreController;
use Modules\NsMultiStore\Http\Controllers\StoreEmployeeController;
use Modules\NsMultiStore\Http\Controllers\StorePosSettingsController;
use Modules\NsMultiStore\Http\Controllers\UserStoreController;

Route::middleware( [
    Authenticate::class,
    HandleCommonRoutesMiddleware::class,
    ClearRequestCacheMiddleware::class,
    SubstituteBindings::class,
] )->group( function (): void {
    Route::get( '/dashboard/multistore/stores', [ StoreController::class, 'listStores' ] )
        ->name( ns()->routeName( 'ns.multistore.stores.list' ) );

    Route::get( '/dashboard/multistore/stores/create', [ StoreController::class, 'createStore' ] )
        ->name( ns()->routeName( 'ns.multistore.stores.create' ) );

    Route::get( '/dashboard/multistore/stores/edit/{store}', [ StoreController::class, 'editStore' ] )
        ->name( ns()->routeName( 'ns.multistore.stores.edit' ) );

    Route::get( '/dashboard/multistore/my-store', [ StoreController::class, 'myStore' ] )
        ->name( ns()->routeName( 'ns.multistore.stores.my-store' ) );

    Route::get( '/dashboard/multistore/my-store/settings/pos', [ StorePosSettingsController::class, 'showForm' ] )
        ->name( ns()->routeName( 'ns.multistore.my-store.settings.pos' ) );

    Route::get( '/dashboard/multistore/my-store/employees', [ StoreEmployeeController::class, 'index' ] )
        ->name( ns()->routeName( 'ns.multistore.my-store.employees.index' ) );

    Route::post( '/dashboard/multistore/my-store/employees', [ StoreEmployeeController::class, 'store' ] )
        ->name( ns()->routeName( 'ns.multistore.my-store.employees.store' ) );

    Route::post( '/dashboard/multistore/stores/switch/{store}', [ StoreController::class, 'switchStore' ] )
        ->name( ns()->routeName( 'ns.multistore.stores.switch' ) );

    Route::get( '/dashboard/multistore/users-stores', [ UserStoreController::class, 'listUserStores' ] )
        ->name( ns()->routeName( 'ns.multistore.users-stores.list' ) );

    Route::get( '/dashboard/multistore/users-stores/create', [ UserStoreController::class, 'createUserStore' ] )
        ->name( ns()->routeName( 'ns.multistore.users-stores.create' ) );

    Route::get( '/dashboard/multistore/users-stores/edit/{relation}', [ UserStoreController::class, 'editUserStore' ] )
        ->name( ns()->routeName( 'ns.multistore.users-stores.edit' ) );

    Route::get( '/dashboard/products/import', [ ProductImportController::class, 'showImportPage' ] )
        ->name( ns()->routeName( 'ns.dashboard.products.import' ) );

    Route::get( '/dashboard/products/import/template', [ ProductImportController::class, 'downloadTemplate' ] )
        ->name( ns()->routeName( 'ns.dashboard.products.import-template' ) );

    Route::get( '/dashboard/products/import/errors/{hash}', [ ProductImportController::class, 'downloadErrors' ] )
        ->name( ns()->routeName( 'ns.dashboard.products.import-errors' ) );
} );
