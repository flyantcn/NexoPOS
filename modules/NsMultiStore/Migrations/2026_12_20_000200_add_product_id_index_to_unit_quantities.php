<?php

use App\Classes\Schema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TABLE = 'nexopos_products_unit_quantities';

    private const INDEX = 'nexopos_products_unit_quantities_product_id_visible_index';

    /**
     * Whether the composite index already exists.
     */
    private function hasIndex(): bool
    {
        $table = DB::getTablePrefix() . self::TABLE;

        if ( DB::connection()->getDriverName() === 'sqlite' ) {
            return collect( DB::select( "PRAGMA index_list('{$table}')" ) )
                ->contains( fn ( $index ) => $index->name === self::INDEX );
        }

        return collect( DB::select( "SHOW INDEX FROM `{$table}`" ) )
            ->contains( fn ( $index ) => $index->Key_name === self::INDEX );
    }

    /**
     * Index the product_id + visible lookup used by the POS product grid.
     */
    public function up(): void
    {
        if ( ! Schema::hasTable( self::TABLE ) || $this->hasIndex() ) {
            return;
        }

        Schema::table( self::TABLE, function ( Blueprint $table ) {
            $table->index( [ 'product_id', 'visible' ], self::INDEX );
        } );
    }

    /**
     * Reverse the migration.
     */
    public function down(): void
    {
        if ( ! Schema::hasTable( self::TABLE ) || ! $this->hasIndex() ) {
            return;
        }

        Schema::table( self::TABLE, function ( Blueprint $table ) {
            $table->dropIndex( self::INDEX );
        } );
    }
};
