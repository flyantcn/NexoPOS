<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if ( ! Schema::hasColumn( 'nexopos_products', 'scope' ) ) {
            Schema::table( 'nexopos_products', function ( Blueprint $table ) {
                $table->string( 'scope', 20 )->default( 'store' )->after( 'store_id' );
                $table->index( 'scope' );
            } );
        }

        // 回填：store_id NULL → platform，store_id = N → chain（保持现有可见性行为不变）
        DB::table( 'nexopos_products' )
            ->whereNull( 'store_id' )
            ->update( [ 'scope' => 'platform' ] );

        DB::table( 'nexopos_products' )
            ->whereNotNull( 'store_id' )
            ->update( [ 'scope' => 'chain' ] );
    }

    public function down(): void
    {
        Schema::table( 'nexopos_products', function ( Blueprint $table ) {
            $table->dropIndex( [ 'scope' ] );
            $table->dropColumn( 'scope' );
        } );
    }
};
