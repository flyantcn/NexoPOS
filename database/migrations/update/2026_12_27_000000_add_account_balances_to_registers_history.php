<?php

use App\Classes\Schema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    public function up(): void
    {
        if ( Schema::hasTable( 'nexopos_registers_history' ) && ! Schema::hasColumn( 'nexopos_registers_history', 'account_balances' ) ) {
            Schema::table( 'nexopos_registers_history', function ( Blueprint $table ) {
                $table->text( 'account_balances' )->nullable()->after( 'description' );
            } );
        }
    }

    public function down(): void
    {
        if ( Schema::hasTable( 'nexopos_registers_history' ) && Schema::hasColumn( 'nexopos_registers_history', 'account_balances' ) ) {
            Schema::table( 'nexopos_registers_history', function ( Blueprint $table ) {
                $table->dropColumn( 'account_balances' );
            } );
        }
    }
};
