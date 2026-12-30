<?php

namespace Modules\NsMultiStore\Jobs;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Services\AutoCategoryRulesService;
use Modules\NsMultiStore\Services\StoreService;
use Throwable;

class ExecuteAutoCategoryRulesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $timeout = 600;

    public function __construct(
        public array $rule,
        public int $operatorId,
        public ?int $storeId,
        public string $token
    ) {
        $this->onQueue( 'imports' );
    }

    public function handle( AutoCategoryRulesService $rulesService ): void
    {
        // Queue workers have no HTTP store middleware; rebuild the store scope
        // before running the grouped update so store isolation stays identical.
        $this->restoreStoreContext();

        $rulesService->execute( $this->rule, $this->operatorId, $this->token );
    }

    /**
     * Rebuild current_store_id / current_store / visible_store_ids for the worker.
     */
    private function restoreStoreContext(): void
    {
        // ProductCategory::visibleToCurrentStore() reads Auth::user(); without an
        // authenticated operator the worker would only see platform categories.
        $operator = User::find( $this->operatorId );

        if ( $operator instanceof User ) {
            Auth::setUser( $operator );
        }

        $storeService = app( StoreService::class );
        $store = $this->storeId !== null ? Store::find( $this->storeId ) : null;

        if ( $store instanceof Store ) {
            $storeService->defineCurrentStore( $store );
            $visibleStoreIds = $storeService->getVisibleStoreIds();

            app()->instance( 'current_store_id', $store->id );
            app()->instance( 'current_store', $store );
            app()->instance( 'visible_store_ids', $visibleStoreIds );

            return;
        }

        $storeService->defineCurrentStore( null );
        $visibleStoreIds = Store::where( 'status', Store::STATUS_ACTIVE )->pluck( 'id' )->all();
        $storeService->defineVisibleStoreIds( $visibleStoreIds );

        app()->instance( 'current_store_id', null );
        app()->instance( 'current_store', null );
        app()->instance( 'visible_store_ids', $visibleStoreIds );
    }

    public function failed( Throwable $exception ): void
    {
        $key = AutoCategoryRulesService::progressCacheKey( $this->token );
        $state = Cache::get( $key );
        $payload = is_array( $state ) ? $state : [ 'token' => $this->token ];

        Cache::put( $key, array_merge( $payload, [
            'status' => 'failed',
            'error' => $exception->getMessage(),
            'updated_at' => now()->toIso8601String(),
        ] ), now()->addSeconds( AutoCategoryRulesService::PROGRESS_TTL_SECONDS ) );

        Log::error( 'category_auto_rules_job_failed', [
            'token' => $this->token,
            'store_id' => $this->storeId,
            'operator_id' => $this->operatorId,
            'error' => $exception->getMessage(),
        ] );
    }
}
