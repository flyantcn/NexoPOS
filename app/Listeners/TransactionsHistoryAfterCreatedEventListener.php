<?php

namespace App\Listeners;

use App\Events\TransactionsHistoryAfterCreatedEvent;
use App\Jobs\AccountingReflectionJob;
use App\Services\ReportService;
use Illuminate\Support\Facades\DB;

class TransactionsHistoryAfterCreatedEventListener
{
    /**
     * The request instance that already scheduled a day report recomputation.
     * Keeps several transaction history writes created during one HTTP request
     * from recomputing the same day report repeatedly.
     */
    private static ?object $reportRequest = null;

    /**
     * Whether a recomputation is already scheduled for the current request.
     */
    private static bool $reportScheduled = false;

    /**
     * Create the event listener.
     *
     * @return void
     */
    public function __construct( public ReportService $reportService )
    {
        //
    }

    /**
     * Handle the event.
     */
    public function handle( TransactionsHistoryAfterCreatedEvent $event )
    {
        if ( ! $event->transactionHistory->is_reflection && $event->transactionHistory->journal_id === null ) {
            AccountingReflectionJob::dispatch( $event->transactionHistory );
        }

        $request = app( 'request' );

        if ( self::$reportRequest !== $request ) {
            self::$reportRequest = $request;
            self::$reportScheduled = false;
        }

        if ( self::$reportScheduled ) {
            return;
        }

        self::$reportScheduled = true;

        /**
         * Recompute once after the root transaction commits so the day report
         * sees every transaction history written by the request and stays real-time.
         */
        DB::afterRollBack( function () {
            self::$reportRequest = null;
            self::$reportScheduled = false;
        } );

        DB::afterCommit( function () {
            $this->reportService->computeDayReport();

            /**
             * Long-running console/queue processes reuse the same request
             * binding across jobs; reset there so later jobs still recompute.
             */
            if ( app()->runningInConsole() ) {
                self::$reportRequest = null;
                self::$reportScheduled = false;
            }
        } );
    }
}
