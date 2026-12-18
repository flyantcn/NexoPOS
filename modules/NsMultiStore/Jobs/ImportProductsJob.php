<?php

namespace Modules\NsMultiStore\Jobs;

use App\Classes\Notification;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Services\ProductImportService;
use Modules\NsMultiStore\Services\StoreService;
use Throwable;

class ImportProductsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $timeout = 300;

    public function __construct(
        public string $filePath,
        public string $scope,
        public ?int $storeId,
        public int $authorId,
        public int $operatorId,
        public ?string $progressKey = null,
        public bool $autoCreate = true
    ) {
        $this->onQueue( 'imports' );
    }

    public function handle( ProductImportService $importService, NotificationService $notificationService ): void
    {
        // 防御：上一次执行若 fatal 中断，import() 的 finally 可能未执行，
        // 这里先清理标记，避免污染当前 job 及后续 job。
        app()->forgetInstance( 'product_import_in_progress' );

        $this->restoreStoreContext();

        $result = $importService->import(
            $this->filePath,
            $this->scope,
            $this->storeId,
            $this->authorId,
            $this->operatorId,
            $this->progressKey,
            $this->autoCreate
        );

        $actions = [];

        if ( $result[ 'errorCsvUrl' ] !== null ) {
            $actions[] = Notification::action(
                __( 'Download Error CSV' ),
                $result[ 'errorCsvUrl' ],
                '',
                [ 'download' => true ]
            );
        }

        $operator = User::find( $this->operatorId );

        if ( $operator instanceof User ) {
            $notificationService->create(
                title: __( 'Product import completed' ),
                description: sprintf(
                    __( 'Imported: %d, Failed: %d.' ),
                    $result[ 'success' ],
                    $result[ 'failed' ]
                ),
                url: ns()->route( 'ns.dashboard.products' ),
                identifier: 'product-import-done-' . md5( $this->filePath ),
                actions: $actions
            )->dispatchForUsers( collect( [ $operator ] ) );
        }
    }

    /**
     * queue worker 没有 HTTP 中间件；这里按导入任务携带的店铺/操作者重建 StoreScope 所需上下文，
     * 使同步导入与异步导入的可见范围、条码判重和 SKU 预检保持一致。
     */
    private function restoreStoreContext(): void
    {
        $storeService = app( StoreService::class );
        $operator = User::find( $this->operatorId );
        $store = $this->storeId !== null ? Store::find( $this->storeId ) : null;

        if ( $store instanceof Store ) {
            $storeService->defineCurrentStore( $store );
            $visibleStoreIds = $storeService->getVisibleStoreIds();

            app()->instance( 'current_store_id', $store->id );
            app()->instance( 'current_store', $store );
            app()->instance( 'visible_store_ids', $visibleStoreIds );

            return;
        }

        // platform 超管导入没有 current store；提供非空可见店铺列表即可让 StoreScope 走全局池。
        $storeService->defineCurrentStore( null );
        $visibleStoreIds = $operator instanceof User
            ? $storeService->getUserStores( $operator )->pluck( 'id' )->all()
            : Store::where( 'status', Store::STATUS_ACTIVE )->pluck( 'id' )->all();
        $storeService->defineVisibleStoreIds( $visibleStoreIds );

        app()->instance( 'current_store_id', null );
        app()->instance( 'current_store', null );
        app()->instance( 'visible_store_ids', $visibleStoreIds );
    }

    public function failed( Throwable $exception ): void
    {
        if ( $this->progressKey !== null && $this->progressKey !== '' ) {
            $key = 'product-import-progress:' . $this->progressKey;
            $state = Cache::get( $key );
            $update = [
                'status' => 'failed',
                'message' => $exception->getMessage(),
            ];

            if ( is_array( $state ) ) {
                foreach ( [ 'errorCsvHash', 'errorCsvUrl' ] as $field ) {
                    if ( ! empty( $state[ $field ] ) ) {
                        $update[ $field ] = $state[ $field ];
                    }
                }
            }

            Cache::put( $key, array_merge(
                is_array( $state ) ? $state : [ 'processed' => 0, 'total' => 0 ],
                $update
            ), now()->addMinutes( 30 ) );
        }

        Log::error( 'Product import job failed.', [
            'file' => $this->filePath,
            'scope' => $this->scope,
            'store_id' => $this->storeId,
            'operator_id' => $this->operatorId,
            'error' => $exception->getMessage(),
        ] );

        $operator = User::find( $this->operatorId );

        if ( $operator instanceof User ) {
            app( NotificationService::class )->create(
                title: __( 'Product import failed' ),
                description: sprintf(
                    __( 'The product import failed: %s' ),
                    $exception->getMessage()
                ),
                url: ns()->route( 'ns.dashboard.products' ),
                identifier: 'product-import-failed-' . md5( $this->filePath )
            )->dispatchForUsers( collect( [ $operator ] ) );
        }
    }
}
