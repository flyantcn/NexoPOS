<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Modules\NsMultiStore\Services\StoreOptionService;

class PosPinnedProductService
{
    public function get(): Collection
    {
        return Product::query()
            ->where( 'pinned', true )
            ->with( [
                'galleries',
                'tax_group.taxes',
                'unit_quantities' => function ( Builder $query ): void {
                    $query->where( 'visible', true )->with( 'unit' );
                },
            ] )
            ->onSale()
            ->where( function ( Builder $query ): void {
                $this->applyStockVisibility( $query );
            } )
            ->trackingDisabled()
            ->get()
            ->map( function ( Product $product ): Product {
                /**
                 * unit_quantities is eager-loaded with the visible filter and
                 * the unit relation. Only products with a single visible unit
                 * expose it; unsetting the relation keeps the JSON payload
                 * identical to the previous per-product implementation.
                 */
                if ( $product->unit_quantities->count() === 1 ) {
                    return $product;
                }

                $product->unsetRelation( 'unit_quantities' );

                return $product;
            } );
    }

    private function applyStockVisibility( Builder $query ): void
    {
        if ( app( StoreOptionService::class )->get( 'ns_pos_allow_negative_stock' ) === 'yes' ) {
            return;
        }

        if ( app( StoreOptionService::class )->get( 'ns_pos_hide_exhausted_products' ) !== 'yes' ) {
            return;
        }

        $query->where( 'stock_management', Product::STOCK_MANAGEMENT_DISABLED )
            ->orWhere( function ( Builder $query ): void {
                $query->where( 'stock_management', Product::STOCK_MANAGEMENT_ENABLED )
                    ->whereHas( 'unit_quantities', function ( Builder $query ): void {
                        $query->where( 'quantity', '>', 0 );
                    } );
            } );
    }
}
