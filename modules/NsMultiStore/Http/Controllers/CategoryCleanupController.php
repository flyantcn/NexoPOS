<?php

namespace Modules\NsMultiStore\Http\Controllers;

use App\Exceptions\NotEnoughPermissionException;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Modules\NsMultiStore\Services\CategoryCleanupService;

class CategoryCleanupController extends Controller
{
    public function __construct(
        protected CategoryCleanupService $cleanupService
    ) {}

    /**
     * Read-only analysis of store-visible categories.
     */
    public function analyze( Request $request ): array
    {
        ns()->restrict( [ 'nexopos.update.categories' ] );

        return [
            'status' => 'success',
            'data' => $this->cleanupService->analyze(),
        ];
    }

    /**
     * Disable or delete the selected categories.
     */
    public function execute( Request $request ): array
    {
        ns()->restrict( [ 'nexopos.update.categories' ] );

        $action = (string) $request->input( 'action', CategoryCleanupService::ACTION_DISABLE );

        if ( $action === CategoryCleanupService::ACTION_DELETE ) {
            $canDelete = ns()->allowedTo( 'nexopos.delete.categories' )
                || ns()->allowedTo( 'nexopos.delete.own-store.categories' );

            if ( ! $canDelete ) {
                throw new NotEnoughPermissionException( __( '您没有删除分类的权限。' ) );
            }
        }

        $result = $this->cleanupService->execute(
            (array) $request->input( 'ids', [] ),
            $action,
            (int) auth()->id()
        );

        return [
            'status' => 'success',
            'data' => $result,
        ];
    }
}
