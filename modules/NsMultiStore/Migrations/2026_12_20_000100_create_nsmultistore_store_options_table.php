<?php

use App\Classes\Schema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    /**
     * Per-store option overrides.
     *
     * Only the keys explicitly written here override the platform global
     * option. When a key is absent the global option is used, so existing
     * stores keep their current POS behaviour after the migration.
     */
    public function up(): void
    {
        Schema::createIfMissing( 'nsmultistore_store_options', function ( Blueprint $table ) {
            $table->id();
            $table->unsignedBigInteger( 'store_id' );
            $table->string( 'key' );
            $table->text( 'value' )->nullable();
            $table->timestamps();

            $table->unique( [ 'store_id', 'key' ] );

            $table->foreign( 'store_id' )
                ->references( 'id' )
                ->on( 'nsmultistore_stores' )
                ->cascadeOnDelete();
        } );
    }

    /**
     * Reverse the migration.
     */
    public function down(): void
    {
        Schema::dropIfExists( 'nsmultistore_store_options' );
    }
};
