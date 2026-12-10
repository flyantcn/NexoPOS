<?php

use App\Classes\Hook;
use App\Classes\Schema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TABLE = 'nexopos_products_categories';

    private const COLUMN = 'store_id';

    private const INDEX = 'nexopos_products_categories_visible_index';

    /**
     * Add an optional store owner to product categories.
     *
     * NULL means a platform-wide public category; a non-NULL value means a
     * store-private category. The index is intentionally non-unique: platform
     * public categories and root categories (parent_id IS NULL) need
     * application-level uniqueness validation because NULLs are not compared
     * by database unique indexes.
     */
    public function up(): void
    {
        if ( ! Schema::hasColumn( self::TABLE, self::COLUMN ) ) {
            Schema::table( self::TABLE, function ( Blueprint $table ) {
                $table->unsignedBigInteger( 'store_id' )
                    ->nullable()
                    ->after( 'parent_id' )
                    ->comment( 'NULL=平台公共分类，非NULL=店铺私有分类' );
            } );
        }

        if ( ! $this->indexExists() ) {
            try {
                Schema::table( self::TABLE, function ( Blueprint $table ) {
                    $table->index( [ 'store_id', 'parent_id', 'name' ], self::INDEX );
                } );
            } catch ( \Throwable $exception ) {
                // A concurrent migration may have created the same index.
                // Only swallow the error when the index is actually present.
                if ( ! $this->indexExists() ) {
                    throw $exception;
                }
            }
        }

        // 全部回填为平台公共分类（store_id = NULL）。
        // The column is nullable, so this is explicit rather than relying on
        // the default value.
        DB::table( self::TABLE )
            ->whereNull( self::COLUMN )
            ->update( [ self::COLUMN => null ] );
    }

    /**
     * Reverse the migration. Drop the index before the column: dropping the
     * column first may auto-drop the index and make the explicit drop fail.
     */
    public function down(): void
    {
        if ( $this->indexExists() ) {
            Schema::table( self::TABLE, function ( Blueprint $table ) {
                $table->dropIndex( self::INDEX );
            } );
        }

        if ( Schema::hasColumn( self::TABLE, self::COLUMN ) ) {
            Schema::table( self::TABLE, function ( Blueprint $table ) {
                $table->dropColumn( self::COLUMN );
            } );
        }
    }

    private function indexExists(): bool
    {
        return Schema::hasIndex( Hook::filter( 'ns-table-name', self::TABLE ), self::INDEX );
    }
};
