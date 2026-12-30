<?php

namespace Modules\NsMultiStore\Http\Controllers;

use App\Exceptions\NotAllowedException;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\NsMultiStore\Jobs\ExecuteAutoCategoryRulesJob;
use Modules\NsMultiStore\Services\AutoCategoryRulesService;

class AutoCategoryRulesController extends Controller
{
    public function __construct(
        protected AutoCategoryRulesService $rulesService
    ) {}

    /**
     * Return the saved rule for the current store.
     */
    public function getRule(): array
    {
        ns()->restrict( [ 'nexopos.read.categories' ] );

        return [
            'status' => 'success',
            'data' => $this->rulesService->getRule(),
        ];
    }

    /**
     * Persist a rule for the current store.
     */
    public function saveRule( Request $request ): array
    {
        ns()->restrict( [ 'nexopos.update.categories', 'nexopos.update.products' ] );

        try {
            $rule = $this->rulesService->saveRule( $request->all() );
        } catch ( InvalidArgumentException|NotAllowedException $exception ) {
            return [
                'status' => 'error',
                'message' => $exception->getMessage(),
            ];
        }

        return [
            'status' => 'success',
            'message' => __( 'The category rule has been saved.' ),
            'data' => $rule,
        ];
    }

    /**
     * Preview affected products (read only).
     */
    public function preview( Request $request ): array
    {
        ns()->restrict( [ 'nexopos.update.categories', 'nexopos.update.products' ] );

        try {
            $result = $this->rulesService->preview(
                $request->all(),
                (int) $request->input( 'page', 1 ),
                (int) $request->input( 'per_page', 15 ),
                (string) $request->input( 'confidence', 'all' )
            );
        } catch ( InvalidArgumentException|NotAllowedException $exception ) {
            return [
                'status' => 'error',
                'message' => $exception->getMessage(),
            ];
        }

        return [
            'status' => 'success',
            'data' => $result,
        ];
    }

    /**
     * Queue the reclassification for the current store and return a progress token.
     */
    public function execute( Request $request ): array
    {
        ns()->restrict( [ 'nexopos.update.categories', 'nexopos.update.products' ] );

        try {
            $prepared = $this->rulesService->prepareExecution( $request->all(), (int) auth()->id() );

            ExecuteAutoCategoryRulesJob::dispatch(
                $prepared[ 'rule' ],
                $prepared[ 'operator_id' ],
                $prepared[ 'store_id' ],
                $prepared[ 'token' ]
            );
        } catch ( InvalidArgumentException|NotAllowedException $exception ) {
            return [
                'status' => 'error',
                'message' => $exception->getMessage(),
            ];
        }

        return [
            'status' => 'success',
            'message' => __( 'The reclassification has been queued.' ),
            'data' => [
                'token' => $prepared[ 'token' ],
                'total' => $prepared[ 'total' ],
            ],
        ];
    }

    /**
     * Return the progress state of a queued reclassification.
     */
    public function progress( string $token ): array
    {
        ns()->restrict( [ 'nexopos.update.categories', 'nexopos.update.products' ] );

        $state = $this->rulesService->getProgress( $token );

        if ( $state === null ) {
            abort( 404 );
        }

        return [
            'status' => 'success',
            'data' => $state,
        ];
    }

    /**
     * Return the suggestion dictionary, target scopes and gap categories.
     */
    public function getSuggestionConfig(): array
    {
        ns()->restrict( [ 'nexopos.read.categories' ] );

        try {
            return [
                'status' => 'success',
                'data' => $this->rulesService->suggestionConfig(),
            ];
        } catch ( NotAllowedException $exception ) {
            return [
                'status' => 'error',
                'message' => $exception->getMessage(),
            ];
        }
    }

    /**
     * Create store-private level-2 categories for standard tree gaps.
     */
    public function createGapCategories(): array
    {
        ns()->restrict( [ 'nexopos.update.categories', 'nexopos.update.products' ] );

        try {
            return [
                'status' => 'success',
                'message' => __( 'Missing categories have been created.' ),
                'data' => $this->rulesService->createGapCategories(),
            ];
        } catch ( NotAllowedException $exception ) {
            return [
                'status' => 'error',
                'message' => $exception->getMessage(),
            ];
        }
    }
}
