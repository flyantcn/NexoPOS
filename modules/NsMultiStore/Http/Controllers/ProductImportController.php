<?php

namespace Modules\NsMultiStore\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Services\NotificationService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\NsMultiStore\Jobs\ImportProductsJob;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Services\ProductImportService;
use Modules\NsMultiStore\Services\StoreService;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProductImportController extends Controller
{
    public function showImportPage()
    {
        ns()->restrict( [ 'nexopos.import.products' ] );

        return view( 'nsmultistore::pages.dashboard.products.import', [
            'title' => __( 'Import Products' ),
            'description' => __( 'Import products from a CSV file' ),
            'uploadUrl' => ns()->url( '/api/products/import/upload' ),
            'importUrl' => ns()->url( '/api/products/import' ),
            'progressUrl' => ns()->url( '/api/products/import/progress/__TOKEN__' ),
            'tasksUrl' => ns()->url( '/api/products/import/tasks' ),
            'templateUrl' => ns()->route( 'ns.dashboard.products.import-template' ),
            'requiredColumns' => implode( ', ', array_slice(
                ProductImportService::templateHeaders(),
                0,
                count( ProductImportService::REQUIRED_COLUMNS )
            ) ),
            'optionalColumns' => implode( ', ', array_slice(
                ProductImportService::templateHeaders(),
                count( ProductImportService::REQUIRED_COLUMNS )
            ) ),
        ] );
    }

    /**
     * 流式下载商品导入 CSV 模板（列头 + 一行示例数据）。
     */
    public function downloadTemplate(): StreamedResponse
    {
        ns()->restrict( [ 'nexopos.import.products' ] );

        $headers = ProductImportService::templateHeaders();

        $example = [
            '示例商品',
            '示例分类',
            '示例单位组',
            '示例单位',
            9.99,
            'code128',
            'SAMPLE-001',
            '1234567890123',
            '示例商品描述',
            7.99,
            10,
            'available',
            'tangible',
            'enabled',
        ];

        return response()->streamDownload( function () use ( $headers, $example ): void {
            $handle = fopen( 'php://output', 'w' );

            fwrite( $handle, "\xEF\xBB\xBF" );
            fputcsv( $handle, $headers );
            fputcsv( $handle, $example );

            fclose( $handle );
        }, '商品导入模版.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ] );
    }

    /**
     * 上传 CSV：自动转码为 UTF-8、剥除 BOM、存 public disk，返回 filePath 与行数。
     */
    public function upload( Request $request )
    {
        ns()->restrict( [ 'nexopos.import.products' ] );

        $request->validate( [
            'file' => 'required|file|mimes:csv,txt|max:10240',
        ] );

        $file = $request->file( 'file' );
        $originalFileName = $file->getClientOriginalName();
        ProductImportService::normalizeFileEncoding( $file->getRealPath() );
        $handle = fopen( $file->getRealPath(), 'rb' );

        if ( $handle === false ) {
            throw new Exception( __( 'Unable to open the uploaded file.' ) );
        }

        if ( fread( $handle, 3 ) !== "\xEF\xBB\xBF" ) {
            rewind( $handle );
        }

        $rows = 0;
        $headers = fgetcsv( $handle );

        if ( ! is_array( $headers ) ) {
            fclose( $handle );

            throw new Exception( __( 'The CSV file is empty or has an invalid header.' ) );
        }

        $headers = ProductImportService::canonicalizeHeaders( $headers );
        $missing = ProductImportService::missingRequiredHeaders( $headers );

        if ( ! empty( $missing ) ) {
            fclose( $handle );

            throw new Exception( sprintf(
                __( 'The CSV is missing required columns: %s' ),
                implode( ', ', $missing )
            ) );
        }

        while ( ( $row = fgetcsv( $handle ) ) !== false ) {
            if ( count( $row ) === 1 && trim( (string) $row[ 0 ] ) === '' ) {
                continue;
            }

            if ( ! mb_check_encoding( implode( '', $row ), 'UTF-8' ) ) {
                fclose( $handle );

                throw new Exception( __( 'The CSV file must be UTF-8 encoded.' ) );
            }

            $rows++;
        }

        fclose( $handle );

        $hash = Str::random( 24 );
        $path = 'imports/' . $hash . '.csv';
        Storage::disk( 'public' )->put( $path, file_get_contents( $file->getRealPath() ) );

        return [
            'status' => 'success',
            'data' => [
                'filePath' => $path,
                'fileName' => $originalFileName,
                'rows' => $rows,
                'async' => $rows > ProductImportService::ASYNC_THRESHOLD,
            ],
        ];
    }

    /**
     * 提交导入：Controller 根据角色+上下文计算 scope/store_id 后显式传入。
     */
    public function import( Request $request, ProductImportService $importService, NotificationService $notificationService )
    {
        ns()->restrict( [ 'nexopos.import.products' ] );

        $request->validate( [
            'filePath' => 'required|string',
            'importToken' => 'nullable|string|max:80',
            'fileName' => 'nullable|string|max:255',
            'autoCreate' => 'nullable|boolean',
        ] );

        $filePath = $request->input( 'filePath' );
        $progressKey = $request->input( 'importToken' ) ?: Str::random( 24 );
        $autoCreate = $request->boolean( 'autoCreate', true );

        if ( ! Storage::disk( 'public' )->exists( $filePath ) ) {
            throw new Exception( __( 'The uploaded file no longer exists.' ) );
        }

        [ $scope, $storeId ] = $this->resolveScope();
        $authorId = (int) $request->user()->id;
        $operatorId = $authorId;

        $originalFileName = basename( (string) $request->input( 'fileName' ) );

        if ( $originalFileName === '' || $originalFileName === '.' ) {
            $originalFileName = basename( $filePath );
        }

        $this->rememberUserTask(
            $authorId,
            $this->currentStoreId(),
            $progressKey,
            $filePath,
            $originalFileName
        );

        $handle = fopen( Storage::disk( 'public' )->path( $filePath ), 'rb' );

        if ( fread( $handle, 3 ) !== "\xEF\xBB\xBF" ) {
            rewind( $handle );
        }

        fgetcsv( $handle );
        $rows = 0;

        while ( ( $row = fgetcsv( $handle ) ) !== false ) {
            if ( count( $row ) === 1 && trim( (string) $row[ 0 ] ) === '' ) {
                continue;
            }

            $rows++;
        }

        fclose( $handle );

        if ( $rows > ProductImportService::ASYNC_THRESHOLD ) {
            Cache::put( 'product-import-progress:' . $progressKey, [
                'status' => 'queued',
                'processed' => 0,
                'total' => $rows,
            ], now()->addMinutes( 30 ) );

            ImportProductsJob::dispatch(
                $filePath,
                $scope,
                $storeId,
                $authorId,
                $operatorId,
                $progressKey,
                $autoCreate
            );

            $notificationService->create(
                title: __( 'Product import queued' ),
                description: sprintf( __( '%d product(s) are being imported in the background.' ), $rows ),
                url: ns()->route( 'ns.dashboard.products' ),
                identifier: 'product-import-queued-' . md5( $filePath )
            )->dispatchForUsers( collect( [ $request->user() ] ) );

            return [
                'status' => 'success',
                'data' => [
                    'mode' => 'queued',
                    'rows' => $rows,
                    'progressToken' => $progressKey,
                    'message' => __( 'The import has been queued. You will be notified when it completes.' ),
                ],
            ];
        }

        $result = $importService->import( $filePath, $scope, $storeId, $authorId, $operatorId, $progressKey, $autoCreate );

        return [
            'status' => 'success',
            'data' => array_merge( [ 'mode' => 'sync' ], $result ),
        ];
    }

    /**
     * 导入进度轮询接口。进度键由提交导入时传入，前端据此显示进度条。
     */
    public function progress( string $token ): array
    {
        ns()->restrict( [ 'nexopos.import.products' ] );

        $state = Cache::get( 'product-import-progress:' . $token );

        if ( ! is_array( $state ) ) {
            $state = [
                'status' => 'queued',
                'processed' => 0,
                'total' => 0,
            ];
        }

        return [
            'status' => 'success',
            'data' => $state,
        ];
    }

    public function downloadErrors( string $hash ): StreamedResponse
    {
        ns()->restrict( [ 'nexopos.import.products' ] );

        $relativePath = Cache::get( 'product-import-errors:' . $hash );

        if ( ! is_string( $relativePath ) || ! Storage::disk( 'public' )->exists( $relativePath ) ) {
            abort( 404 );
        }

        return Storage::disk( 'public' )->download( $relativePath, 'product-import-errors.csv' );
    }

    /**
     * 列出当前用户、当前店铺最近提交的导入任务，并附带最新进度。
     */
    public function listTasks(): array
    {
        ns()->restrict( [ 'nexopos.import.products' ] );

        $cacheKey = $this->userTasksCacheKey( (int) Auth::id(), $this->currentStoreId() );
        $tasks = Cache::get( $cacheKey );

        if ( ! is_array( $tasks ) ) {
            $tasks = [];
        }

        $cutoff = now()->subMinutes( 30 )->getTimestamp();
        $result = [];

        foreach ( $tasks as $task ) {
            if ( ! is_array( $task ) || ! isset( $task[ 'token' ] ) || ! is_string( $task[ 'token' ] ) ) {
                continue;
            }

            $progress = Cache::get( 'product-import-progress:' . $task[ 'token' ] );
            $task[ 'progress' ] = is_array( $progress ) ? $progress : null;

            if ( in_array( $task[ 'progress' ][ 'status' ] ?? null, [ 'done', 'failed' ], true ) ) {
                $createdAt = isset( $task[ 'createdAt' ] ) ? strtotime( (string) $task[ 'createdAt' ] ) : false;

                if ( $createdAt !== false && $createdAt < $cutoff ) {
                    continue;
                }
            }

            $result[] = $task;
        }

        return [
            'status' => 'success',
            'data' => array_values( $result ),
        ];
    }

    private function userTasksCacheKey( int $userId, ?int $storeId ): string
    {
        return 'product-import-user-tasks:' . $userId . ':' . ( $storeId ?? '' );
    }

    private function currentStoreId(): ?int
    {
        if ( ! app()->bound( 'current_store_id' ) ) {
            return null;
        }

        $storeId = app( 'current_store_id' );

        return is_numeric( $storeId ) ? (int) $storeId : null;
    }

    private function rememberUserTask( int $userId, ?int $storeId, string $token, string $filePath, string $fileName ): void
    {
        $cacheKey = $this->userTasksCacheKey( $userId, $storeId );
        $existing = Cache::get( $cacheKey );
        $tasks = is_array( $existing ) ? $existing : [];

        $tasks = array_values( array_filter( $tasks, fn ( $task ) => is_array( $task ) && ( $task[ 'token' ] ?? null ) !== $token ) );

        $tasks[] = [
            'token' => $token,
            'filePath' => $filePath,
            'fileName' => $fileName,
            'createdAt' => now()->toDateTimeString(),
        ];

        if ( count( $tasks ) > 20 ) {
            $tasks = array_slice( $tasks, -20 );
        }

        Cache::put( $cacheKey, $tasks, now()->addMinutes( 30 ) );
    }

    /**
     * 超管=platform / 连锁总店=chain / 连锁分店=store / 单店=store。
     * 与 ProductCrud::filterPostInputs 的 isChainHeadquarter() else 分支一致：
     * 分店走 store scope，store_id = 分店自己。
     *
     * @return array{ 0: string, 1: ?int }
     */
    private function resolveScope(): array
    {
        $user = request()->user();

        if ( $user instanceof User && $user->roles->contains( fn ( $role ) => $role->namespace === Role::ADMIN ) ) {
            return [ 'platform', null ];
        }

        /** @var StoreService $storeService */
        $storeService = app( StoreService::class );

        if ( ! $user instanceof User || $storeService->getUserStores( $user )->isEmpty() ) {
            throw ValidationException::withMessages( [
                'store' => [ __m( '您尚未绑定任何店铺，请联系管理员。', 'NsMultiStore' ) ],
            ] );
        }

        $currentStoreId = app()->bound( 'current_store_id' ) ? app( 'current_store_id' ) : null;
        $currentStore = app()->bound( 'current_store' ) ? app( 'current_store' ) : null;

        if ( $currentStoreId === null ) {
            throw ValidationException::withMessages( [
                'store' => [ __m( 'Unable to identify the current store context.', 'NsMultiStore' ) ],
            ] );
        }

        if ( $currentStore instanceof Store && $currentStore->isChainHeadquarter() ) {
            return [ 'chain', $currentStoreId ];
        }

        return [ 'store', $currentStoreId ];
    }
}
