<?php

namespace Modules\NsMultiStore\Services;

use App\Jobs\ComputeCategoryProductsJob;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductUnitQuantity;
use App\Models\Unit;
use App\Models\UnitGroup;
use App\Services\ProductService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\NsMultiStore\Exceptions\ProductImportRowException;
use Modules\NsMultiStore\Models\StoreProduct;
use Throwable;

/**
 * 商品导入属于 NsMultiStore 模块（全量模块化方案 C）。
 * 复用核心 App\Services\ProductService 的商品创建链路，
 * scope/store_id 由调用方显式传入，不依赖 ProductCrud::filterPostInputs 或 Product::creating 兜底。
 */
class ProductImportService
{
    public const REQUIRED_COLUMNS = [ 'name', 'category_id', 'unit_group', 'unit_id', 'sale_price', 'barcode' ];

    public const OPTIONAL_COLUMNS = [ 'barcode_type', 'sku', 'parent_category_name', 'description', 'wholesale_price', 'quantity', 'status', 'type', 'stock_management' ];

    public const COLUMN_LABELS = [
        'name' => '商品名称',
        'category_id' => '分类名称',
        'parent_category_name' => '父分类名称',
        'unit_group' => '单位组名称',
        'unit_id' => '单位名称',
        'sale_price' => '售价',
        'barcode_type' => '条码类型',
        'sku' => 'SKU',
        'barcode' => '条码',
        'description' => '商品描述',
        'wholesale_price' => '批发价',
        'quantity' => '数量',
        'status' => '状态',
        'type' => '类型',
        'stock_management' => '库存管理',
    ];

    private const REFERENCE_NAME_COLUMNS = [
        'category_id' => 'category_name',
        'unit_group' => 'unit_group_name',
        'unit_id' => 'unit_name',
    ];

    private const HEADER_ALIASES = [
        'name' => 'name',
        '商品名称' => 'name',
        'category_id' => 'category_id',
        '分类ID' => 'category_id',
        'category_name' => 'category_name',
        '分类名称' => 'category_name',
        'parent_category_name' => 'parent_category_name',
        '父分类名称' => 'parent_category_name',
        '一级分类名称' => 'parent_category_name',
        'unit_group' => 'unit_group',
        '单位组ID' => 'unit_group',
        'unit_group_name' => 'unit_group_name',
        '单位组名称' => 'unit_group_name',
        'unit_id' => 'unit_id',
        '单位ID' => 'unit_id',
        'unit_name' => 'unit_name',
        '单位名称' => 'unit_name',
        'sale_price' => 'sale_price',
        '售价' => 'sale_price',
        'barcode_type' => 'barcode_type',
        '条码类型' => 'barcode_type',
        'sku' => 'sku',
        'SKU' => 'sku',
        'barcode' => 'barcode',
        '条码' => 'barcode',
        'description' => 'description',
        '商品描述' => 'description',
        'wholesale_price' => 'wholesale_price',
        '批发价' => 'wholesale_price',
        'quantity' => 'quantity',
        '数量' => 'quantity',
        'status' => 'status',
        '状态' => 'status',
        'type' => 'type',
        '类型' => 'type',
        'stock_management' => 'stock_management',
        '库存管理' => 'stock_management',
    ];

    public const ASYNC_THRESHOLD = 50;

    private const BARCODE_TYPES = [ 'ean8', 'ean13', 'code128', 'upca', 'upce' ];

    private const BARCODE_TYPE_ALIASES = [
        'ean8' => 'ean8',
        'ean13' => 'ean13',
        'code128' => 'code128',
        'upca' => 'upca',
        'upc-a' => 'upca',
        'upce' => 'upce',
        'upc-e' => 'upce',
    ];

    public function __construct(
        protected ProductService $productService
    ) {
        // ...
    }

    /**
     * 下载模板使用的中文表头，必填列追加 *。
     */
    public static function templateHeaders(): array
    {
        return array_map(
            fn ( string $column ): string => self::COLUMN_LABELS[ $column ]
                . ( in_array( $column, self::REQUIRED_COLUMNS, true ) ? '*' : '' ),
            array_merge( self::REQUIRED_COLUMNS, self::OPTIONAL_COLUMNS )
        );
    }

    /**
     * 把中英文表头统一归一化为内部英文键，兼容必填标记 * / ／（必填）。
     */
    public static function canonicalizeHeaders( array $headers ): array
    {
        return array_map( function ( $header ): string {
            $header = is_string( $header ) ? trim( $header ) : '';
            $key = trim( str_replace( [ '*', '＊', '（必填）', '(必填)' ], '', $header ) );

            return self::HEADER_ALIASES[ $key ] ?? $header;
        }, $headers );
    }

    /**
     * 必填列校验：ID 表头与名称表头均可满足同一字段。
     */
    public static function missingRequiredHeaders( array $headers ): array
    {
        $missing = [];

        foreach ( self::REQUIRED_COLUMNS as $column ) {
            $candidates = [ $column ];

            if ( isset( self::REFERENCE_NAME_COLUMNS[ $column ] ) ) {
                $candidates[] = self::REFERENCE_NAME_COLUMNS[ $column ];
            }

            if ( empty( array_intersect( $candidates, $headers ) ) ) {
                $missing[] = $column;
            }
        }

        return $missing;
    }

    /**
     * 将常见 Excel 编码自动转换为 UTF-8；UTF-8 BOM 保留，后续解析会剥除。
     */
    public static function normalizeFileEncoding( string $absolutePath ): void
    {
        $content = file_get_contents( $absolutePath );

        if ( $content === false ) {
            throw new \Exception( __( 'Unable to read the uploaded file.' ) );
        }

        if ( str_starts_with( $content, "\xFF\xFE" ) ) {
            $content = mb_convert_encoding( substr( $content, 2 ), 'UTF-8', 'UTF-16LE' );
        } elseif ( str_starts_with( $content, "\xFE\xFF" ) ) {
            $content = mb_convert_encoding( substr( $content, 2 ), 'UTF-8', 'UTF-16BE' );
        } elseif ( ! str_starts_with( $content, "\xEF\xBB\xBF" ) && ! mb_check_encoding( $content, 'UTF-8' ) ) {
            $converted = @iconv( 'GB18030', 'UTF-8', $content );

            if ( $converted === false ) {
                throw new \Exception( __( 'The CSV file must be UTF-8 or GB18030 encoded.' ) );
            }

            $content = $converted;
        }

        if ( file_put_contents( $absolutePath, $content ) === false ) {
            throw new \Exception( __( 'Unable to normalize the uploaded file encoding.' ) );
        }
    }

    private function countRows( string $absolutePath ): int
    {
        $handle = fopen( $absolutePath, 'rb' );

        if ( $handle === false ) {
            return 0;
        }

        $bom = fread( $handle, 3 );

        if ( $bom !== "\xEF\xBB\xBF" ) {
            rewind( $handle );
        }

        fgetcsv( $handle );
        $count = 0;

        while ( ( $row = fgetcsv( $handle ) ) !== false ) {
            if ( count( $row ) === 1 && trim( (string) $row[ 0 ] ) === '' ) {
                continue;
            }

            $count++;
        }

        fclose( $handle );

        return $count;
    }

    private function setProgress( ?string $key, string $status, int $processed, int $total, array $extra = [] ): void
    {
        if ( $key === null || $key === '' ) {
            return;
        }

        $cacheKey = 'product-import-progress:' . $key;
        $oldState = Cache::get( $cacheKey );
        $payload = is_array( $oldState ) ? $oldState : [];

        Cache::put( $cacheKey, array_merge( $payload, [
            'status' => $status,
            'processed' => $processed,
            'total' => $total,
        ], $extra ), now()->addMinutes( 30 ) );
    }

    private function flushErrorCsv( ?string $progressKey, array $errors, array $notices, int $processed ): void
    {
        if ( $progressKey === null || $progressKey === '' || $processed % 50 !== 0 ) {
            return;
        }

        if ( empty( $errors ) && empty( $notices ) ) {
            return;
        }

        $this->writeErrorCsv( $errors, $notices, $progressKey );
    }

    /**
     * 条码类型可留空：按条码长度自动识别中国大陆常见编码，其他情况回退 code128。
     */
    private function normalizeBarcodeType( array $data ): array
    {
        $type = strtolower( trim( (string) ( $data[ 'barcode_type' ] ?? '' ) ) );
        $type = str_replace( [ ' ', '-', '_' ], '', $type );

        if ( $type !== '' ) {
            $data[ 'barcode_type' ] = self::BARCODE_TYPE_ALIASES[ $type ] ?? $type;

            return $data;
        }

        $barcode = trim( (string) ( $data[ 'barcode' ] ?? '' ) );

        $data[ 'barcode_type' ] = ctype_digit( $barcode )
            ? match ( strlen( $barcode ) ) {
                8 => 'ean8',
                12 => 'upca',
                13 => 'ean13',
                default => 'code128',
            }
        : 'code128';

        return $data;
    }

    /**
     * 只按条码判重：默认查询让 StoreScope 决定可见范围。
     * 门店/连锁导入排除 platform 商品（由本地商品覆盖）；platform 导入只查 platform 商品。
     *
     * @return array{ column: string, raw: string, reason: string }|null
     */
    private function findExistingProduct( array $data, string $scope, ?int $storeId ): ?array
    {
        $barcode = trim( (string) ( $data[ 'barcode' ] ?? '' ) );

        if ( $barcode === '' ) {
            return null;
        }

        $query = Product::where( 'barcode', $barcode );

        if ( $scope === 'platform' ) {
            $query->where( 'scope', 'platform' );
        } else {
            $query->where( 'scope', '!=', 'platform' );
        }

        $product = $query->orderBy( 'id' )->first();

        if ( ! $product instanceof Product ) {
            return null;
        }

        return [
            'column' => 'barcode',
            'raw' => $barcode,
            'reason' => sprintf(
                __( 'Barcode %s already exists (product: %s). This row was skipped.' ),
                $barcode,
                $product->name
            ),
        ];
    }

    /**
     * SKU 冲突预检：门店/连锁导入覆盖本店私有商品、所有 platform 商品（无论 status / is_active），
     * 以及连锁体系内 status=available 的 chain 商品；platform 导入只查 platform 商品。
     * 显式构造范围是为了让预检与核心 getProductUsingSKU() 在 StoreScope 下的可见性一致。
     *
     * @return array{ 0: array, 1: array|null }
     */
    private function resolveSku( array $data, int $lineNumber, string $scope, ?int $storeId ): array
    {
        $sku = trim( (string) ( $data[ 'sku' ] ?? '' ) );
        $visibleStoreIds = app()->bound( 'visible_store_ids' ) ? (array) app( 'visible_store_ids' ) : [];

        $exists = function ( string $candidate ) use ( $scope, $storeId, $visibleStoreIds ): bool {
            $query = Product::withoutGlobalScopes()->where( 'sku', $candidate );

            if ( $scope === 'platform' ) {
                $query->where( 'scope', 'platform' );

                return $query->exists();
            }

            $query->where( function ( $subQuery ) use ( $storeId, $visibleStoreIds ): void {
                $subQuery->where( 'scope', 'store' )
                    ->where( 'store_id', $storeId );

                $subQuery->orWhere( 'scope', 'platform' );

                if ( ! empty( $visibleStoreIds ) ) {
                    $subQuery->orWhere( function ( $chainQuery ) use ( $visibleStoreIds ): void {
                        $chainQuery->where( 'scope', 'chain' )
                            ->whereIn( 'store_id', $visibleStoreIds )
                            ->where( 'status', 'available' );
                    } );
                }
            } );

            return $query->exists();
        };

        if ( $sku === '' || ! $exists( $sku ) ) {
            return [ $data, null ];
        }

        $suffix = 2;

        do {
            $candidate = $sku . '-' . $suffix;
            $suffix++;
        } while ( $exists( $candidate ) );

        $data[ 'sku' ] = $candidate;

        return [
            $data,
            [
                'line' => $lineNumber,
                'column' => 'sku',
                'raw' => $sku,
                'reason' => sprintf(
                    __( 'SKU "%s" already exists and was changed to "%s".' ),
                    $sku,
                    $candidate
                ),
            ],
        ];
    }

    /**
     * 导入商品。scope/store_id/author_id 由调用方（Controller 或 Job）显式传入，
     * 绝不依赖 ProductCrud::filterPostInputs 或 Product::creating 兜底。
     *
     * @return array{ success: int, skipped: int, failed: int, total: int, errors: array, skippedRows: array, notices: array, autoCreatedCategories: int, errorCsvHash: ?string, errorCsvUrl: ?string }
     */
    public function import( string $filePath, string $scope, ?int $storeId, int $authorId, int $operatorId, ?string $progressKey = null, bool $autoCreate = true ): array
    {
        if ( ! app()->bound( StoreService::class ) ) {
            throw new \RuntimeException( '商品导入功能依赖多店铺模块（NsMultiStore）。' );
        }

        app()->instance( 'product_import_in_progress', true );

        $categoryIds = [];
        $autoCreatedCategories = [];

        try {
        $absolutePath = Storage::disk( 'public' )->path( $filePath );
        self::normalizeFileEncoding( $absolutePath );
        $totalRows = $this->countRows( $absolutePath );
        $this->setProgress( $progressKey, 'running', 0, $totalRows );
        $handle = fopen( $absolutePath, 'rb' );

        if ( $handle === false ) {
            throw new \Exception( __( 'Unable to open the import file.' ) );
        }

        // 已由 normalizeFileEncoding 转为 UTF-8，这里只剥除 BOM
        $bom = fread( $handle, 3 );
        if ( $bom !== "\xEF\xBB\xBF" ) {
            rewind( $handle );
        }

        $headers = fgetcsv( $handle );

        if ( ! is_array( $headers ) ) {
            fclose( $handle );

            throw new \Exception( __( 'The CSV file is empty or has an invalid header.' ) );
        }

        $headers = self::canonicalizeHeaders( $headers );
        $missing = self::missingRequiredHeaders( $headers );

        if ( ! empty( $missing ) ) {
            fclose( $handle );

            throw new \Exception( sprintf(
                __( 'The CSV is missing required columns: %s' ),
                implode( ', ', $missing )
            ) );
        }

        $success = 0;
        $skipped = 0;
        $failed = 0;
        $errors = [];
        $skippedRows = [];
        $notices = [];
        $lineNumber = 1;
        $processed = 0;

        // fgetcsv 流式逐行读取，不整文件载入
        // 导入期间关闭模型广播，避免每行产生 BroadcastableModelEventOccurred 队列任务。
        // 使用匿名函数 + 引用捕获（fn 箭头函数按值捕获会导致计数器失效）。
        Model::withoutBroadcasting( function () use (
            $handle, $headers, $totalRows, $progressKey, $scope, $storeId, $authorId, $autoCreate,
            &$lineNumber, &$success, &$skipped, &$failed, &$errors, &$skippedRows,
            &$notices, &$processed, &$categoryIds, &$autoCreatedCategories
        ) {
        while ( ( $row = fgetcsv( $handle ) ) !== false ) {
            $lineNumber++;

            if ( count( $row ) === 1 && trim( (string) $row[ 0 ] ) === '' ) {
                continue;
            }

            if ( ! mb_check_encoding( implode( '', $row ), 'UTF-8' ) ) {
                $errors[] = [
                    'line' => $lineNumber,
                    'column' => __( '(row)' ),
                    'raw' => '',
                    'reason' => __( 'Invalid UTF-8 encoding.' ),
                ];
                $failed++;
                $processed++;
                $this->setProgress( $progressKey, 'running', $processed, $totalRows );
                $this->flushErrorCsv( $progressKey, $errors, $notices, $processed );

                continue;
            }

            $row = array_slice( $row, 0, count( $headers ) );
            $row = array_pad( $row, count( $headers ), '' );
            $data = array_combine( $headers, $row );
            $data = $this->normalizeBarcodeType( $data );

            $existing = $this->findExistingProduct( $data, $scope, $storeId );

            if ( $existing !== null ) {
                $skipped++;
                $skippedRows[] = [ 'line' => $lineNumber ] + $existing;
                $processed++;
                $this->setProgress( $progressKey, 'running', $processed, $totalRows );
                $this->flushErrorCsv( $progressKey, $errors, $notices, $processed );

                continue;
            }

            try {
                $data = $this->resolveReferences( $data, $authorId, $scope, $storeId, $autoCreate, $lineNumber, $autoCreatedCategories, $notices );
                $this->validateRow( $data );
                [ $data, $skuNotice ] = $this->resolveSku( $data, $lineNumber, $scope, $storeId );

                if ( $skuNotice !== null ) {
                    $notices[] = $skuNotice;
                }

                $this->importRow( $data, $scope, $storeId, $authorId );
                $success++;
                $categoryIds[ (int) $data[ 'category_id' ] ] = (int) $data[ 'category_id' ];
            } catch ( ProductImportRowException $exception ) {
                $errors[] = [
                    'line' => $lineNumber,
                    'column' => $exception->column,
                    'raw' => $exception->rawValue,
                    'reason' => $exception->getMessage(),
                ];
                $failed++;
            } catch ( Throwable $exception ) {
                $errors[] = [
                    'line' => $lineNumber,
                    'column' => __( '(row)' ),
                    'raw' => '',
                    'reason' => $exception->getMessage(),
                ];
                $failed++;
            }

            $processed++;
            $this->setProgress( $progressKey, 'running', $processed, $totalRows );
            $this->flushErrorCsv( $progressKey, $errors, $notices, $processed );
        }
        } );

        fclose( $handle );

        $errorCsvHash = null;
        $errorCsvUrl = null;

        if ( ! empty( $errors ) || ! empty( $notices ) ) {
            [ $errorCsvHash, $errorCsvUrl ] = $this->writeErrorCsv( $errors, $notices, $progressKey );
        }

        $doneExtra = [
            'success' => $success,
            'skipped' => $skipped,
            'failed' => $failed,
            'notices' => count( $notices ),
        ];

        if ( $errorCsvHash !== null ) {
            $doneExtra[ 'errorCsvHash' ] = $errorCsvHash;
        }

        if ( $errorCsvUrl !== null ) {
            $doneExtra[ 'errorCsvUrl' ] = $errorCsvUrl;
        }

        $this->setProgress( $progressKey, 'done', $processed, $totalRows, $doneExtra );

        // 导入结束后按分类去重重算商品数；失败仅告警，不阻塞导入结果返回。
        try {
            foreach ( $categoryIds as $id ) {
                $category = ProductCategory::find( $id );

                if ( $category instanceof ProductCategory ) {
                    ComputeCategoryProductsJob::dispatch( $category );
                }
            }
        } catch ( Throwable $exception ) {
            Log::warning( 'Batch recompute after import failed: ' . $exception->getMessage() );
        }

        return [
            'success' => $success,
            'skipped' => $skipped,
            'failed' => $failed,
            'total' => $success + $skipped + $failed,
            'errors' => array_slice( $errors, 0, 5 ),
            'skippedRows' => array_slice( $skippedRows, 0, 5 ),
            'notices' => array_slice( $notices, 0, 5 ),
            'autoCreatedCategories' => count( $autoCreatedCategories ),
            'errorCsvHash' => $errorCsvHash,
            'errorCsvUrl' => $errorCsvUrl,
        ];
        } finally {
            app()->forgetInstance( 'product_import_in_progress' );

            if ( isset( $handle ) && is_resource( $handle ) ) {
                fclose( $handle );
            }
        }
    }

    /**
     * 分类按名称匹配；找不到时按 $autoCreate 决定自动新建或报错。
     * 二级分类必须先匹配一级分类（parent_id 为空或 0），再限定 parent_id 匹配二级分类。
     * 分类可见范围由导入的 scope/storeId 显式决定，不依赖请求上下文。
     * 单位组/单位找不到时始终自动新建。
     *
     * @param array $autoCreatedCategories 自动新建分类收集器（name/id），按引用回传
     * @param array $notices               提示信息收集器，按引用回传
     */
    private function resolveReferences( array $data, int $authorId, string $scope, ?int $storeId, bool $autoCreate, int $lineNumber, array &$autoCreatedCategories, array &$notices ): array
    {
        $applyCategoryVisibility = function ( $query ) use ( $scope, $storeId ): void {
            if ( $scope === 'platform' ) {
                $query->whereNull( 'store_id' );

                return;
            }

            if ( $storeId === null ) {
                $query->whereRaw( '1 = 0' );

                return;
            }

            $query->where( function ( $builder ) use ( $storeId ): void {
                $builder->whereNull( 'store_id' )
                    ->orWhere( 'store_id', $storeId );
            } );
        };

        $categoryName = trim( (string) ( $data[ 'category_name' ] ?? '' ) );
        $parentName = trim( (string) ( $data[ 'parent_category_name' ] ?? '' ) );
        $parentId = null;

        if ( $parentName !== '' ) {
            $parent = $this->findCategoryByName( $parentName, null, $applyCategoryVisibility );

            if ( ! $parent instanceof ProductCategory ) {
                if ( ! $autoCreate ) {
                    throw new ProductImportRowException(
                        'parent_category_name',
                        $parentName,
                        sprintf( __( 'Category "%s" does not exist. Please create it first.' ), $parentName )
                    );
                }

                $parent = $this->resolveOrCreateCategory( $parentName, null, $authorId, $scope, $storeId, $lineNumber, $autoCreatedCategories, $notices );
            }

            $parentId = (int) $parent->id;
        }

        if ( $categoryName !== '' ) {
            $category = $this->findCategoryByName( $categoryName, $parentId, $applyCategoryVisibility );

            if ( ! $category instanceof ProductCategory ) {
                if ( ! $autoCreate ) {
                    $reason = $parentName !== ''
                        ? sprintf(
                            __( 'Category "%s" does not exist under parent "%s". Please create it first.' ),
                            $categoryName,
                            $parentName
                        )
                        : sprintf( __( 'Category "%s" does not exist. Please create it first.' ), $categoryName );

                    throw new ProductImportRowException(
                        'category_name',
                        $categoryName,
                        $reason
                    );
                }

                $category = $this->resolveOrCreateCategory( $categoryName, $parentId, $authorId, $scope, $storeId, $lineNumber, $autoCreatedCategories, $notices );
            }

            $data[ 'category_id' ] = (int) $category->id;
        }

        $groupName = trim( (string) ( $data[ 'unit_group_name' ] ?? '' ) );
        $groupId = isset( $data[ 'unit_group' ] ) ? (int) $data[ 'unit_group' ] : 0;

        if ( $groupName !== '' ) {
            $group = UnitGroup::withoutGlobalScopes()->where( 'name', $groupName )->first();

            if ( ! $group instanceof UnitGroup ) {
                $group = new UnitGroup;
                $group->name = $groupName;
                $group->description = '';
                $group->author_id = $authorId;
                $group->save();
            }

            $groupId = (int) $group->id;
            $data[ 'unit_group' ] = $groupId;
        }

        $unitName = trim( (string) ( $data[ 'unit_name' ] ?? '' ) );

        if ( $unitName !== '' ) {
            $unitQuery = Unit::withoutGlobalScopes()->where( 'name', $unitName );

            if ( $groupId > 0 ) {
                $unitQuery->where( 'group_id', $groupId );
            }

            $unit = $unitQuery->first();

            if ( ! $unit instanceof Unit ) {
                $unit = new Unit;
                $unit->name = $unitName;
                $unit->identifier = Str::slug( $unitName ) . '-' . strtolower( Str::random( 4 ) );
                $unit->description = '';
                $unit->group_id = $groupId;
                $unit->value = 1;
                $unit->base_unit = $groupId > 0
                    ? ! Unit::withoutGlobalScopes()->where( 'group_id', $groupId )->where( 'base_unit', true )->exists()
                    : false;
                $unit->author_id = $authorId;
                $unit->save();
            }

            $data[ 'unit_id' ] = (int) $unit->id;
        }

        return $data;
    }

    /**
     * 按名称查找分类：parentId 为 null 时匹配一级分类，否则匹配该父下的二级分类。
     * 复用导入的 scope/storeId 可见范围，不依赖请求上下文。
     */
    private function findCategoryByName( string $name, ?int $parentId, callable $applyCategoryVisibility ): ?ProductCategory
    {
        $query = ProductCategory::where( 'name', $name )->where( $applyCategoryVisibility );

        if ( $parentId !== null ) {
            $query->where( 'parent_id', $parentId );
        } else {
            $query->where( function ( $query ): void {
                $query->whereNull( 'parent_id' )->orWhere( 'parent_id', 0 );
            } );
        }

        $category = $query->orderBy( 'id' )->first();

        return $category instanceof ProductCategory ? $category : null;
    }

    /**
     * 分类模板导入专用：按名称（含父级）查找分类，找不到则创建。
     *
     * 复用 findCategoryByName / resolveOrCreateCategory 的查重与归属语义，
     * 但不引入导入特有的行号/notice/收集器概念：查到即 skipped，未查到即 created。
     * 可见范围由 scope/storeId 显式决定，不依赖请求上下文。
     *
     * @return array{ category: ProductCategory, created: bool, skipped: bool }
     */
    public function resolveCategoryForTemplate(
        string $name,
        ?int $parentId,
        string $scope,
        ?int $storeId,
        int $authorId
    ): array {
        $applyCategoryVisibility = function ( $query ) use ( $scope, $storeId ): void {
            if ( $scope === 'platform' ) {
                $query->whereNull( 'store_id' );

                return;
            }

            if ( $storeId === null ) {
                $query->whereRaw( '1 = 0' );

                return;
            }

            $query->where( function ( $builder ) use ( $storeId ): void {
                $builder->whereNull( 'store_id' )->orWhere( 'store_id', $storeId );
            } );
        };

        $existing = $this->findCategoryByName( $name, $parentId, $applyCategoryVisibility );

        if ( $existing instanceof ProductCategory ) {
            return [ 'category' => $existing, 'created' => false, 'skipped' => true ];
        }

        $autoCreatedCategories = [];
        $notices = [];
        $category = $this->resolveOrCreateCategory(
            $name,
            $parentId,
            $authorId,
            $scope,
            $storeId,
            0,
            $autoCreatedCategories,
            $notices
        );

        return [ 'category' => $category, 'created' => true, 'skipped' => false ];
    }

    /**
     * 分类不存在时自动创建：先做相似度提示，再创建并记录审计信息。
     * 归属按 scope 显式设置（platform → 公共 null；store → 本店 storeId），
     * 不依赖请求上下文，避免队列/无 Auth 场景下模型兜底误判。
     *
     * @param array $autoCreatedCategories 自动新建分类收集器（name/id），按引用回传
     * @param array $notices               提示信息收集器，按引用回传
     */
    private function resolveOrCreateCategory(
        string $name,
        ?int $parentId,
        int $authorId,
        string $scope,
        ?int $storeId,
        int $lineNumber,
        array &$autoCreatedCategories,
        array &$notices
    ): ProductCategory {
        $visibility = function ( $query ) use ( $scope, $storeId ): void {
            if ( $scope === 'platform' ) {
                $query->whereNull( 'store_id' );

                return;
            }

            if ( $storeId === null ) {
                $query->whereRaw( '1 = 0' );

                return;
            }

            $query->where( function ( $builder ) use ( $storeId ): void {
                $builder->whereNull( 'store_id' )->orWhere( 'store_id', $storeId );
            } );
        };

        $existingNames = ProductCategory::where( $visibility )->pluck( 'name' )->all();

        foreach ( $existingNames as $existingName ) {
            if ( levenshtein( $name, (string) $existingName ) <= 2 ) {
                $notices[] = [
                    'line' => $lineNumber,
                    'column' => 'category_name',
                    'raw' => $name,
                    'reason' => sprintf(
                        __( 'Auto-created category "%s" is similar to existing category "%s". Please verify.' ),
                        $name,
                        $existingName
                    ),
                ];

                break;
            }
        }

        $category = new ProductCategory;
        $category->name = $name;
        $category->parent_id = $parentId;
        $category->store_id = $scope === 'platform' ? null : $storeId;
        $category->author_id = $authorId;
        $category->displays_on_pos = true;
        $category->description = '';
        $category->save();

        $autoCreatedCategories[] = [ 'name' => $name, 'id' => (int) $category->id ];
        Log::info( 'Auto-created category', [
            'name' => $name,
            'id' => (int) $category->id,
            'store_id' => $category->store_id,
            'parent_id' => $parentId,
        ] );

        return $category;
    }

    /**
     * 首轮外键匹配只接受 ID，不解析名称。
     */
    private function validateRow( array $data ): void
    {
        foreach ( self::REQUIRED_COLUMNS as $column ) {
            $raw = (string) ( $data[ $column ] ?? '' );

            if ( trim( $raw ) === '' ) {
                throw new ProductImportRowException(
                    $column,
                    $raw,
                    sprintf( __( '%s is required.' ), $column )
                );
            }
        }

        foreach ( [ 'category_id', 'unit_group', 'unit_id' ] as $column ) {
            if ( ! ctype_digit( (string) $data[ $column ] ) ) {
                throw new ProductImportRowException(
                    $column,
                    (string) $data[ $column ],
                    __( 'Must be an existing ID.' )
                );
            }
        }

        if ( ! ProductCategory::withoutGlobalScopes()->find( (int) $data[ 'category_id' ] ) ) {
            throw new ProductImportRowException(
                'category_id',
                (string) $data[ 'category_id' ],
                __( 'Category ID does not exist.' )
            );
        }

        if ( ! UnitGroup::withoutGlobalScopes()->find( (int) $data[ 'unit_group' ] ) ) {
            throw new ProductImportRowException(
                'unit_group',
                (string) $data[ 'unit_group' ],
                __( 'Unit group ID does not exist.' )
            );
        }

        if ( ! Unit::withoutGlobalScopes()->find( (int) $data[ 'unit_id' ] ) ) {
            throw new ProductImportRowException(
                'unit_id',
                (string) $data[ 'unit_id' ],
                __( 'Unit ID does not exist.' )
            );
        }

        foreach ( [ 'sale_price', 'wholesale_price', 'quantity' ] as $column ) {
            $raw = (string) ( $data[ $column ] ?? '' );

            if ( trim( $raw ) === '' ) {
                continue;
            }

            if ( ! is_numeric( $raw ) || (float) $raw < 0 ) {
                throw new ProductImportRowException(
                    $column,
                    $raw,
                    __( 'Must be a non-negative number.' )
                );
            }
        }

        $enums = [
            'barcode_type' => self::BARCODE_TYPES,
            'status' => [ 'available', 'unavailable' ],
            'type' => [ 'tangible', 'intangible' ],
            'stock_management' => [ 'enabled', 'disabled' ],
        ];

        foreach ( $enums as $column => $allowed ) {
            $raw = trim( (string) ( $data[ $column ] ?? '' ) );

            if ( $raw !== '' && ! in_array( $raw, $allowed, true ) ) {
                throw new ProductImportRowException(
                    $column,
                    $raw,
                    sprintf( __( 'Allowed values: %s' ), implode( ', ', $allowed ) )
                );
            }
        }
    }

    /**
     * 单行独立事务：product + unit_quantities + store_products（本地商品）。
     * platform 商品不手动插 store_products，由 Product::created 自动上架，
     * 这里仅同步 quantity，避免 firstOrCreate 重复。
     */
    private function importRow( array $data, string $scope, ?int $storeId, int $authorId ): void
    {
        DB::transaction( function () use ( $data, $scope, $storeId, $authorId ) {
            $quantity = trim( (string) ( $data[ 'quantity' ] ?? '' ) ) === ''
                ? 0.0
                : (float) $data[ 'quantity' ];

            $fields = [
                'name' => $data[ 'name' ],
                'category_id' => (int) $data[ 'category_id' ],
                'barcode_type' => $data[ 'barcode_type' ],
                'author_id' => $authorId,
                'scope' => $scope,
                'store_id' => $storeId,
                'status' => trim( (string) ( $data[ 'status' ] ?? '' ) ) === '' ? 'available' : $data[ 'status' ],
                'type' => trim( (string) ( $data[ 'type' ] ?? '' ) ) === '' ? 'tangible' : $data[ 'type' ],
                'stock_management' => trim( (string) ( $data[ 'stock_management' ] ?? '' ) ) === '' ? 'enabled' : $data[ 'stock_management' ],
                'units' => [
                    'unit_group' => (int) $data[ 'unit_group' ],
                    'selling_group' => [
                        [
                            'unit_id' => (int) $data[ 'unit_id' ],
                            'sale_price_edit' => (float) $data[ 'sale_price' ],
                            'wholesale_price_edit' => trim( (string) ( $data[ 'wholesale_price' ] ?? '' ) ) === ''
                                ? 0.0
                                : (float) $data[ 'wholesale_price' ],
                        ],
                    ],
                ],
            ];

            foreach ( [ 'sku', 'barcode', 'description' ] as $column ) {
                if ( trim( (string) ( $data[ $column ] ?? '' ) ) !== '' ) {
                    $fields[ $column ] = $data[ $column ];
                }
            }

            if ( $scope !== 'platform' ) {
                $this->deactivateCurrentStorePlatformListing( $fields, $storeId );
            }

            $result = $this->productService->createSimpleProduct( $fields );
            $product = $result[ 'data' ][ 'product' ];

            // CSV quantity 只写核心库存 unit_quantities.quantity；没填则 0
            ProductUnitQuantity::withoutGlobalScopes()
                ->where( 'product_id', $product->id )
                ->where( 'unit_id', (int) $data[ 'unit_id' ] )
                ->update( [ 'quantity' => $quantity ] );

            if ( $scope === 'platform' ) {
                // 决策 B：platform 商品由 Product::created 自动上架，store_products.quantity 保持 0，
                // 不把 CSV quantity 同步到各店，各店库存后续自行调整。
            } else {
                StoreProduct::withoutGlobalScopes()->firstOrCreate(
                    [
                        'store_id' => $storeId,
                        'product_id' => $product->id,
                    ],
                    [
                        'is_active' => true,
                        'quantity' => $quantity,
                        'author_id' => $authorId,
                    ]
                );
            }
        } );
    }

    /**
     * 门店导入仅在条码命中 platform 商品时，停用当前店的上架记录。
     * 只改 nexopos_store_products.is_active，不改 nexopos_products.status，也不影响其他店铺。
     */
    private function deactivateCurrentStorePlatformListing( array $fields, ?int $storeId ): void
    {
        $barcode = trim( (string) ( $fields[ 'barcode' ] ?? '' ) );

        if ( $barcode === '' || $storeId === null ) {
            return;
        }

        $platformProductIds = Product::withoutGlobalScopes()
            ->where( 'scope', 'platform' )
            ->where( 'barcode', $barcode )
            ->pluck( 'id' );

        if ( $platformProductIds->isEmpty() ) {
            return;
        }

        StoreProduct::withoutGlobalScopes()
            ->where( 'store_id', $storeId )
            ->whereIn( 'product_id', $platformProductIds )
            ->where( 'is_active', true )
            ->update( [ 'is_active' => false ] );
    }

    /**
     * 错误 CSV 固定四列：行号 | 列名 | 原始值 | 错误原因。
     *
     * @return array{ 0: string, 1: string } [ hash, url ]
     */
    private function writeErrorCsv( array $errors, array $notices = [], ?string $progressKey = null ): array
    {
        $progressState = $progressKey !== null && $progressKey !== ''
            ? Cache::get( 'product-import-progress:' . $progressKey )
            : null;
        $hash = is_array( $progressState ) && ! empty( $progressState[ 'errorCsvHash' ] )
            ? $progressState[ 'errorCsvHash' ]
            : Str::random( 24 );
        $relativePath = 'imports/errors/product-import-' . $hash . '.csv';
        $absolutePath = Storage::disk( 'public' )->path( $relativePath );
        $directory = dirname( $absolutePath );

        if ( ! is_dir( $directory ) ) {
            mkdir( $directory, 0755, true );
        }

        $handle = fopen( $absolutePath, 'w' );

        fputcsv( $handle, [
            __( '行号' ),
            __( '列名' ),
            __( '原始值' ),
            __( '错误原因' ),
        ] );

        foreach ( $errors as $error ) {
            fputcsv( $handle, [
                $error[ 'line' ],
                $error[ 'column' ],
                $error[ 'raw' ],
                $error[ 'reason' ],
            ] );
        }

        foreach ( $notices as $notice ) {
            fputcsv( $handle, [
                $notice[ 'line' ],
                $notice[ 'column' ],
                $notice[ 'raw' ],
                __( 'Notice' ) . '：' . $notice[ 'reason' ],
            ] );
        }

        fclose( $handle );

        $url = ns()->url( '/dashboard/products/import/errors/' . $hash );
        Cache::put( 'product-import-errors:' . $hash, $relativePath, now()->addDays( 7 ) );

        if ( is_array( $progressState ) ) {
            Cache::put( 'product-import-progress:' . $progressKey, array_merge( $progressState, [
                'errorCsvHash' => $hash,
                'errorCsvUrl' => $url,
            ] ), now()->addMinutes( 30 ) );
        }

        return [ $hash, $url ];
    }
}
