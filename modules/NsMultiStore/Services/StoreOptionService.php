<?php

namespace Modules\NsMultiStore\Services;

use App\Classes\Schema;
use InvalidArgumentException;
use Modules\NsMultiStore\Models\StoreOption;
use RuntimeException;

/**
 * Store-level option overrides with a fallback to the platform global option.
 *
 * A store only overrides the keys it has explicitly saved. Everything else
 * keeps using the global option, so enabling the module doesn't change any
 * existing behaviour.
 */
class StoreOptionService
{
    const KEY_HIDE_EMPTY_CATEGORIES = 'ns_pos_hide_empty_categories';

    const KEY_HIDE_EXHAUSTED_PRODUCTS = 'ns_pos_hide_exhausted_products';

    const KEY_ALLOW_NEGATIVE_STOCK = 'ns_pos_allow_negative_stock';

    const KEY_AUTO_CATEGORY_RULES = 'ns_auto_category_rules';

    const KEY_AUTO_CATEGORY_STANDARD_ROOTS = 'ns_auto_category_standard_roots';

    const KEY_POS_CATEGORY_ORDER = 'ns_pos_category_order';

    const KEY_POS_PRODUCT_ORDER = 'ns_pos_product_order';

    /**
     * Only these keys may be stored per store. This is the single source of
     * truth for both the service write guard and the settings page fields.
     *
     * @var string[]
     */
    const STORE_LEVEL_KEYS = [
        self::KEY_HIDE_EMPTY_CATEGORIES,
        self::KEY_HIDE_EXHAUSTED_PRODUCTS,
        self::KEY_ALLOW_NEGATIVE_STOCK,
        self::KEY_AUTO_CATEGORY_RULES,
        self::KEY_AUTO_CATEGORY_STANDARD_ROOTS,
        self::KEY_POS_CATEGORY_ORDER,
        self::KEY_POS_PRODUCT_ORDER,
    ];

    /**
     * Options loaded per store, indexed by store id then option key.
     *
     * @var array<int, array<string, string|null>>
     */
    protected array $optionsByStore = [];

    /**
     * Read an option for the current store, falling back to the global option.
     */
    public function get( string $key, mixed $default = null ): mixed
    {
        $storeId = $this->resolveStoreId();

        if ( $storeId !== null ) {
            $options = $this->loadStoreOptions( $storeId );

            if ( array_key_exists( $key, $options ) ) {
                return $options[ $key ];
            }
        }

        return ns()->option->get( $key, $default );
    }

    /**
     * Write an option for the current store only.
     *
     * No store id is accepted from the caller: the store is always resolved
     * from the request context, so a store administrator can't write the
     * settings of another store.
     */
    public function set( string $key, mixed $value ): void
    {
        if ( ! in_array( $key, self::STORE_LEVEL_KEYS, true ) ) {
            throw new InvalidArgumentException(
                sprintf( 'The option "%s" cannot be set at store level.', $key )
            );
        }

        $storeId = $this->resolveStoreId();

        if ( $storeId === null ) {
            throw new RuntimeException( 'No store is bound to the current request.' );
        }

        $value = $value === null ? null : (string) $value;

        StoreOption::updateOrCreate(
            [ 'store_id' => $storeId, 'key' => $key ],
            [ 'value' => $value ]
        );

        $this->optionsByStore[ $storeId ][ $key ] = $value;
    }

    /**
     * Remove a store override so the global option is used again.
     */
    public function forget( string $key ): void
    {
        $storeId = $this->resolveStoreId();

        if ( $storeId === null ) {
            return;
        }

        StoreOption::where( 'store_id', $storeId )
            ->where( 'key', $key )
            ->delete();

        unset( $this->optionsByStore[ $storeId ][ $key ] );
    }

    /**
     * Resolve the store bound to the current request.
     */
    protected function resolveStoreId(): ?int
    {
        if ( ! app()->bound( 'current_store_id' ) ) {
            return null;
        }

        $storeId = app( 'current_store_id' );

        return $storeId === null ? null : (int) $storeId;
    }

    /**
     * Load and cache the overrides of a store.
     *
     * @return array<string, string|null>
     */
    protected function loadStoreOptions( int $storeId ): array
    {
        if ( ! isset( $this->optionsByStore[ $storeId ] ) ) {
            if ( ! Schema::hasTable( 'nsmultistore_store_options' ) ) {
                return [];
            }

            $this->optionsByStore[ $storeId ] = StoreOption::where( 'store_id', $storeId )
                ->pluck( 'value', 'key' )
                ->all();
        }

        return $this->optionsByStore[ $storeId ];
    }
}
