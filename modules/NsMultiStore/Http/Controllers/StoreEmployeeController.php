<?php

namespace Modules\NsMultiStore\Http\Controllers;

use App\Exceptions\NotEnoughPermissionException;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\RateLimiter;
use Modules\NsMultiStore\Http\Requests\CreateStoreEmployeeRequest;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Services\StoreEmployeeService;
use Modules\NsMultiStore\Services\StoreService;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

class StoreEmployeeController extends Controller
{
    /**
     * Display the employee management page for the current store.
     * Platform super admins may open the page without a selected store;
     * store administrators must have a manageable current store.
     */
    public function index()
    {
        ns()->restrict( [ 'nexopos.create.own-store-employees' ] );

        $user = request()->user();

        if ( ! $user instanceof User ) {
            throw new NotEnoughPermissionException(
                __m( 'You must be logged in to manage the employees of a store.', 'NsMultiStore' )
            );
        }

        $storeService = app()->make( StoreService::class );
        $storeId = app()->bound( 'current_store_id' ) ? app( 'current_store_id' ) : null;
        $store = $storeId ? Store::find( $storeId ) : null;

        if ( ! $storeService->hasAccessToAllStores( $user ) ) {
            if ( ! $store instanceof Store ) {
                throw new NotEnoughPermissionException(
                    __m( 'Unable to identify the store you manage.', 'NsMultiStore' )
                );
            }

            $storeService->assertCanManageCurrentStore( $store );
        }

        return view( 'nsmultistore::pages.dashboard.multistore.employees' );
    }

    /**
     * Create an employee bound to the store of the current request.
     * The route has no store id parameter; the store always comes from the
     * server-side context resolved by ResolveCurrentStore.
     */
    public function store( CreateStoreEmployeeRequest $request, StoreEmployeeService $employeeService ): JsonResponse
    {
        ns()->restrict( [ 'nexopos.create.own-store-employees' ] );

        $storeId = app()->bound( 'current_store_id' ) ? app( 'current_store_id' ) : null;
        $store = $storeId ? Store::find( $storeId ) : null;

        if ( ! $store instanceof Store ) {
            throw new NotEnoughPermissionException(
                __m( 'Unable to identify the store you manage.', 'NsMultiStore' )
            );
        }

        $storeService = app()->make( StoreService::class );

        if ( ! $storeService->hasAccessToAllStores( $request->user() ) ) {
            $key = 'store-employee-create:' . $store->id . ':' . $request->ip();

            if ( ! RateLimiter::attempt( $key, 10, fn () => true, 3600 ) ) {
                throw new TooManyRequestsHttpException( 3600, __m( 'Too many employees created. Please try again later.', 'NsMultiStore' ) );
            }
        }

        /**
         * Only whitelisted fields are read. role_namespace and store_id are
         * never taken from the request.
         */
        $data = $request->only( [ 'username', 'email', 'first_name', 'last_name' ] );

        $user = $employeeService->createForStore( $data, $store );

        return new JsonResponse( [
            'status' => 'success',
            'message' => __m( 'The employee has been invited successfully.', 'NsMultiStore' ),
            'data' => [
                'id' => $user->id,
                'username' => $user->username,
                'email' => $user->email,
            ],
        ] );
    }
}
