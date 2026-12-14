<?php

/**
 * Table Migration
 * Create per-store product sales stats and add indexes used by sales aggregation.
 **/

use App\Classes\Schema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Whether an index already exists on the given table.
     */
    private function hasIndex( string $table, string $index ): bool
    {
        $fullTable = DB::getTablePrefix() . $table;

        if ( DB::connection()->getDriverName() === 'sqlite' ) {
            $indexes = DB::select( "PRAGMA index_list('{$fullTable}')" );

            foreach ( $indexes as $row ) {
                if ( $row->name === $index ) {
                    return true;
                }
            }

            return false;
        }

        $indexes = DB::select( "SHOW INDEX FROM `{$fullTable}`" );

        foreach ( $indexes as $row ) {
            if ( $row->Key_name === $index ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if ( ! Schema::hasTable( 'nexopos_product_sales_stats' ) ) {
            Schema::create( 'nexopos_product_sales_stats', function ( Blueprint $table ) {
                $table->id();
                $table->unsignedBigInteger( 'product_id' );
                $table->unsignedInteger( 'store_id' );
                $table->integer( 'total_sold' )->default( 0 );
                $table->decimal( 'total_sales', 18, 5 )->default( 0 );
                $table->timestamps();

                $table->unique( [ 'product_id', 'store_id' ], 'nexopos_product_sales_stats_product_store_unique' );
                $table->index( 'store_id', 'nexopos_product_sales_stats_store_id_index' );
            } );
        }

        if ( Schema::hasTable( 'nexopos_orders_products' ) && ! $this->hasIndex( 'nexopos_orders_products', 'nexopos_orders_products_order_id_product_id_index' ) ) {
            Schema::table( 'nexopos_orders_products', function ( Blueprint $table ) {
                $table->index( [ 'order_id', 'product_id' ], 'nexopos_orders_products_order_id_product_id_index' );
            } );
        }

        if ( Schema::hasTable( 'nexopos_orders' ) && ! $this->hasIndex( 'nexopos_orders', 'nexopos_orders_payment_status_created_at_index' ) ) {
            Schema::table( 'nexopos_orders', function ( Blueprint $table ) {
                $table->index( [ 'payment_status', 'created_at' ], 'nexopos_orders_payment_status_created_at_index' );
            } );
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if ( Schema::hasTable( 'nexopos_orders' ) && $this->hasIndex( 'nexopos_orders', 'nexopos_orders_payment_status_created_at_index' ) ) {
            Schema::table( 'nexopos_orders', function ( Blueprint $table ) {
                $table->dropIndex( 'nexopos_orders_payment_status_created_at_index' );
            } );
        }

        if ( Schema::hasTable( 'nexopos_orders_products' ) && $this->hasIndex( 'nexopos_orders_products', 'nexopos_orders_products_order_id_product_id_index' ) ) {
            Schema::table( 'nexopos_orders_products', function ( Blueprint $table ) {
                $table->dropIndex( 'nexopos_orders_products_order_id_product_id_index' );
            } );
        }

        Schema::dropIfExists( 'nexopos_product_sales_stats' );
    }
};
