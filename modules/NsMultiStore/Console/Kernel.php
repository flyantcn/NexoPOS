<?php

namespace Modules\NsMultiStore\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    public function schedule( Schedule $schedule ): void
    {
        $schedule->command( 'ns-multistore:cleanup-import-files' )
            ->dailyAt( '03:00' )
            ->withoutOverlapping();
    }
}
