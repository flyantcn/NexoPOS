<?php

/**
 * Table Migration
 * Fix the products position column type and add indexes used by POS sorting.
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
        if ( Schema::hasTable( 'nexopos_products' ) && Schema::hasColumn( 'nexopos_products', 'position' ) ) {
            Schema::table( 'nexopos_products', function ( Blueprint $table ) {
                $table->integer( 'position' )->default( 0 )->change();
            } );

            if ( ! $this->hasIndex( 'nexopos_products', 'nexopos_products_category_position_index' ) ) {
                Schema::table( 'nexopos_products', function ( Blueprint $table ) {
                    $table->index( [ 'category_id', 'position' ], 'nexopos_products_category_position_index' );
                } );
            }
        }

        if ( Schema::hasTable( 'nexopos_orders_products' ) && ! $this->hasIndex( 'nexopos_orders_products', 'nexopos_orders_products_product_id_index' ) ) {
            Schema::table( 'nexopos_orders_products', function ( Blueprint $table ) {
                $table->index( 'product_id', 'nexopos_orders_products_product_id_index' );
            } );
        }

        if ( Schema::hasTable( 'nexopos_orders' ) && ! $this->hasIndex( 'nexopos_orders', 'nexopos_orders_payment_status_index' ) ) {
            Schema::table( 'nexopos_orders', function ( Blueprint $table ) {
                $table->index( 'payment_status', 'nexopos_orders_payment_status_index' );
            } );
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if ( Schema::hasTable( 'nexopos_products' ) && $this->hasIndex( 'nexopos_products', 'nexopos_products_category_position_index' ) ) {
            Schema::table( 'nexopos_products', function ( Blueprint $table ) {
                $table->dropIndex( 'nexopos_products_category_position_index' );
            } );
        }

        if ( Schema::hasTable( 'nexopos_orders_products' ) && $this->hasIndex( 'nexopos_orders_products', 'nexopos_orders_products_product_id_index' ) ) {
            Schema::table( 'nexopos_orders_products', function ( Blueprint $table ) {
                $table->dropIndex( 'nexopos_orders_products_product_id_index' );
            } );
        }

        if ( Schema::hasTable( 'nexopos_orders' ) && $this->hasIndex( 'nexopos_orders', 'nexopos_orders_payment_status_index' ) ) {
            Schema::table( 'nexopos_orders', function ( Blueprint $table ) {
                $table->dropIndex( 'nexopos_orders_payment_status_index' );
            } );
        }

        if ( Schema::hasTable( 'nexopos_products' ) && Schema::hasColumn( 'nexopos_products', 'position' ) ) {
            Schema::table( 'nexopos_products', function ( Blueprint $table ) {
                $table->boolean( 'position' )->default( 0 )->change();
            } );
        }
    }
};
