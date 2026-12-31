<?php

namespace Modules\NsMultiStore\Services;

use App\Events\ProductCategoryAfterCreatedEvent;
use App\Models\Product;
use App\Models\ProductCategory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Keyword-based category suggestion for store-scoped automatic reclassification.
 *
 * Combines a built-in supermarket seed dictionary (A/B) with terms learned
 * from existing categorized product names (A) and store-level editable
 * keyword overrides (C). No external LLM or tokenizer is required.
 */
class CategorySuggestionService
{
    const SCOPE_STANDARD = 'standard';

    const SCOPE_LEGACY = 'legacy';

    const CONFIDENCE_HIGH = 'high';

    const CONFIDENCE_MEDIUM = 'medium';

    const CONFIDENCE_LOW = 'low';

    /**
     * Canonical root ids of the dev platform standard tree. Runtime resolution
     * maps these canonical ids to the actual ids of the current store's database
     * by root/child path, so stores using a different id sequence (e.g. 1-53)
     * get the same suggestion dictionary without duplicating the standard tree.
     */
    const STANDARD_ROOT_IDS = [ 268, 275, 281, 286, 292, 298, 304, 310, 315 ];

    /**
     * Canonical standard tree schema: canonical id => [ name, canonical parent id ].
     * This is the path template used to resolve the same tree in another database.
     */
    const STANDARD_TREE = [
        268 => [ '饮料', 0 ],
        269 => [ '碳酸饮料', 268 ],
        270 => [ '果汁', 268 ],
        271 => [ '茶饮', 268 ],
        272 => [ '水', 268 ],
        273 => [ '功能饮料', 268 ],
        274 => [ '咖啡', 268 ],
        275 => [ '零食', 0 ],
        276 => [ '膨化食品', 275 ],
        277 => [ '饼干', 275 ],
        278 => [ '糖果', 275 ],
        279 => [ '坚果炒货', 275 ],
        280 => [ '肉干肉脯', 275 ],
        281 => [ '日用', 0 ],
        282 => [ '洗护用品', 281 ],
        283 => [ '纸品', 281 ],
        284 => [ '清洁用品', 281 ],
        285 => [ '个人护理', 281 ],
        286 => [ '烟酒', 0 ],
        287 => [ '香烟', 286 ],
        288 => [ '白酒', 286 ],
        289 => [ '啤酒', 286 ],
        290 => [ '葡萄酒', 286 ],
        291 => [ '其他酒类', 286 ],
        292 => [ '熟食', 0 ],
        293 => [ '卤味', 292 ],
        294 => [ '面包点心', 292 ],
        295 => [ '即食餐', 292 ],
        296 => [ '烤肠', 292 ],
        297 => [ '关东煮', 292 ],
        298 => [ '速食', 0 ],
        299 => [ '方便面', 298 ],
        300 => [ '自热食品', 298 ],
        301 => [ '速冻水饺', 298 ],
        302 => [ '罐头', 298 ],
        303 => [ '微波食品', 298 ],
        304 => [ '乳制品', 0 ],
        305 => [ '纯牛奶', 304 ],
        306 => [ '酸奶', 304 ],
        307 => [ '奶酪', 304 ],
        308 => [ '乳饮料', 304 ],
        309 => [ '黄油', 304 ],
        310 => [ '文具', 0 ],
        311 => [ '笔类', 310 ],
        312 => [ '本册', 310 ],
        313 => [ '纸张', 310 ],
        314 => [ '办公用品', 310 ],
        315 => [ '计生用品', 0 ],
        316 => [ '避孕套', 315 ],
        317 => [ '润滑液', 315 ],
        318 => [ '验孕用品', 315 ],
    ];

    /**
     * Store-private level-2 categories filling the gaps of the platform standard tree.
     * Parent ids are canonical standard tree ids resolved at runtime by path.
     */
    const GAP_DEFINITIONS = [
        'toys' => [
            'name' => '玩具/卡牌',
            'parent_id' => 310,
            'keywords' => [ '玩具', '卡牌', '拼装', '积木', '公仔', '玩偶', '娃娃', '手办', '盲盒', '陀螺', '扑克牌', '桌游', '棋牌', '贴纸', '指甲贴', '水晶泥', '摇摇乐', '装备箱', '三角洲行动', '第5人格', '涂山九尾狐', '国旗豆豆本', '收藏册', '卡游', '奥特英雄', '蛋仔派对', '磁力安静书', '安静书', '起泡胶', '泡泡水', '泡泡豆豆本', '豆豆本', '贴画', '卷卷贴', '拼豆', '双人游戏本', '哪吒卡' ],
        ],
        'frozen' => [
            'name' => '冷冻饮品',
            'parent_id' => 304,
            'keywords' => [ '冰淇淋', '雪糕', '冰棒', '甜筒', '脆筒', '可爱多', '和路雪', '东北大板', '奶砖', '冰棍', '雪批', '棒冰', '冰激凌' ],
        ],
        'grain' => [
            'name' => '粮油调味',
            'parent_id' => 298,
            'keywords' => [ '大米', '面粉', '食用油', '花生油', '菜籽油', '调和油', '玉米油', '挂面', '酱油', '食醋', '食盐', '味精', '鸡精', '蚝油', '料酒', '香油', '芝麻油', '沙拉酱', '番茄酱', '辣椒酱', '豆瓣酱', '果酱', '调味料', '五香粉', '胡椒粉', '淀粉', '白糖', '冰糖', '红糖', '蜂蜜', '杂粮', '小米', '绿豆', '红豆' ],
        ],
        'misc' => [
            'name' => '日用杂项',
            'parent_id' => 281,
            'keywords' => [ '电池', '南孚', '打火机', '锁', '手链', '项链', '手镯', '脚链', '指南针', '工具', '刀具', '剪刀', '胶水', '胶带', '暖宝', '暖贴', '口罩', '创可贴', '温度计', '玩具枪', '灯', '手电', '雨伞', '衣架', '垃圾袋' ],
        ],
        'betel' => [
            'name' => '槟榔',
            'parent_id' => 286,
            'keywords' => [ '槟榔', '口味王', '和成天下', '宾之郎', '张新发', '榔皇尚', '伍子醉', '湘潭铺子' ],
        ],
    ];

    /**
     * Non-semantic legacy categories that must never be suggested as targets.
     */
    const NOISE_PATTERNS = [
        '/^默认分类$/u',
        '/^无$/u',
        '/^常用商品$/u',
        '/^不显示$/u',
        '/^历史活动$/u',
        '/测试/u',
        '/停产/u',
        '/^扩展/u',
        '/^新分类/u',
        '/^\d+\s*-\s*\d+\s*元$/u',
    ];

    /**
     * Brand and specification tokens that should not become learned keywords.
     */
    const TERM_STOPLIST = [
        '三只松鼠', '康师傅', '统一', '娃哈哈', '纳宝帝', '和路雪', '美汁源', '农夫山泉',
        '滨崎', '嘉士利', '奥利奥', '百草味', '三养', '唇动', '悠哈', '阿尔卑斯', '达利园',
        '盼盼', '好丽友', '心相印', '南孚', '六神', '王老吉', '可口可乐', '百事', '雀巢',
        '伊利', '蒙牛', '和成天下', '胖东来', '三色鸽', '卫龙', '劲仔', '徐福记', '好想你',
        '袋装', '单袋', '整包', '盒装', '瓶装', '罐装', '连包', '散装', '进口', '风味', '口味',
        '原味', '香辣', '麻辣', '酸甜', '草莓', '芒果', '葡萄', '橙味', '苹果', '柠檬', '水蜜桃',
        '蓝莓', '菠萝', '西瓜', '桃子', '樱桃', '椰子', '蜜桃', '桂花', '玫瑰', '黑加仑',
        '无糖', '加钙', '高钙', '低脂', '脱脂', '有机', '经典', '新版', '升级', '特价', '促销',
        '百草', '邬辣妈', '贤哥', '金磨坊', '元气森林', '乐事', '来伊份',
        '良品铺子', '米多奇', '盐津铺子', '亲亲', '旺旺', '佳龙', '金鸽',
    ];

    /**
     * Broad words that must never outrank a specific category/product keyword.
     */
    const GENERIC_KEYWORDS = [
        '零食', '饮料', '饮品', '日用', '即食', '小吃', '熟食', '速食', '酒类', '奶制',
        '果味', '风味', '口味', '原味', '香辣', '麻辣', '五香', '袋装', '散装', '礼盒',
        '套餐', '调味料', '清真', '进口', '特价', '促销', '经典', '升级',
    ];

    /**
     * Fragmentary substrings produced by naive n-gram learning.
     */
    const FRAGMENT_PATTERNS = [
        '/[的了]$/u',
        '/(?:了味|子水|的猫|猫香|皮糖|自然|纯牛|鸽多|鸽小|式小|庆小|莓味|萄味|烤味|多味|叶罗|萝丽)/u',
        '/^\d+(?:\.\d+)?(?:g|kg|ml|l|克|毫升|升|袋|包|盒|瓶|罐|枚|个|支|只|片|条|块|元|寸)/iu',
    ];

    /**
     * Semantic mapping from legacy 1-125 categories to the platform standard tree,
     * used to transfer learned terms into the standard target set.
     */
    const LEGACY_TO_STANDARD = [
        2 => null, 3 => 275, 4 => null, 5 => 277, 6 => 277, 7 => 277, 8 => 277, 9 => 277, 10 => 277,
        20 => null, 21 => 294, 22 => 301, 23 => null, 24 => null, 25 => 305, 26 => null, 27 => 278,
        28 => null, 29 => 294, 30 => 294, 31 => null, 32 => null, 33 => null, 34 => null, 35 => null,
        36 => 294, 37 => 294, 38 => null, 39 => 307, 40 => 304, 41 => null, 42 => 280, 43 => null,
        44 => null, 45 => 299, 46 => null, 47 => 271, 48 => 273, 49 => 296, 50 => 272, 51 => 298,
        52 => 308, 53 => 298, 54 => 278, 55 => 268, 56 => 304, 57 => null, 58 => 277, 59 => 283,
        60 => 310, 61 => 277, 62 => 278, 63 => 277, 64 => 277, 65 => 278, 66 => 270, 67 => 279,
        68 => 289, 69 => 310, 70 => 295, 71 => 310, 72 => 279, 73 => 280, 74 => 278, 75 => 269,
        76 => 276, 77 => 299, 78 => 276, 79 => 301, 80 => 276, 81 => 307, 82 => 307, 83 => 302,
        84 => 308, 85 => 275, 86 => 272, 87 => 310, 88 => 277, 89 => 278, 90 => 302, 91 => 274,
        92 => 305, 93 => 296, 94 => 278, 95 => 310, 96 => 310, 97 => 280, 98 => 286, 99 => 302,
        100 => 301, 101 => 280, 102 => 310, 103 => 310, 104 => 298, 105 => 313, 106 => 306,
        107 => 279, 108 => 279, 109 => 276, 110 => 310, 111 => 300, 112 => 303, 113 => 283,
        114 => 277, 115 => 293, 116 => 276, 117 => 302, 118 => 302, 119 => 275, 120 => 277,
        121 => 278, 122 => 303, 123 => 308, 124 => 295, 125 => 283,
    ];

    /**
     * Return whether a category name is a non-semantic noise bucket.
     */
    public function isNoiseCategory( string $name ): bool
    {
        foreach ( self::NOISE_PATTERNS as $pattern ) {
            if ( preg_match( $pattern, $name ) === 1 ) {
                return true;
            }
        }

        return false;
    }

    protected array $standardResolutionCache = [];

    protected array $standardWarningCache = [];

    protected function resolutionCacheKey(): string
    {
        return (string) ( app()->bound( 'current_store_id' ) ? app( 'current_store_id' ) : 0 );
    }

    /**
     * Optional store/global override of the resolved standard root ids.
     * Invalid values are ignored with a warning so resolution degrades safely.
     *
     * @return int[]|null
     */
    protected function configuredStandardRoots(): ?array
    {
        $configured = app( StoreOptionService::class )->get( StoreOptionService::KEY_AUTO_CATEGORY_STANDARD_ROOTS );

        if ( $configured === null || $configured === '' ) {
            return null;
        }

        if ( is_string( $configured ) ) {
            $decoded = json_decode( $configured, true );
            $configured = is_array( $decoded ) ? $decoded : null;
        }

        if ( ! is_array( $configured ) || $configured === [] ) {
            $this->warnUnresolvedStandard( 0, 'option:' . StoreOptionService::KEY_AUTO_CATEGORY_STANDARD_ROOTS, 'invalid format' );

            return null;
        }

        $ids = array_values( array_unique( array_filter( array_map( 'intval', $configured ) ) ) );
        $rows = ProductCategory::withoutGlobalScopes()
            ->whereIn( 'id', $ids )
            ->get( [ 'id', 'name', 'parent_id', 'store_id', 'displays_on_pos' ] )
            ->keyBy( 'id' );

        $valid = [];

        foreach ( $ids as $id ) {
            $row = $rows->get( $id );

            if ( ! $row
                || $row->store_id !== null
                || (int) $row->displays_on_pos !== 1
                || (int) ( $row->parent_id ?? 0 ) !== 0
                || $this->isNoiseCategory( (string) $row->name ) ) {
                $this->warnUnresolvedStandard( $id, (string) ( $row->name ?? '' ), 'invalid configured root' );

                continue;
            }

            $valid[] = $id;
        }

        return $valid === [] ? null : $valid;
    }

    protected function warnUnresolvedStandard( int $canonicalId, string $name, string $reason ): void
    {
        $key = $canonicalId . ':' . $name . ':' . $reason;

        if ( isset( $this->standardWarningCache[ $key ] ) ) {
            return;
        }

        $this->standardWarningCache[ $key ] = true;

        Log::warning( 'category_suggestion_standard_resolution_failed', [
            'canonical_id' => $canonicalId,
            'name' => $name,
            'reason' => $reason,
            'store_id' => app()->bound( 'current_store_id' ) ? app( 'current_store_id' ) : null,
        ] );
    }

    /**
     * Map a standard category name to its canonical id (all names are unique
     * in the canonical tree). Used as fallback when legacy numeric ids differ.
     */
    protected function canonicalIdByName( string $name ): ?int
    {
        static $byName = null;

        if ( $byName === null ) {
            $byName = [];

            foreach ( self::STANDARD_TREE as $canonicalId => [ $categoryName ] ) {
                $byName[ $categoryName ] = $canonicalId;
            }
        }

        return $byName[ $name ] ?? null;
    }

    /**
     * Resolve the canonical standard tree onto the current database's platform
     * category ids by root/child path. Results are cached per request.
     *
     * @return array<int, int> canonical id => actual id
     */
    public function standardIdMap(): array
    {
        $cacheKey = $this->resolutionCacheKey();

        if ( isset( $this->standardResolutionCache[ $cacheKey ] ) ) {
            return $this->standardResolutionCache[ $cacheKey ];
        }

        $rows = ProductCategory::withoutGlobalScopes()
            ->whereNull( 'store_id' )
            ->where( 'displays_on_pos', 1 )
            ->orderBy( 'id' )
            ->get( [ 'id', 'name', 'parent_id' ] );

        $byId = [];
        $byParentName = [];

        foreach ( $rows as $row ) {
            $id = (int) $row->id;
            $parentId = (int) ( $row->parent_id ?? 0 );
            $name = (string) $row->name;

            $byId[ $id ] = [ 'id' => $id, 'name' => $name, 'parent_id' => $parentId ];
            $byParentName[ $parentId ][ $name ][] = $id;
        }

        $map = [];

        foreach ( self::STANDARD_TREE as $canonicalId => [ $name, $canonicalParent ] ) {
            $parentActualId = $canonicalParent === 0
                ? 0
                : ( $map[ $canonicalParent ] ?? null );

            if ( $canonicalParent !== 0 && $parentActualId === null ) {
                $this->warnUnresolvedStandard( $canonicalId, $name, 'parent missing' );

                continue;
            }

            // Exact canonical id match preserves dev's 268-318 behaviour byte-for-byte.
            if ( isset( $byId[ $canonicalId ] )
                && $byId[ $canonicalId ][ 'name' ] === $name
                && $byId[ $canonicalId ][ 'parent_id' ] === $parentActualId ) {
                $map[ $canonicalId ] = $canonicalId;

                continue;
            }

            $candidates = array_values( array_filter(
                $byParentName[ $parentActualId ][ $name ] ?? [],
                fn( int $id ): bool => ! $this->isNoiseCategory( $byId[ $id ][ 'name' ] )
            ) );

            if ( $candidates === [] ) {
                $this->warnUnresolvedStandard( $canonicalId, $name, 'path not found' );

                continue;
            }

            sort( $candidates );

            if ( count( $candidates ) > 1 ) {
                $this->warnUnresolvedStandard( $canonicalId, $name, 'ambiguous path, lowest id chosen' );
            }

            $map[ $canonicalId ] = $candidates[ 0 ];
        }

        return $this->standardResolutionCache[ $cacheKey ] = $map;
    }

    /**
     * Resolve one canonical standard tree id to the current database's actual id.
     */
    public function resolveStandardId( int $canonicalId ): ?int
    {
        return $this->standardIdMap()[ $canonicalId ] ?? null;
    }

    /**
     * Return the actual root ids of the standard tree in the current database.
     * An explicit store/global option may override the auto-resolved roots.
     *
     * @return int[]
     */
    public function standardRootIds(): array
    {
        $cacheKey = $this->resolutionCacheKey();

        if ( isset( $this->standardResolutionCache[ 'roots:' . $cacheKey ] ) ) {
            return $this->standardResolutionCache[ 'roots:' . $cacheKey ];
        }

        $configured = $this->configuredStandardRoots();

        if ( $configured !== null ) {
            return $this->standardResolutionCache[ 'roots:' . $cacheKey ] = $configured;
        }

        $map = $this->standardIdMap();
        $roots = [];

        foreach ( self::STANDARD_ROOT_IDS as $canonicalId ) {
            if ( isset( $map[ $canonicalId ] ) ) {
                $roots[] = $map[ $canonicalId ];
            }
        }

        return $this->standardResolutionCache[ 'roots:' . $cacheKey ] = array_values( array_unique( $roots ) );
    }

    /**
     * Return the store-private gap category definitions with resolved parent ids.
     */
    public function gapDefinitions(): array
    {
        return array_map( fn( array $definition ) => [
            'name' => $definition[ 'name' ],
            'parent_id' => (int) ( $this->resolveStandardId( (int) $definition[ 'parent_id' ] ) ?? 0 ),
            'keywords' => $definition[ 'keywords' ],
        ], self::GAP_DEFINITIONS );
    }

    /**
     * Create missing store-private level-2 gap categories for the current store.
     * Platform standard roots (store_id = NULL) are never modified.
     *
     * @return array{created: array<int, array>, categories: array<string, int>}
     */
    public function ensureGapCategories( int $storeId, ?int $authorId ): array
    {
        $created = [];
        $categories = [];

        foreach ( self::GAP_DEFINITIONS as $key => $definition ) {
            $parentId = $this->resolveStandardId( (int) $definition[ 'parent_id' ] );

            if ( $parentId === null ) {
                $this->warnUnresolvedStandard( (int) $definition[ 'parent_id' ], $definition[ 'name' ], 'gap parent missing' );

                continue;
            }

            $existing = ProductCategory::where( 'store_id', $storeId )
                ->where( 'parent_id', $parentId )
                ->where( 'name', $definition[ 'name' ] )
                ->first();

            if ( ! $existing instanceof ProductCategory ) {
                $existing = ProductCategory::create( [
                    'name' => $definition[ 'name' ],
                    'parent_id' => $parentId,
                    'store_id' => $storeId,
                    'displays_on_pos' => 1,
                    'total_items' => 0,
                    'author_id' => $authorId,
                    'description' => '',
                ] );

                ProductCategoryAfterCreatedEvent::dispatch( $existing );
                $created[] = [
                    'id' => (int) $existing->id,
                    'name' => $existing->name,
                    'parent_id' => (int) $existing->parent_id,
                ];
            }

            $categories[ $key ] = (int) $existing->id;
        }

        return [
            'created' => $created,
            'categories' => $categories,
        ];
    }

    /**
     * Resolve the allowed suggestion target categories for the requested scope.
     *
     * @return array<int, array{id:int, name:string, parent_id:int, level:int, store_id:?int}>
     */
    public function availableTargets( string $scope, int $storeId ): array
    {
        if ( $scope === self::SCOPE_LEGACY ) {
            $rows = ProductCategory::whereBetween( 'id', [ 1, 125 ] )
                ->orderBy( 'id' )
                ->get();
        } else {
            // Resolved platform standard tree (roots + their children) + store-private children of those roots.
            $rootIds = $this->standardRootIds();

            $rows = ProductCategory::where( function ( $query ) use ( $rootIds ): void {
                $query->whereNull( 'store_id' )
                    ->where( function ( $nested ) use ( $rootIds ): void {
                        $nested->whereIn( 'id', $rootIds )
                            ->orWhereIn( 'parent_id', $rootIds );
                    } );
            } )->orWhere( function ( $query ) use ( $storeId, $rootIds ): void {
                $query->where( 'store_id', $storeId )
                    ->whereIn( 'parent_id', $rootIds );
            } )->orderBy( 'id' )->get();
        }

        $targets = [];

        foreach ( $rows as $row ) {
            if ( $this->isNoiseCategory( (string) $row->name ) ) {
                continue;
            }

            $parentId = (int) ( $row->parent_id ?? 0 );
            $targets[ (int) $row->id ] = [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
                'parent_id' => $parentId,
                'level' => $parentId > 0 ? 2 : 1,
                'store_id' => $row->store_id === null ? null : (int) $row->store_id,
            ];
        }

        return $targets;
    }

    /**
     * Build the ordered suggestion dictionary: seed + learned + editable overrides.
     *
     * @return array<int, array{cat:int, kw:string, score:int, confidence:string, source:string}>
     */
    public function buildDictionary( array $rule, int $storeId ): array
    {
        $scope = ( $rule[ 'target_scope' ] ?? self::SCOPE_STANDARD ) === self::SCOPE_LEGACY
            ? self::SCOPE_LEGACY
            : self::SCOPE_STANDARD;

        $targets = $this->availableTargets( $scope, $storeId );
        $termsByCategory = $this->seedKeywords( $targets, $storeId );
        $sources = [];

        foreach ( $termsByCategory as $categoryId => $keywords ) {
            foreach ( $keywords as $keyword ) {
                $sources[ $categoryId ][ trim( (string) $keyword ) ] = 'seed';
            }
        }

        foreach ( $this->learnedKeywords( $scope, $targets ) as $categoryId => $terms ) {
            if ( ! isset( $targets[ $categoryId ] ) ) {
                continue;
            }

            foreach ( $terms as $keyword ) {
                $keyword = trim( (string) $keyword );

                if ( $keyword === '' ) {
                    continue;
                }

                if ( ! isset( $sources[ $categoryId ][ $keyword ] ) ) {
                    $sources[ $categoryId ][ $keyword ] = 'learned';
                    $termsByCategory[ $categoryId ][] = $keyword;
                }
            }
        }

        $overrides = $rule[ 'keyword_overrides' ] ?? [];

        if ( is_array( $overrides ) ) {
            foreach ( $overrides as $categoryId => $keywords ) {
                $categoryId = (int) $categoryId;

                if ( ! isset( $targets[ $categoryId ] ) || ! is_array( $keywords ) ) {
                    continue;
                }

                $clean = array_values( array_unique( array_filter(
                    array_map( fn( $keyword ) => trim( (string) $keyword ), $keywords ),
                    fn( $keyword ) => $keyword !== ''
                ) ) );

                // An explicit override replaces the entire keyword list for that category.
                $termsByCategory[ $categoryId ] = $clean;
                $sources[ $categoryId ] = [];

                foreach ( $clean as $keyword ) {
                    $sources[ $categoryId ][ $keyword ] = 'override';
                }
            }
        }

        $flat = [];

        foreach ( $termsByCategory as $categoryId => $keywords ) {
            if ( ! isset( $targets[ $categoryId ] ) ) {
                continue;
            }

            $level = $targets[ $categoryId ][ 'level' ];

            foreach ( $keywords as $keyword ) {
                $keyword = trim( (string) $keyword );

                if ( $keyword === '' ) {
                    continue;
                }

                $source = $sources[ $categoryId ][ $keyword ] ?? 'seed';
                $length = mb_strlen( $keyword );
                $genericPenalty = $source !== 'override' && in_array( $keyword, self::GENERIC_KEYWORDS, true ) ? 3 : 0;
                $score = $length * 2 + ( $level === 2 ? 3 : 0 ) + ( $source === 'seed' ? 1 : 0 ) - $genericPenalty;
                $flat[] = [
                    'cat' => $categoryId,
                    'kw' => $keyword,
                    'score' => $score,
                    'confidence' => $this->confidenceForScore( $score ),
                    'source' => $source,
                ];
            }
        }

        usort( $flat, fn( array $a, array $b ) => (
            ( $b[ 'score' ] <=> $a[ 'score' ] )
            ?: ( mb_strlen( $b[ 'kw' ] ) <=> mb_strlen( $a[ 'kw' ] ) )
            ?: ( ( $a[ 'source' ] === 'learned' ? 1 : 0 ) <=> ( $b[ 'source' ] === 'learned' ? 1 : 0 ) )
            ?: strcmp( $a[ 'kw' ], $b[ 'kw' ] )
            ?: ( $a[ 'cat' ] <=> $b[ 'cat' ] )
        ) );

        return $flat;
    }

    /**
     * Return the effective keyword map indexed by category id (for UI view/edit).
     */
    public function dictionaryForDisplay( array $rule, int $storeId ): array
    {
        $dictionary = $this->buildDictionary( $rule, $storeId );
        $scope = ( $rule[ 'target_scope' ] ?? self::SCOPE_STANDARD ) === self::SCOPE_LEGACY
            ? self::SCOPE_LEGACY
            : self::SCOPE_STANDARD;
        $targets = $this->availableTargets( $scope, $storeId );
        $grouped = [];

        foreach ( $targets as $id => $target ) {
            $grouped[ $id ] = [
                'id' => $id,
                'name' => $target[ 'name' ],
                'level' => $target[ 'level' ],
                'parent_id' => $target[ 'parent_id' ],
                'keywords' => [],
            ];
        }

        foreach ( $dictionary as $entry ) {
            $grouped[ $entry[ 'cat' ] ][ 'keywords' ][] = $entry[ 'kw' ];
        }

        return array_values( $grouped );
    }

    /**
     * Suggest a target category for a single product name.
     */
    public function suggestProduct( string $name, array $dictionary, array $targets ): array
    {
        foreach ( $dictionary as $entry ) {
            if ( mb_strpos( $name, $entry[ 'kw' ] ) === false ) {
                continue;
            }

            $targetId = $entry[ 'cat' ];

            return [
                'suggested_category_id' => $targetId,
                'suggested_category_name' => $targets[ $targetId ][ 'name' ] ?? null,
                'matched_keyword' => $entry[ 'kw' ],
                'confidence' => $entry[ 'confidence' ],
                'score' => $entry[ 'score' ],
                'unmatched' => false,
            ];
        }

        return [
            'suggested_category_id' => null,
            'suggested_category_name' => null,
            'matched_keyword' => null,
            'confidence' => null,
            'score' => 0,
            'unmatched' => true,
        ];
    }

    /**
     * Build suggestion rows for a collection of products with snapshot overrides applied.
     *
     * @param  Collection<int, Product> $products
     * @return array<int, array>
     */
    public function suggestCollection( Collection $products, array $rule, int $storeId, array $targets = [] ): array
    {
        if ( $targets === [] ) {
            $targets = $this->availableTargets(
                ( $rule[ 'target_scope' ] ?? self::SCOPE_STANDARD ) === self::SCOPE_LEGACY
                    ? self::SCOPE_LEGACY
                    : self::SCOPE_STANDARD,
                $storeId
            );
        }

        $dictionary = $this->buildDictionary( $rule, $storeId );
        $snapshot = $rule[ 'suggestion_snapshot' ] ?? [];

        return $products->map( function ( Product $product ) use ( $dictionary, $targets, $snapshot ): array {
            $row = [
                'id' => (int) $product->id,
                'name' => (string) $product->name,
                'barcode' => (string) $product->barcode,
                'category_id' => (int) $product->category_id,
                'category_name' => $product->category?->name ?? __( 'Unassigned' ),
                'store_id' => $product->store_id === null ? null : (int) $product->store_id,
            ];

            $productId = (int) $product->id;

            if ( array_key_exists( $productId, $snapshot ) ) {
                $overrideId = $snapshot[ $productId ] === null || $snapshot[ $productId ] === ''
                    ? null
                    : (int) $snapshot[ $productId ];

                if ( $overrideId !== null && isset( $targets[ $overrideId ] ) ) {
                    $row = array_merge( $row, [
                        'suggested_category_id' => $overrideId,
                        'suggested_category_name' => $targets[ $overrideId ][ 'name' ],
                        'matched_keyword' => __( 'Manual' ),
                        'confidence' => self::CONFIDENCE_HIGH,
                        'score' => 100,
                        'unmatched' => false,
                        'manual_override' => true,
                    ] );

                    return $row;
                }

                // Explicit null in the snapshot means "skip this product".
                $row = array_merge( $row, [
                    'suggested_category_id' => null,
                    'suggested_category_name' => null,
                    'matched_keyword' => null,
                    'confidence' => null,
                    'score' => 0,
                    'unmatched' => true,
                    'skipped' => true,
                ] );

                return $row;
            }

            return array_merge( $row, $this->suggestProduct( (string) $product->name, $dictionary, $targets ) );
        } )->all();
    }

    /**
     * Return summary statistics for suggestion rows.
     */
    public function summarize( array $rows ): array
    {
        $matched = 0;
        $unmatched = 0;
        $confidence = [ self::CONFIDENCE_HIGH => 0, self::CONFIDENCE_MEDIUM => 0, self::CONFIDENCE_LOW => 0 ];
        $byCategory = [];

        foreach ( $rows as $row ) {
            if ( ! empty( $row[ 'unmatched' ] ) ) {
                $unmatched++;

                continue;
            }

            $matched++;
            $level = $row[ 'confidence' ] ?? self::CONFIDENCE_LOW;

            if ( isset( $confidence[ $level ] ) ) {
                $confidence[ $level ]++;
            }

            $targetId = (int) $row[ 'suggested_category_id' ];
            $byCategory[ $targetId ] = ( $byCategory[ $targetId ] ?? 0 ) + 1;
        }

        $total = count( $rows );

        return [
            'total' => $total,
            'matched' => $matched,
            'unmatched' => $unmatched,
            'coverage' => $total > 0 ? round( $matched * 100 / $total, 2 ) : 0,
            'confidence' => $confidence,
            'by_category' => $byCategory,
        ];
    }

    protected function confidenceForScore( int $score ): string
    {
        if ( $score >= 9 ) {
            return self::CONFIDENCE_HIGH;
        }

        if ( $score >= 6 ) {
            return self::CONFIDENCE_MEDIUM;
        }

        return self::CONFIDENCE_LOW;
    }

    /**
     * Built-in supermarket seed keywords, keyed by standard category id.
     */
    protected function seedKeywords( array $targets, int $storeId ): array
    {
        $seed = [
            268 => [ '饮料', '饮品', '汽水', '营养快线', '果味水', '果粒橙', '冰红茶', '王老吉', '加多宝', '美汁源', '酷儿', '芬达', '茶π', '茶兀', '茶派', '椰子汁', '双柚汁', '东方树叶', '六个核桃', '红牛', '维他命' ],
            269 => [ '碳酸饮料', '可乐', '雪碧', '芬达', '汽水', '碳酸' ],
            270 => [ '果汁', '果粒橙', '橙汁', '桃汁', '葡萄汁', '苹果汁', '美汁源', '桃桃', '椰子汁', '双柚汁', '百香果', '酸梅汤', '金银花', '益生菌发酵果汁', '蜜桃多', '石榴汁', '枇杷汁' ],
            271 => [ '绿茶', '红茶', '凉茶', '茶饮', '茶π', '茶兀', '茶派', '乌龙茶', '茉莉花茶', '王老吉', '和其正', '茶饮料', '蜜桃乌龙', '东方树叶', '花茶', '茉莉蜜茶', '冰茶' ],
            272 => [ '纯净水', '矿泉水', '饮用水', '苏打水', '果味水', '康师傅水', '冰露', '天然水', '苏打气泡水', '气泡水', '熟水包装水' ],
            273 => [ '功能饮料', '红牛', '东鹏特饮', '乐虎', '维生素饮料', '能量饮料', '电解质', '体质能量', '维他命', '葡萄糖补水液', '维C水' ],
            274 => [ '咖啡', '拿铁', '美式', '雀巢', '摩卡', '速溶咖啡', '生椰拿铁', '经典黑咖' ],
            275 => [ '零食', '辣条', '豆干', '豆皮', '面筋', '魔芋', '果冻', '布丁', '小黄鱼', '鱼片', '藕条', '锅巴', '米饼', '小面筋', '调味面制食品', '火焰辣棒' ],
            276 => [ '薯片', '薯条', '锅巴', '膨化', '虾片', '虾条', '爆米花', '脆棒', '香辣丝', '虾脆', '米果', '土豆条', '脆笋', '苦荞片', '脆筒', '乐事', '猫耳朵', '海螺酥', '蜗牛酥', '薯愿', '好友趣', '呀！土豆', '布鲁脆', '脆口萝卜' ],
            277 => [ '威化饼干', '夹心饼干', '苏打饼干', '曲奇饼干', '巧克力饼干', '饼干', '威化', '曲奇', '蛋卷', '蛋酥卷', '沙琪玛', '夹心饼', '苏打饼', '酥性饼', '派类', '打糕', '桃酥', '心宠杯', '菠萝包', '甜甜圈', '千层', '提拉米苏', '麻花', '牛舌饼', '椰子圈', '老婆饼', '好丽友派', '巧克力派', '奶油蛋糕', '蛋黄派', '瑞士卷', '泡芙', '奥利奥', '蘑古力', '杏仁酥' ],
            278 => [ '软糖', '硬糖', '糖果', '巧克力', '薄荷糖', '棉花糖', '奶糖', '果卷糖', '棒棒糖', '润喉糖', '脆皮糖', '橡皮糖', '果冻', '布丁', '口香糖', '香口胶', '蒟蒻', '碗仔糖', '针筒糖', '凝胶糖果', '口含糖', '跳跳糖', '口红糖', '阿尔卑斯', '悠哈', '大白兔', '真知棒', '粘牙糖', '麦丽素', '含片', '星星条', '泡泡糖', '彩虹糖', '瑞士糖', '石头糖', '拉丝糖', '跳跳奶棒糖', '彩绳糖', '芝麻酥糖', '奶棒糖', '椰椰冻' ],
            279 => [ '腰果', '巴旦木', '碧根果', '夏威夷果', '花生', '瓜子', '核桃', '开心果', '坚果', '榛子', '炒货', '果干', '梅干', '西梅', '葡萄干', '杏干', '桃干', '杨梅干', '蜜饯', '果脯', '山楂', '猕猴桃干', '芒果干', '奶枣', '枣片', '果丹皮', '话梅', '紫薯', '爆浆小酸芒', '栗子', '板栗', '青豆', '蚕豆', '豌豆', '灰枣', '杏核', '陈皮梅' ],
            280 => [ '肉脯', '猪肉脯', '牛肉干', '肉干', '鸭脖', '凤爪', '鸡爪', '鱿鱼丝', '蟹柳', '小黄鱼', '鱼干', '辣条', '素肠', '蹄筋', '豆干', '豆制', '辣片', '小鱼', '鱼排', '田螺', '带鱼酥', '鸡杂', '辣子鸡', '炸鸡', '鸭锁骨', '腊肉', '鹅肝', '臭干子', '肉片', '鸡心', '卤肉', '肉肠', '烤鸭味', '素牛排', '素牛肚', '素牛筋', '素肉串', '素羊肉串', '烤脖', '鱿鱼卷', '鱿鱼脆', '鱿鱼仔', '鱿鱼', '板烧鱿鱼', '蟹味棒', '手撕蟹柳', '风干肉', '风干鸡肉', '手撕风干肉', '鱼尾', '鸭肉条', '小鸡腿', '鸭小腿', '鸡脚筋', '去骨筋', '丁香鱼', '凤尾鱼', '鱼皮', '牛肉条', '牛肉粒' ],
            281 => [ '日用', '纸品', '湿巾', '电池', '花露水', '洗洁精', '牙膏', '牙刷', '肥皂', '香皂', '洗发', '沐浴', '洗衣', '清洁', '护理', '南孚', '纸巾' ],
            282 => [ '洗发', '沐浴', '护发', '洗手液', '洗面奶', '花露水', '牙膏', '牙刷', '洗护', '润发', '沐浴露', '香波' ],
            283 => [ '抽纸', '卷纸', '面巾', '湿巾', '餐巾纸', '卫生纸', '纸巾', '厨房纸', '手帕纸', '软抽', '棉柔巾', '餐/面/湿巾' ],
            284 => [ '洗洁精', '洗衣液', '洗衣粉', '肥皂', '香皂', '清洁剂', '消毒液', '洁厕', '去污', '除垢', '驱蚊', '杀虫' ],
            285 => [ '花露水', '牙膏', '牙刷', '护手霜', '润唇膏', '剃须', '卫生巾', '棉签', '美甲', '护甲', '化妆', '唇膏', '洗面奶', '爽肤水', '面膜', '防晒', '假指甲' ],
            286 => [ '白酒', '啤酒', '葡萄酒', '香烟', '黄酒', '米酒', '利群', '酒类' ],
            287 => [ '香烟', '烟盒', '卷烟', '中华', '玉溪', '云烟', '利群', '芙蓉王', '黄鹤楼', '软蓝', '黄金叶', '贵烟', '红旗渠', '苏烟', '雲烟' ],
            288 => [ '白酒', '茅台', '五粮液', '劲酒', '二锅头', '泸州老窖', '剑南春', '汾酒', '洋河', '郎酒' ],
            289 => [ '啤酒', '精酿', '小麦啤', '扎啤', '生啤', '乌苏', '青岛啤酒', '雪花', '燕京', '百威', '哈啤', '嘉士伯', '12°P' ],
            290 => [ '葡萄酒', '红酒', '干红', '干白', '起泡酒', '香槟', '赤霞珠' ],
            291 => [ '黄酒', '米酒', '果酒', '鸡尾酒', '料酒', '大窑嘉宾', '六只天鹅酒', '金星陈皮', '预调酒', '露酒' ],
            292 => [ '熟食', '卤味', '烤肠', '火腿肠', '关东煮', '即食', '面包', '蛋糕', '点心' ],
            293 => [ '卤味', '卤鸡', '卤鸭', '卤蛋', '凤爪', '鸭脖', '鸭翅', '猪蹄', '酱肉', '泡椒凤爪', '辣子鸡', '卤肉', '鸡杂', '盐焗', '泡椒', '鸭掌', '猪头肉', '卤牛肉', '鹌鹑蛋', '虎皮鸡蛋' ],
            294 => [ '面包', '吐司', '蛋糕', '蛋挞', '菠萝包', '甜甜圈', '酥点', '点心', '包子', '月饼', '粽子', '蜜粽', '沙琪玛', '大板', '红丝绒', '慕斯', '泡芙', '蛋黄派', '牛角包', '可颂', '老婆饼', '桃酥', '酥饼', '奶黄包', '菠萝派', '草莓派' ],
            295 => [ '即食餐', '即食', '粽子', '方便粥', '自热', '关东煮', '熟食', '卤味', '小吃', '套餐', '便当', '饭团', '寿司', '沙拉', '凉拌' ],
            296 => [ '烤肠', '火腿肠', '脆骨肠', '玉米肠', '辣条肠', '香肠', '热狗肠', '素肠', '鸡肉肠', '脆笋肠', '地道肉肠', '肉肠', '鱼肠' ],
            297 => [ '关东煮', '串串', '丸子', '鱼丸', '贡丸', '撒尿牛丸', '蟹棒', '串烧' ],
            298 => [ '方便面', '速食', '米粉', '米线', '饺子', '馄饨', '罐头', '自热', '微波', '粥', '饭', '火鸡面', '意大利面', '螺蛳粉', '酸辣粉', '热干面', '方便粥', '方便饭' ],
            299 => [ '方便面', '牛肉面', '汤达人', '伊面', '干拌面', '拌面', '碗面', '袋面', '干脆面', '米粉', '米线', '小浣熊', '大汤王', '统一100', '康师傅', '火鸡面', '三养', '意大利面', '杯面', '桶面', '泡面', '豚骨', '拉面', '担担面', '炸酱面', '酸辣粉', '螺蛳粉', '热干面', '荞麦面', '鸡蛋面', '挂面', '大食袋', '白象', '杨掌柜', '板面', '粉面菜蛋', '汤好喝', '鸡汤面', '点心面' ],
            300 => [ '自热', '自煮', '微波', '方便粥', '方便饭', '自热锅', '自热火锅', '自热米饭', '懒人火锅' ],
            301 => [ '水饺', '饺子', '馄饨', '汤圆', '冻品', '速冻', '鸡排', '三鲜饺', '牛肉饺', '猪肉饺', '虾饺', '烧麦', '春卷', '馒头', '花卷', '手抓饼', '葱油饼', '蛋挞（单个' ],
            302 => [ '罐头', '酱菜', '腐乳', '榨菜', '泡菜', '水果罐头', '午餐肉', '八宝粥', '沙拉酱', '番茄酱', '果酱', '菠萝酱', '辣椒酱', '豆瓣酱', '酱油', '食醋', '食盐', '味精', '鸡精', '蚝油', '香油', '芝麻酱', '花生酱', '丘比', '泡椒', '腌菜', '萝卜干' ],
            303 => [ '微波', '方便粥', '方便饭', '微波食品', '即食粥', '即食饭' ],
            304 => [ '牛奶', '酸奶', '奶酪', '乳酪', '乳饮料', '黄油', '奶片', '奶制', '乳酸菌', '营养快线', 'AD钙奶', '冰淇淋', '雪糕', '奶条', '奶枣', '牛乳', '羊奶', '奶昔', '奶茶', '奶粉', '冲调', '燕麦片', '芝麻糊', '核桃粉', '豆奶粉', '烧仙草', '椰奶', '豆奶', '六个核桃' ],
            305 => [ '纯牛奶', '鲜牛奶', '纯奶', '高钙奶', '整箱牛奶', '单包牛奶', '牛奶', '特仑苏', '金典', '蒙牛', '伊利', '光明', '旺仔牛奶', '早餐奶', '舒化奶', '有机奶', '脱脂奶', '核桃奶', '红枣奶', '草莓奶' ],
            306 => [ '酸奶', '发酵奶', '风味发酵乳', '老酸奶', '乳酸菌', '酸奶条', '安慕希', '纯甄', '莫斯利安', '畅轻', '养乐多', '酸牛奶', '希腊酸奶', '炭烧酸奶', '常温酸奶', '低温酸奶' ],
            307 => [ '奶酪', '乳酪', '芝士', '奶酪棒', '干酪', '妙飞', '奶油奶酪', '再制干酪', '马苏里拉', '切达', '芝士片', '奶酪条' ],
            308 => [ '乳饮料', '含乳饮料', '乳酸菌饮料', 'AD钙奶', '营养快线', '奶茶', '奶粉', '冲调', '旺仔', '娃哈哈', '优酸乳', '果粒奶优', '酸酸乳', '奶茶粉', '果奶', '钙奶', '乳酸菌', '奶啤', '奶昔', '椰奶', '豆奶', '燕麦奶', '黑芝麻糊', '核桃粉', '麦片', '豆浆粉' ],
            309 => [ '黄油', '奶油', '乳脂', '淡奶油', '黄油块', '动物黄油', '植物黄油', '奶油球', '炼乳', '奶精', '植脂末' ],
            310 => [ '文具', '办公', '笔类', '本册', '纸张', '文件夹', '胶带', '贴纸', '扑克牌', '卡牌', '尺子', '橡皮', '彩笔', '蜡笔', '计算器', '订书机', '笔记本' ],
            311 => [ '中性笔', '圆珠笔', '钢笔', '铅笔', '马克笔', '水彩笔', '签字笔', '荧光笔', '毛笔', '粉笔', '彩铅', '自动铅笔', '笔芯', '墨囊', '墨水', '记号笔', '白板笔' ],
            312 => [ '本册', '笔记本', '作业本', '练习本', '日记本', '文件夹', '作文本', '英语本', '田字格', '便签本', '手账本', '记事本' ],
            313 => [ '纸张', '复印纸', '打印纸', 'A4', '宣纸', '素描纸', '水彩纸', '卡纸', '彩纸', '折纸', '照片纸', '便签纸', '稿纸', '白纸', '包装纸', '纸袋', '纸盒' ],
            314 => [ '办公', '胶带', '订书机', '夹子', '文具盒', '尺子', '橡皮', '计算器', '文件夹', '档案盒', '笔筒', '胶水', '固体胶', '双面胶', '透明胶', '修正带', '美工刀', '剪刀', '白板', '标签贴' ],
            315 => [ '避孕套', '润滑液', '验孕', '计生', '安全套', '情趣', '成人用品', '杜蕾斯', '冈本', '杰士邦', '口罩', '创可贴', '棉签', '医用' ],
            316 => [ '避孕套', '安全套', '计生套', '杜蕾斯', '冈本', '杰士邦', '超薄套', '螺纹套' ],
            317 => [ '润滑液', '润滑剂', '人体润滑', '水溶性润滑', '硅基润滑', '按摩油' ],
            318 => [ '验孕', '早孕试纸', '验孕棒', '验孕纸', '排卵试纸', '避孕药', '测孕' ],
        ];

        // Legacy scope: reuse semantic keywords from the closest standard targets.
        if ( ( $rule[ 'target_scope' ] ?? self::SCOPE_STANDARD ) === self::SCOPE_LEGACY ) {
            $legacyNames = ProductCategory::whereBetween( 'id', [ 1, 125 ] )->pluck( 'name', 'id' );
            $legacySeed = [];

            foreach ( $targets as $id => $target ) {
                $terms = [ $target[ 'name' ] ];

                if ( isset( $seed[ $id ] ) ) {
                    $terms = array_merge( $terms, $seed[ $id ] );
                }

                if ( $id === 40 ) {
                    $terms = array_merge( $terms, self::GAP_DEFINITIONS[ 'frozen' ][ 'keywords' ] );
                } elseif ( $id === 4 ) {
                    $terms = array_merge( $terms, self::GAP_DEFINITIONS[ 'toys' ][ 'keywords' ] );
                } elseif ( $id === 83 ) {
                    $terms = array_merge( $terms, self::GAP_DEFINITIONS[ 'grain' ][ 'keywords' ] );
                }

                $legacySeed[ $id ] = array_values( array_unique( $terms ) );
            }

            // Direct legacy category name matches first.
            foreach ( $legacyNames as $id => $name ) {
                if ( ! isset( $targets[ (int) $id ] ) || $this->isNoiseCategory( (string) $name ) ) {
                    continue;
                }

                $parts = array_filter( preg_split( '/[\/、\s]+/u', (string) $name ) );
                $legacySeed[ (int) $id ] = array_values( array_unique(
                    array_merge( $legacySeed[ (int) $id ] ?? [], [ (string) $name ], $parts )
                ) );
            }

            return $legacySeed;
        }

        // The built-in seed dictionary stays keyed by canonical dev ids; map it
        // onto the actual target ids of the current database at read time.
        $canonicalByActual = array_flip( $this->standardIdMap() );
        $result = [];

        foreach ( $targets as $id => $target ) {
            $canonicalId = $canonicalByActual[ (int) $id ] ?? null;
            $keywords = $canonicalId !== null ? ( $seed[ $canonicalId ] ?? [] ) : [];

            // Map store-private gap categories to their seed keywords by path.
            if ( $keywords === [] && $target[ 'store_id' ] !== null ) {
                foreach ( self::GAP_DEFINITIONS as $definition ) {
                    $parentId = $this->resolveStandardId( (int) $definition[ 'parent_id' ] );

                    if ( $definition[ 'name' ] === $target[ 'name' ] && $parentId === $target[ 'parent_id' ] ) {
                        $keywords = $definition[ 'keywords' ];
                        break;
                    }
                }
            }

            $result[ $id ] = $keywords;
        }

        return $result;
    }

    /**
     * Learn high-frequency 2-4 char terms from existing categorized product names.
     *
     * @return array<int, string[]>
     */
    protected array $learnedCache = [];

    protected function learnedKeywords( string $scope, array $targets ): array
    {
        $cacheKey = $this->resolutionCacheKey() . ':' . $scope . ':' . implode( ',', array_keys( $targets ) );

        if ( isset( $this->learnedCache[ $cacheKey ] ) ) {
            return $this->learnedCache[ $cacheKey ];
        }

        $canonicalByActual = array_flip( $this->standardIdMap() );
        $legacyRows = ProductCategory::whereBetween( 'id', [ 1, 125 ] )
            ->get()
            ->filter( fn( ProductCategory $category ) => ! $this->isNoiseCategory( (string) $category->name ) )
            ->filter( fn( ProductCategory $category ) => ! isset( $canonicalByActual[ (int) $category->id ] ) );

        $semanticLegacyIds = $legacyRows->pluck( 'id' )
            ->map( fn( $id ) => (int) $id )
            ->all();

        $rows = $semanticLegacyIds === [] ? collect() : Product::withoutGlobalScopes()
            ->where( 'scope', 'store' )
            ->whereIn( 'category_id', $semanticLegacyIds )
            ->select( [ 'category_id', 'name' ] )
            ->get();

        $legacyNamesById = $legacyRows->pluck( 'name', 'id' )
            ->map( fn( $name ) => (string) $name )
            ->all();

        $counts = [];

        foreach ( $rows as $row ) {
            $categoryId = (int) $row->category_id;

            if ( $scope === self::SCOPE_LEGACY ) {
                $targetId = $categoryId;
            } else {
                $canonicalId = self::LEGACY_TO_STANDARD[ $categoryId ] ?? null;

                if ( $canonicalId === null ) {
                    $canonicalId = $this->canonicalIdByName( (string) ( $legacyNamesById[ $categoryId ] ?? '' ) );
                }

                $targetId = $canonicalId !== null ? (int) ( $this->resolveStandardId( (int) $canonicalId ) ?? 0 ) : 0;
            }

            if ( $targetId === 0 || ! isset( $targets[ $targetId ] ) || $this->isNoiseCategory( (string) $row->name ) ) {
                continue;
            }

            $terms = $this->extractTerms( (string) $row->name );

            foreach ( array_unique( $terms ) as $term ) {
                $counts[ $targetId ][ $term ] = ( $counts[ $targetId ][ $term ] ?? 0 ) + 1;
            }
        }

        $learned = [];

        foreach ( $counts as $targetId => $terms ) {
            arsort( $terms );
            $learned[ $targetId ] = array_slice( array_keys( array_filter(
                $terms,
                fn( int $count ) => $count >= 3
            ) ), 0, 15 );
        }

        return $this->learnedCache[ $cacheKey ] = $learned;
    }

    /**
     * Extract plausible 3-5 char category terms from a product name while
     * rejecting flavor words, specification tokens and cross-category brands.
     *
     * @return string[]
     */
    protected function extractTerms( string $name ): array
    {
        $clean = preg_replace( '/\d+(?:\.\d+)?\s*(?:g|kg|ml|l|克|千克|毫升|升|袋|包|盒|瓶|听|罐|枚|个|支|只|片|条|块|箱|件|连包|\*[0-9a-z]+)/iu', ' ', $name );
        $segments = preg_split( '/[\s\/\(\)（）\[\]【】,*+·—\-]+/u', (string) $clean );
        $terms = [];

        foreach ( $segments as $segment ) {
            $length = mb_strlen( $segment );

            if ( $length < 3 ) {
                continue;
            }

            for ( $size = 5; $size >= 3; $size-- ) {
                for ( $offset = 0; $offset + $size <= $length; $offset++ ) {
                    $term = mb_substr( $segment, $offset, $size );

                    if ( preg_match( '/^[a-z0-9\W_]+$/iu', $term ) === 1 ) {
                        continue;
                    }

                    if ( preg_match( '/味$/u', $term ) === 1 ) {
                        continue;
                    }

                    if ( in_array( $term, self::TERM_STOPLIST, true ) ) {
                        continue;
                    }

                    foreach ( self::FRAGMENT_PATTERNS as $pattern ) {
                        if ( preg_match( $pattern, $term ) === 1 ) {
                            continue 2;
                        }
                    }

                    $terms[] = $term;
                }
            }
        }

        return $terms;
    }
}
