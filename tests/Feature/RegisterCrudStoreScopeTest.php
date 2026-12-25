<?php

namespace Tests\Feature;

use App\Crud\RegisterCrud;
use App\Models\Register;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\NsMultiStore\Models\Store;
use Modules\NsMultiStore\Services\StoreService;
use Tests\TestCase;

final class RegisterCrudStoreScopeTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Artisan::call( 'modules:migrate', [ 'moduleNamespace' => 'NsMultiStore' ] );

        ns()->registerGatePermissions();

        $admin = User::whereHas( 'roles', fn ( $query ) => $query->where( 'namespace', Role::ADMIN ) )->first();
        $this->actingAs( $admin );
    }

    protected function tearDown(): void
    {
        app( StoreService::class )->defineCurrentStore( null );
        app()->instance( 'current_store_id', null );

        parent::tearDown();
    }

    public function test_register_list_is_scoped_to_current_store(): void
    {
        $firstStore = Store::factory()->create();
        $secondStore = Store::factory()->create();

        foreach ( [ $firstStore->id, $secondStore->id ] as $storeId ) {
            DB::table( 'nexopos_registers' )->insert( [
                'name' => 'Register ' . $storeId,
                'status' => 'closed',
                'store_id' => $storeId,
                'balance' => 0,
                'author_id' => auth()->id(),
                'created_at' => now(),
                'updated_at' => now(),
            ] );
        }

        $crud = new RegisterCrud;

        app()->instance( 'current_store_id', $firstStore->id );

        $firstEntries = $crud->getEntries();

        $this->assertCount( 1, $firstEntries[ 'data' ] );
        $this->assertEquals( $firstStore->id, $firstEntries[ 'data' ][ 0 ]->store_id );

        app()->instance( 'current_store_id', $secondStore->id );
        $secondEntries = $crud->getEntries();
        $this->assertCount( 1, $secondEntries[ 'data' ] );
        $this->assertEquals( $secondStore->id, $secondEntries[ 'data' ][ 0 ]->store_id );
    }

    public function test_register_inputs_are_bound_to_current_store(): void
    {
        $store = Store::factory()->create();
        app()->instance( 'current_store_id', $store->id );

        $crud = new RegisterCrud;

        $post = $crud->filterPostInputs( [ 'name' => 'Front Register', 'store_id' => 99999 ] );
        $this->assertEquals( $store->id, $post[ 'store_id' ] );

        $put = $crud->filterPutInputs( [ 'name' => 'Renamed', 'store_id' => 99999 ], new Register );
        $this->assertEquals( $store->id, $put[ 'store_id' ] );
    }
}
