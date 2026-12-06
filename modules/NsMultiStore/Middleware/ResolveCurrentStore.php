<?php

namespace Modules\NsMultiStore\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Modules\NsMultiStore\Services\StoreService;
use Symfony\Component\HttpFoundation\Response;

class ResolveCurrentStore
{
    /**
     * Determine the store used by the current request and share it
     * with the rest of the application.
     */
    public function handle( Request $request, Closure $next ): Response
    {
        $store = null;
        $user = $request->user() ?? \Illuminate\Support\Facades\Auth::user() ?? auth( 'web' )->user();

        if ( $request->hasSession() ) {
            /** @var StoreService $storeService */
            $storeService = app()->make( StoreService::class );

            $store = $storeService->resolveCurrentStore(
                $user instanceof User ? $user : null,
                $request->session()->get( StoreService::SESSION_KEY )
            );

            if ( $store ) {
                $request->session()->put( StoreService::SESSION_KEY, $store->id );
            }
        } elseif ( $user instanceof User ) {
            // API 无状态请求：尝试通过 Header 传参或默认第一个店兜底
            $storeId = $request->header( 'X-Store-Id' ) ?: $request->input( 'store_id' );
            /** @var StoreService $storeService */
            $storeService = app()->make( StoreService::class );
            $store = $storeService->resolveCurrentStore( $user, $storeId ? (int) $storeId : null );
        }

        app()->make( StoreService::class )->defineCurrentStore( $store );

        return $next( $request );
    }
}
