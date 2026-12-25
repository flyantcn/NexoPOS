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

    public function test_new_register_form_defaults_to_closed_and_explains_opening(): void
    {
        $crud = new RegisterCrud;
        $form = $crud->getForm( null );
        $statusField = collect( $form[ 'tabs' ][ 'general' ][ 'fields' ] )
            ->firstWhere( 'name', 'status' );

        $this->assertSame( Register::STATUS_CLOSED, $statusField[ 'value' ] );
        $this->assertSame( 'required', $statusField[ 'validation' ] );
        $this->assertCount( 2, $statusField[ 'options' ] );
        $this->assertSame( Register::STATUS_DISABLED, $statusField[ 'options' ][ 0 ][ 'value' ] );
        $this->assertSame( Register::STATUS_CLOSED, $statusField[ 'options' ][ 1 ][ 'value' ] );
        $this->assertStringContainsString(
            '新建为已关闭，收款前请通过交接班开班',
            $statusField[ 'description' ]
        );

        $zh = json_decode( file_get_contents( base_path( 'lang/zh.json' ) ), true );
        $this->assertSame(
            '新建为已关闭，收款前请通过交接班开班',
            $zh[ 'New registers start closed. Open a session from Shift Handover before accepting payments.' ]
        );

        $store = Store::factory()->create();
        app()->instance( 'current_store_id', $store->id );

        $response = $crud->submitPreparedRequest( [
            'name' => 'Default Status Register',
            'general' => [ 'status' => $statusField[ 'value' ] ],
        ] );

        $this->assertSame( 'success', $response[ 'status' ] );
        $this->assertSame(
            Register::STATUS_CLOSED,
            DB::table( 'nexopos_registers' )->where( 'id', $response[ 'data' ][ 'entry' ]->id )->value( 'status' )
        );
    }
}
