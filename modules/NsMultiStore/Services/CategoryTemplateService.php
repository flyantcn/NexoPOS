<?php

namespace Modules\NsMultiStore\Services;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\NsMultiStore\Models\Store;

/**
 * 分类模板：预置的便利店/商超/面包店分类树，按当前店铺上下文一键导入。
 *
 * 复用 ProductImportService::resolveCategoryForTemplate 的查重与归属语义：
 * 已存在（按 name + parent_id）则跳过，不存在则创建并归属当前店（超管为公共）。
 */
class CategoryTemplateService
{
    private const TEMPLATE_IDS = [ 'convenience-store', 'supermarket', 'bakery' ];

    public function __construct(
        protected ProductImportService $importService
    ) {
        // ...
    }

    /**
     * 列出全部模板摘要（含分类树，供前端展示/预览）。
     *
     * @return array<int, array{ id: string, name: string, description: string, categoryCount: int, categories: array }>
     */
    public function getAllTemplates(): array
    {
        $templates = [];

        foreach ( self::TEMPLATE_IDS as $id ) {
            $template = $this->readTemplate( $id );

            if ( $template === null ) {
                continue;
            }

            $categoryCount = 0;

            foreach ( $template[ 'categories' ] as $category ) {
                $categoryCount++;
                $categoryCount += count( $category[ 'children' ] ?? [] );
            }

            $templates[] = [
                'id' => $template[ 'id' ],
                'name' => $template[ 'name' ],
                'description' => $template[ 'description' ],
                'categoryCount' => $categoryCount,
                'categories' => $template[ 'categories' ],
            ];
        }

        return $templates;
    }

    /**
     * 应用模板：事务内逐条「先查后建」，重复导入只跳过、不重建。
     *
     * @return array{ templateId: string, createdCategories: array, skippedCategories: array, createdCount: int, skippedCount: int }
     */
    public function applyTemplate( string $templateId, int $authorId ): array
    {
        $template = $this->readTemplate( $templateId );

        if ( $template === null ) {
            throw ValidationException::withMessages( [
                'templateId' => [ __( 'The selected category template does not exist.' ) ],
            ] );
        }

        [ $scope, $storeId ] = $this->resolveScope();

        $created = [];
        $skipped = [];

        DB::transaction( function () use ( $template, $scope, $storeId, $authorId, &$created, &$skipped ): void {
            foreach ( $template[ 'categories' ] as $category ) {
                $parentName = (string) $category[ 'name' ];
                $parentResult = $this->importService->resolveCategoryForTemplate(
                    $parentName,
                    null,
                    $scope,
                    $storeId,
                    $authorId
                );

                $this->collectResult( $parentName, $parentResult, $created, $skipped );
                $parentId = (int) $parentResult[ 'category' ]->id;

                foreach ( $category[ 'children' ] ?? [] as $childName ) {
                    $childName = (string) $childName;
                    $childResult = $this->importService->resolveCategoryForTemplate(
                        $childName,
                        $parentId,
                        $scope,
                        $storeId,
                        $authorId
                    );

                    $this->collectResult( $childName, $childResult, $created, $skipped );
                }
            }
        } );

        return [
            'templateId' => $template[ 'id' ],
            'createdCategories' => $created,
            'skippedCategories' => $skipped,
            'createdCount' => count( $created ),
            'skippedCount' => count( $skipped ),
        ];
    }

    /**
     * @return array{ 0: string, 1: ?int }
     */
    private function resolveScope(): array
    {
        $storeService = app( StoreService::class );
        $user = Auth::user();

        if ( $user instanceof User && $storeService->hasAccessToAllStores( $user ) ) {
            return [ 'platform', null ];
        }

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

    private function collectResult( string $name, array $result, array &$created, array &$skipped ): void
    {
        $entry = [
            'name' => $name,
            'id' => (int) $result[ 'category' ]->id,
        ];

        if ( $result[ 'created' ] ) {
            $created[] = $entry;
        } else {
            $skipped[] = $entry;
        }
    }

    private function readTemplate( string $id ): ?array
    {
        if ( ! in_array( $id, self::TEMPLATE_IDS, true ) ) {
            return null;
        }

        $path = dirname( __DIR__ ) . '/Data/CategoryTemplates/' . $id . '.json';

        if ( ! is_readable( $path ) ) {
            return null;
        }

        $template = json_decode( (string) file_get_contents( $path ), true );

        if ( ! is_array( $template ) || ( $template[ 'id' ] ?? null ) !== $id ) {
            return null;
        }

        return $template;
    }
}
