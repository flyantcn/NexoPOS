<?php

namespace Modules\NsMultiStore\Console\Commands;

use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class FlushStoreAdminPermissionsCommand extends Command
{
    protected $signature = 'ns-multistore:flush-storeadmin-permissions';

    protected $description = 'Clear the ns-all-permissions cache for every store administrator';

    public function handle(): int
    {
        $count = 0;

        User::whereHas( 'roles', fn ( $query ) => $query->where( 'namespace', Role::STOREADMIN ) )
            ->each( function ( User $user ) use ( &$count ) {
                Cache::forget( 'ns-all-permissions-' . $user->id );
                $count++;
            } );

        $this->info( "Cleared permission cache for {$count} store administrator(s)." );

        return self::SUCCESS;
    }
}
