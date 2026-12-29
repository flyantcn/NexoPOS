<?php

/**
 * NexoPOS Controller
 *
 * @since  1.0
 **/

namespace App\Http\Controllers\Dashboard;

use App\Classes\Hook;
use App\Crud\RegisterCrud;
use App\Crud\RegisterHistoryCrud;
use App\Exceptions\NotAllowedException;
use App\Http\Controllers\DashboardController;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\PaymentType;
use App\Models\Register;
use App\Models\RegisterHistory;
use App\Models\TransactionAccount;
use App\Models\User;
use App\Services\CashRegistersService;
use App\Services\DateService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;

class CashRegistersController extends DashboardController
{
    public function __construct(
        protected CashRegistersService $registersService,
        protected DateService $dateService
    ) {
        // ...
    }

    public function listRegisters()
    {
        return RegisterCrud::table();
    }

    public function createRegister()
    {
        return RegisterCrud::form();
    }

    public function editRegister( Register $register )
    {
        if ( $register->status === Register::STATUS_OPENED ) {
            throw new NotAllowedException( __( 'Unable to edit a register that is currently in use' ) );
        }

        return RegisterCrud::form( $register );
    }

    public function getRegisters( $register_id = null )
    {
        if ( $register_id !== null ) {
            $register = Register::findOrFail( $register_id );
            $register->load( 'cashier' );
            $this->registersService->getRegisterDetails( $register );

            return $register;
        }

        return Register::get()->map( function ( $register ) {
            $this->registersService->getRegisterDetails( $register );

            return $register;
        } );
    }

    /**
     * @todo check repetitive transactions
     */
    public function performAction( Request $request, $action, Register $register )
    {
        if ( $action === 'open' || $action === RegisterHistory::ACTION_OPENING ) {
            return $this->registersService->openRegister(
                $register,
                $request->input( 'amount' ),
                $request->input( 'description' ),
                $request->input( 'account_balances' )
            );
        } elseif ( $action === 'close' ) {
            return $this->registersService->closeRegister(
                $register,
                $request->input( 'amount' ),
                $request->input( 'description' ),
                $request->input( 'account_balances' )
            );
        } elseif ( $action === RegisterHistory::ACTION_CLOSING ) {
            return $this->registersService->closeRegister(
                $register,
                $request->input( 'amount' ),
                $request->input( 'description' ),
                $request->input( 'account_balances' )
            );
        } elseif ( $action === RegisterHistory::ACTION_CASHING ) {
            return $this->registersService->cashIng(
                register: $register,
                amount: $request->input( 'amount' ),
                description: $request->input( 'description' ),
                accountId: $request->input( 'account_id' )
            );
        } elseif ( $action === RegisterHistory::ACTION_CASHOUT ) {
            return $this->registersService->cashOut(
                register: $register,
                amount: $request->input( 'amount' ),
                description: $request->input( 'description' ),
                accountId: $request->input( 'account_id' )
            );
        }
    }

    public function getOpeningAccounts()
    {
        return $this->registersService->getOpeningAccounts()->map( fn( $account ) => [
            'id' => $account->id,
            'name' => $account->name,
            'account' => $account->account,
            'system_identifier' => $account->system_identifier,
        ] )->values();
    }

    public function getHandoverAccountBalances( Register $register )
    {
        return $this->registersService->getHandoverAccountBalances( $register );
    }

    public function getUsedRegister()
    {
        $register = Register::opened()
            ->usedBy( Auth::id() )
            ->first();

        if ( ! $register instanceof Register ) {
            throw new NotAllowedException( __( 'No register has been opened by the logged user.' ) );
        }

        return [
            'status' => 'success',
            'message' => __( 'The register is opened.' ),
            'data' => compact( 'register' ),
        ];
    }

    private function getRightOrderPaymentLabel( RegisterHistory $history )
    {
        $orderCode = $history->order?->code ?? __( 'Order' );

        if ( $history->action === RegisterHistory::ACTION_ORDER_PAYMENT ) {
            return sprintf(
                __( 'Payment %s on %s' ),
                $history->payment_label,
                $orderCode
            );
        } elseif ( $history->action === RegisterHistory::ACTION_ORDER_CHANGE ) {
            return sprintf(
                __( 'Change %s on %s' ),
                $history->payment_label,
                $orderCode
            );
        }

        return sprintf(
            __( 'Unknown action %s' ),
            $history->action
        );
    }

    public function getSessionHistory( Register $register )
    {
        $lastOpening = $register->history()
            ->where( 'action', RegisterHistory::ACTION_OPENING )
            ->orderBy( Hook::filter( 'ns-table-name', 'nexopos_registers_history' ) . '.id', 'desc' )
            ->first();

        $isEmpty = [
            'history' => [],
            'summary' => [],
            'account_summary' => [],
            'current_account_balances' => [],
            'total_in' => 0,
            'total_out' => 0,
            'sales_amount' => 0,
            'order_count' => 0,
            'is_read_only' => $register->status !== Register::STATUS_OPENED,
        ];

        if ( ! $lastOpening instanceof RegisterHistory ) {
            return $isEmpty;
        }

        $lastClosing = $register->history()
            ->where( 'action', RegisterHistory::ACTION_CLOSING )
            ->where( 'id', '>', $lastOpening->id )
            ->orderBy( Hook::filter( 'ns-table-name', 'nexopos_registers_history' ) . '.id', 'desc' )
            ->first();

        $sessionOrders = Order::where( 'register_id', $register->id )
            ->where( 'created_at', '>=', $lastOpening->created_at )
            ->when( $lastClosing instanceof RegisterHistory, fn( $query ) => $query->where( 'created_at', '<=', $lastClosing->created_at ) )
            ->get( [ 'id', 'total', 'payment_status' ] );

        $sessionOrderIds = $sessionOrders->pluck( 'id' )->all();
        $salesAmount = round( (float) $sessionOrders->where( 'payment_status', Order::PAYMENT_PAID )->sum( 'total' ), 2 );

        /**
         * @var Builder
         */
        $historyRequest = $register->history()
            ->select( [
                'nexopos_registers_history.*',
                'nexopos_registers_history.description as description',
                'nexopos_payments_types.label as payment_label',
            ] )
            ->with( 'order' )
            ->leftJoin( 'nexopos_payments_types', 'nexopos_registers_history.payment_type_id', '=', 'nexopos_payments_types.id' )
            ->where( 'nexopos_registers_history.id', '>=', $lastOpening->id )
            ->where( function ( $query ) use ( $lastClosing, $sessionOrderIds ) {
                $query->where( 'nexopos_registers_history.id', '<=', $lastClosing?->id ?? PHP_INT_MAX );

                if ( $sessionOrderIds !== [] ) {
                    $query->orWhere( function ( $query ) use ( $sessionOrderIds ) {
                        $query->where( 'nexopos_registers_history.action', '!=', RegisterHistory::ACTION_REFUND )
                            ->whereIn( 'nexopos_registers_history.order_id', $sessionOrderIds );
                    } );
                }
            } );

        $history = $historyRequest->get();

        $openingBalances = collect( json_decode( $lastOpening->account_balances ?: '[]', true ) ?: [] )
            ->keyBy( 'id' );

        $paymentTypes = PaymentType::query()
            ->whereIn( 'id', $history->pluck( 'payment_type_id' )->filter()->unique()->all() )
            ->get()
            ->keyBy( 'id' );

        $defaultCashAccountId = (int) ( PaymentType::where( 'identifier', OrderPayment::PAYMENT_CASH )
            ->first()?->accounting_account_id ?? 0 );

        $accountIds = array_values( array_unique( array_map( 'intval', array_merge(
            $openingBalances->keys()->all(),
            $this->registersService->getOpeningAccounts()->pluck( 'id' )->all(),
            $history->pluck( 'account_id' )->filter()->unique()->all(),
            $paymentTypes->pluck( 'accounting_account_id' )->filter()->unique()->all()
        ) ) ) );

        $accounts = TransactionAccount::whereIn( 'id', $accountIds )->get()->keyBy( 'id' );
        $clearingAccountId = (int) ( TransactionAccount::where( 'system_identifier', 'payment_clearing' )->value( 'id' ) ?? 0 );

        $history->each( function ( RegisterHistory $session ) use ( $paymentTypes, $accounts, $defaultCashAccountId ) {
            $session->account_balances = $session->account_balances
                ? ( json_decode( $session->account_balances, true ) ?: [] )
                : [];

            $accountId = (int) $session->account_id;

            if ( ! $accountId && $session->payment_type_id ) {
                $accountId = (int) ( $paymentTypes->get( (int) $session->payment_type_id )?->accounting_account_id ?? 0 );
            }

            if ( ! $accountId && in_array( $session->action, [
                RegisterHistory::ACTION_CASHING,
                RegisterHistory::ACTION_CASHOUT,
                RegisterHistory::ACTION_REFUND,
            ], true ) ) {
                $accountId = $defaultCashAccountId;
            }

            $session->account_id = $accountId ?: null;
            $session->account_name = in_array( $session->action, [ RegisterHistory::ACTION_OPENING, RegisterHistory::ACTION_CLOSING ], true )
                ? null
                : ( $accounts->get( $accountId )?->name ?: ( $session->payment_label ?: __( 'Unassigned' ) ) );
            $session->order_code = $session->order?->code;
            $session->action_label = $this->getHistoryActionLabel( $session );
        } );

        $orderIds = $history->whereNotNull( 'order_id' )->pluck( 'order_id' )->unique()->all();
        $orderCodes = $history->whereNotNull( 'order_id' )->pluck( 'order_code', 'order_id' )->all();
        $overpaymentLines = collect();

        if ( $orderIds !== [] ) {
            $overpaymentLines = DB::table( 'nexopos_transactions_histories as line' )
                ->join( 'nexopos_accounting_journals as journal', 'journal.id', '=', 'line.journal_id' )
                ->where( 'journal.event', CashRegistersService::EVENT_ORDER_OVERPAYMENT )
                ->whereIn( 'line.order_id', $orderIds )
                ->where( 'line.status', 'active' )
                ->where( 'line.transaction_account_id', '!=', $clearingAccountId ?: -1 )
                ->where( 'line.created_at', '>=', $lastOpening->created_at )
                ->select( [
                    'line.*',
                    'journal.source_id as journal_source_id',
                    'journal.name as journal_name',
                ] )
                ->get();
        }

        $rows = $history->map( function ( RegisterHistory $session ) {
            return [
                'id' => $session->id,
                'sort_key' => (float) $session->id,
                'action' => $session->action,
                'action_label' => $session->action_label,
                'label' => $session->label,
                'description' => $session->description,
                'value' => (float) $session->value,
                'account_id' => $session->account_id,
                'account_name' => $session->account_name,
                'payment_label' => $session->payment_label,
                'order_id' => $session->order_id,
                'order_code' => $session->order_code,
                'created_at' => $session->created_at,
                'account_balances' => $session->account_balances,
                'is_derived' => false,
            ];
        } )->all();

        foreach ( $overpaymentLines as $line ) {
            $accountId = (int) $line->transaction_account_id;
            $followId = (int) explode( ':', (string) $line->journal_source_id )[0];

            $rows[] = [
                'id' => 'overpayment-' . $line->id,
                'sort_key' => $followId + 0.1,
                'action' => 'register-order-overpayment',
                'action_label' => __( 'Overpayment Adjustment' ),
                'label' => $line->journal_name ?: __( 'Overpayment Adjustment' ),
                'description' => __( 'Overpayment collected above the order total and posted to the account.' ),
                'value' => (float) $line->value,
                'account_id' => $accountId,
                'account_name' => $accounts->get( $accountId )?->name ?: "#{$accountId}",
                'payment_label' => null,
                'order_id' => $line->order_id,
                'order_code' => $orderCodes[ $line->order_id ] ?? null,
                'created_at' => $line->created_at,
                'account_balances' => [],
                'is_derived' => true,
            ];
        }

        usort( $rows, fn( $first, $second ) => $first[ 'sort_key' ] <=> $second[ 'sort_key' ] );

        $accountSummary = [];
        $totalOpening = 0;
        $totalReceived = 0;
        $totalChange = 0;
        $totalCashIn = 0;
        $totalCashOut = 0;
        $totalRefund = 0;

        foreach ( $accountIds as $accountId ) {
            $opening = (float) ( $openingBalances->get( $accountId )[ 'balance' ] ?? 0 );
            $received = (float) $history->where( 'action', RegisterHistory::ACTION_ORDER_PAYMENT )
                ->where( 'account_id', $accountId )->sum( 'value' );
            $change = (float) $history->where( 'action', RegisterHistory::ACTION_ORDER_CHANGE )
                ->where( 'account_id', $accountId )->sum( 'value' );
            $cashIn = (float) $history->where( 'action', RegisterHistory::ACTION_CASHING )
                ->where( 'account_id', $accountId )->sum( 'value' );
            $cashOut = (float) $history->where( 'action', RegisterHistory::ACTION_CASHOUT )
                ->where( 'account_id', $accountId )->sum( 'value' );
            $refund = (float) $history->where( 'action', RegisterHistory::ACTION_REFUND )
                ->where( 'account_id', $accountId )->sum( 'value' );

            $totalOpening += $opening;
            $totalReceived += $received;
            $totalChange += $change;
            $totalCashIn += $cashIn;
            $totalCashOut += $cashOut;
            $totalRefund += $refund;

            $accountSummary[] = [
                'id' => $accountId,
                'name' => $accounts->get( $accountId )?->name ?: "#{$accountId}",
                'opening_balance' => round( $opening, 2 ),
                'received' => round( $received, 2 ),
                'change' => round( $change, 2 ),
                'cash_in' => round( $cashIn, 2 ),
                'cash_out' => round( $cashOut, 2 ),
                'refund' => round( $refund, 2 ),
                'on_hand' => round( $opening + $received - $change + $cashIn - $cashOut - $refund, 2 ),
            ];
        }

        $lastClosing = $history->where( 'action', RegisterHistory::ACTION_CLOSING )->sortByDesc( 'id' )->first();

        if ( $register->status !== Register::STATUS_OPENED && $lastClosing instanceof RegisterHistory && ! empty( $lastClosing->account_balances ) ) {
            $closingBalances = collect( $lastClosing->account_balances )->keyBy( 'id' );

            foreach ( $accountSummary as &$entry ) {
                if ( $closingBalances->has( $entry[ 'id' ] ) ) {
                    $entry[ 'on_hand' ] = round( (float) $closingBalances->get( $entry[ 'id' ] )[ 'balance' ], 2 );
                }
            }
            unset( $entry );
        }

        $totalOnHand = round( collect( $accountSummary )->sum( 'on_hand' ), 2 );
        $currentAccountBalances = array_map( fn( $entry ) => [
            'id' => $entry[ 'id' ],
            'name' => $entry[ 'name' ],
            'balance' => $entry[ 'on_hand' ],
        ], $accountSummary );

        $totalIn = (float) $history->whereIn( 'action', [
            RegisterHistory::ACTION_OPENING,
            RegisterHistory::ACTION_ORDER_PAYMENT,
            RegisterHistory::ACTION_CASHING,
            RegisterHistory::ACTION_ACCOUNT_PAY,
        ] )->sum( 'value' );

        $totalOut = (float) $history->whereIn( 'action', [
            RegisterHistory::ACTION_ORDER_CHANGE,
            RegisterHistory::ACTION_REFUND,
            RegisterHistory::ACTION_CASHOUT,
            RegisterHistory::ACTION_DELETE,
            RegisterHistory::ACTION_ORDER_VOUCHER,
            RegisterHistory::ACTION_ACCOUNT_CHANGE,
        ] )->sum( 'value' );

        $summary = [
            [
                'label' => __( 'Initial Balance' ),
                'value' => round( (float) $lastOpening->value, 2 ),
                'color' => 'info',
            ],
        ];

        foreach ( $accountSummary as $entry ) {
            if ( $entry[ 'received' ] > 0 ) {
                $summary[] = [
                    'label' => sprintf( __( 'Total %s' ), $entry[ 'name' ] ),
                    'value' => $entry[ 'received' ],
                    'color' => 'success',
                ];
            }

            if ( $entry[ 'change' ] > 0 ) {
                $summary[] = [
                    'label' => sprintf( __( 'Change %s' ), $entry[ 'name' ] ),
                    'value' => $entry[ 'change' ],
                    'color' => 'warning',
                ];
            }
        }

        $summary[] = [
            'label' => __( 'Total Change' ),
            'value' => round( $totalChange, 2 ),
            'color' => 'warning',
        ];
        $summary[] = [
            'label' => __( 'On Hand' ),
            'value' => $totalOnHand,
            'color' => 'info',
        ];

        return [
            'history' => $rows,
            'summary' => $summary,
            'account_summary' => $accountSummary,
            'current_account_balances' => $currentAccountBalances,
            'total_in' => round( $totalIn, 2 ),
            'total_out' => round( $totalOut, 2 ),
            'sales_amount' => $salesAmount,
            'order_count' => $sessionOrders->count(),
            'is_read_only' => $register->status !== Register::STATUS_OPENED,
        ];
    }

    private function getHistoryActionLabel( RegisterHistory $history ): string
    {
        return match ( $history->action ) {
            RegisterHistory::ACTION_OPENING => __( 'Opening' ),
            RegisterHistory::ACTION_CLOSING => __( 'Closing' ),
            RegisterHistory::ACTION_CASHING => __( 'Cash In' ),
            RegisterHistory::ACTION_CASHOUT => __( 'Cash Out' ),
            RegisterHistory::ACTION_ORDER_PAYMENT => __( 'Payment' ),
            RegisterHistory::ACTION_ORDER_CHANGE => __( 'Change' ),
            RegisterHistory::ACTION_REFUND => __( 'Refund' ),
            default => $history->label ?: $history->action,
        };
    }

    /**
     * returns the cahs register instance
     *
     * @return string
     */
    public function getRegisterHistory( Register $register )
    {
        return RegisterHistoryCrud::table( [
            'title' => sprintf( __( 'Register History For : %s' ), $register->name ),
            'queryParams' => [
                'register_id' => $register->id,
            ],
        ] );
    }

    public function getRegisterZReport( Register $register )
    {
        $data = $this->registersService->getZReport( $register );

        /**
         * @var mixed register
         * @var mixed opening
         * @var mixed closing
         * @var mixed histories
         * @var mixed orders
         * @var mixed openingBalance
         * @var mixed closingBalance
         * @var mixed difference
         * @var mixed totalGrossSales
         * @var mixed totalDiscount
         * @var mixed total
         * @var mixed unitProductCategories
         * @var mixed user
         */

        return View::make( 'pages.dashboard.orders.templates.z-report', (array) $data );
    }
}
