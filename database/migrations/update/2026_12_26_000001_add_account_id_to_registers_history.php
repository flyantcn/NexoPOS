<?php

use App\Classes\Schema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table( 'nexopos_registers_history', function ( Blueprint $table ) {
            if ( ! Schema::hasColumn( 'nexopos_registers_history', 'account_id' ) ) {
                $table->integer( 'account_id' )->nullable()->after( 'payment_type_id' );
            }
        } );
    }

    public function down(): void
    {
        Schema::table( 'nexopos_registers_history', function ( Blueprint $table ) {
            if ( Schema::hasColumn( 'nexopos_registers_history', 'account_id' ) ) {
                $table->dropColumn( 'account_id' );
            }
        } );
    }
};
