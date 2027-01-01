<?php

namespace Modules\NsMultiStore\Services;

use Illuminate\Support\Collection;

/**
 * Store-level POS ordering overrides.
 *
 * Orders are stored in store options as JSON maps so each store can define
 * its own order without mutating the shared `position` column of categories
 * and products (platform rows are shared between every store).
 *
 * Category map: { "root": [ids...], "<parentId>": [ids...] }
 * Product map:  { "<categoryId>": [ids...] }
 */
class PosOrderService
{
    public function __construct(
        protected StoreOptionService $storeOptions
    ) {
        // ...
    }

    /**
     * @return array<string, int[]>
     */
    public function getCategoryOrder(): array
    {
        return $this->decode( $this->storeOptions->get( StoreOptionService::KEY_POS_CATEGORY_ORDER ) );
    }

    /**
     * @return array<string, int[]>
     */
    public function getProductOrder(): array
    {
        return $this->decode( $this->storeOptions->get( StoreOptionService::KEY_POS_PRODUCT_ORDER ) );
    }

    /**
     * Sort a collection using the bucket order of the given map.
     *
     * Items present in the bucket come first in bucket order; unlisted items
     * keep their original (position/id) order after them. Stale ids present
     * in the bucket but missing from the collection are ignored.
     */
    public function sortByBucket( Collection $items, array $map, string $bucket ): Collection
    {
        $items = $items->values();

        if ( $items->isEmpty() || empty( $map[ $bucket ] ) ) {
            return $items;
        }

        $rank = array_flip( array_values( array_map( 'intval', $map[ $bucket ] ) ) );

        $indexed = [];

        foreach ( $items as $index => $item ) {
            $id = (int) ( is_array( $item ) ? ( $item[ 'id' ] ?? 0 ) : ( $item->id ?? 0 ) );
            $indexed[] = [
                'item' => $item,
                'rank' => $rank[ $id ] ?? PHP_INT_MAX,
                'index' => $index,
            ];
        }

        usort( $indexed, function ( array $a, array $b ): int {
            return $a[ 'rank' ] <=> $b[ 'rank' ] ?: $a[ 'index' ] <=> $b[ 'index' ];
        } );

        return collect( array_column( $indexed, 'item' ) );
    }

    /**
     * Replace a single category order bucket for the current store.
     *
     * @param int[] $ids
     */
    public function saveCategoryBucket( string $bucket, array $ids ): void
    {
        $map = $this->getCategoryOrder();
        $map[ $bucket ] = array_values( array_map( 'intval', $ids ) );

        $this->persist( StoreOptionService::KEY_POS_CATEGORY_ORDER, $map );
    }

    /**
     * Replace a single product order bucket for the current store.
     *
     * @param int[] $ids
     */
    public function saveProductBucket( int $categoryId, array $ids ): void
    {
        $bucket = (string) $categoryId;
        $map = $this->getProductOrder();
        $map[ $bucket ] = array_values( array_map( 'intval', $ids ) );

        $this->persist( StoreOptionService::KEY_POS_PRODUCT_ORDER, $map );
    }

    /**
     * Remove a category order bucket so the default order applies again.
     */
    public function forgetCategoryBucket( string $bucket ): void
    {
        $map = $this->getCategoryOrder();

        if ( ! array_key_exists( $bucket, $map ) ) {
            return;
        }

        unset( $map[ $bucket ] );

        $this->persist( StoreOptionService::KEY_POS_CATEGORY_ORDER, $map );
    }

    /**
     * Remove a product order bucket so the default order applies again.
     */
    public function forgetProductBucket( int $categoryId ): void
    {
        $bucket = (string) $categoryId;
        $map = $this->getProductOrder();

        if ( ! array_key_exists( $bucket, $map ) ) {
            return;
        }

        unset( $map[ $bucket ] );

        $this->persist( StoreOptionService::KEY_POS_PRODUCT_ORDER, $map );
    }

    /**
     * Persist the map, dropping empty buckets and forgetting the option when
     * no bucket remains.
     *
     * @param array<string, int[]> $map
     */
    protected function persist( string $key, array $map ): void
    {
        $map = array_filter( $map, fn ( $ids ) => is_array( $ids ) && count( $ids ) > 0 );

        if ( empty( $map ) ) {
            $this->storeOptions->forget( $key );

            return;
        }

        $this->storeOptions->set( $key, json_encode( $map ) );
    }

    /**
     * @return array<string, int[]>
     */
    protected function decode( mixed $raw ): array
    {
        if ( ! is_string( $raw ) || $raw === '' ) {
            return [];
        }

        $decoded = json_decode( $raw, true );

        if ( ! is_array( $decoded ) ) {
            return [];
        }

        $map = [];

        foreach ( $decoded as $bucket => $ids ) {
            if ( ! is_array( $ids ) ) {
                continue;
            }

            $ids = array_values( array_map( 'intval', array_filter( $ids, fn ( $id ) => is_numeric( $id ) ) ) );

            if ( ! empty( $ids ) ) {
                $map[ (string) $bucket ] = $ids;
            }
        }

        return $map;
    }
}
