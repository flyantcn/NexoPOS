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
use Modules\NsMultiStore\Services\ProductImportService;
use Throwable;

class ImportProductsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(
        public string $filePath,
        public string $scope,
        public ?int $storeId,
        public int $authorId,
        public int $operatorId,
        public ?string $progressKey = null
    ) {
        // ...
    }

    public function handle( ProductImportService $importService, NotificationService $notificationService ): void
    {
        $result = $importService->import(
            $this->filePath,
            $this->scope,
            $this->storeId,
            $this->authorId,
            $this->operatorId,
            $this->progressKey
        );

        $actions = [];

        if ( $result[ 'errorCsvUrl' ] !== null ) {
            $actions[] = Notification::action(
                __( 'Download Error CSV' ),
                $result[ 'errorCsvUrl' ]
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

    public function failed( Throwable $exception ): void
    {
        if ( $this->progressKey !== null && $this->progressKey !== '' ) {
            $key = 'product-import-progress:' . $this->progressKey;
            $state = Cache::get( $key );

            Cache::put( $key, array_merge(
                is_array( $state ) ? $state : [ 'processed' => 0, 'total' => 0 ],
                [
                    'status' => 'failed',
                    'message' => $exception->getMessage(),
                ]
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
