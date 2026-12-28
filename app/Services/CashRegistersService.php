<?php

namespace App\Services;

use App\Events\CashRegisterHistoryAfterAllDeletedEvent;
use App\Exceptions\NotAllowedException;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\PaymentType;
use App\Models\Register;
use App\Models\RegisterHistory;
use App\Models\TransactionAccount;
use App\Models\TransactionHistory;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class CashRegistersService
{
    const EVENT_ORDER_CHANGE = 'register_order_change';

    const EVENT_ORDER_OVERPAYMENT = 'register_order_overpayment';

    const EVENT_CASH_IN = 'register_cash_in';

    const EVENT_CASH_OUT = 'register_cash_out';

    const EVENT_OPENING_BALANCE = 'register_opening_balance';

    const EVENT_CLOSING_BALANCE = 'register_closing_balance';

    public function openRegister( Register $register, $amount, $description, ?array $accountBalances = null )
    {
        if ( $register->status !== Register::STATUS_CLOSED ) {
            throw new NotAllowedException(
                sprintf(
                    __( 'Unable to open "%s", as it\'s not closed.' ),
                    $register->name
                )
            );
        }

        $balances = [];

        foreach ( (array) $accountBalances as $accountId => $value ) {
            $value = round( (float) $value, 5 );

            if ( $accountId && $value > 0 ) {
                $balances[ (int) $accountId ] = $value;
            }
        }

        $total = $balances !== [] ? array_sum( $balances ) : (float) $amount;

        $register->status = Register::STATUS_OPENED;
        $register->used_by = Auth::id();
        $register->save();

        $registerHistory = new RegisterHistory;
        $registerHistory->register_id = $register->id;
        $registerHistory->store_id = $register->store_id;
        $registerHistory->action = RegisterHistory::ACTION_OPENING;
        $registerHistory->author_id = Auth::id();
        $registerHistory->description = $description;
        $registerHistory->balance_before = $register->balance;
        $registerHistory->value = $total;
        $registerHistory->balance_after = ns()->currency->define( $register->balance )->additionateBy( $total )->toFloat();
        $registerHistory->account_balances = $balances !== [] ? json_encode( $this->formatAccountBalances( $balances ) ) : null;
        $registerHistory->save();

        $journalService = app( AccountingJournalService::class );

        if ( $balances !== [] ) {
            foreach ( $balances as $accountId => $value ) {
                $account = TransactionAccount::find( $accountId );

                if ( ! $account instanceof TransactionAccount ) {
                    continue;
                }

                $journalService->postRegisterAccountMovement(
                    event: self::EVENT_OPENING_BALANCE,
                    sourceType: RegisterHistory::class,
                    sourceId: $registerHistory->id . ':' . $account->id,
                    name: sprintf( __( 'Opening Balance: %s' ), $register->name ),
                    account: $account,
                    amount: $value,
                    effect: 'increase',
                    authorId: Auth::id(),
                    triggerDate: $registerHistory->created_at,
                    sourceColumns: [ 'register_history_id' => $registerHistory->id ],
                );
            }
        } elseif ( $total > 0 ) {
            $defaultAccount = $this->getOpeningAccounts()->first()
                ?? TransactionAccount::query()->where( 'system_identifier', 'cash' )->first();

            if ( $defaultAccount instanceof TransactionAccount ) {
                $journalService->postRegisterAccountMovement(
                    event: self::EVENT_OPENING_BALANCE,
                    sourceType: RegisterHistory::class,
                    sourceId: $registerHistory->id . ':' . $defaultAccount->id,
                    name: sprintf( __( 'Opening Balance: %s' ), $register->name ),
                    account: $defaultAccount,
                    amount: $total,
                    effect: 'increase',
                    authorId: Auth::id(),
                    triggerDate: $registerHistory->created_at,
                    sourceColumns: [ 'register_history_id' => $registerHistory->id ],
                );
            }
        }

        return [
            'status' => 'success',
            'message' => __( 'The register has been successfully opened' ),
            'data' => [
                'register' => $register,
                'history' => $registerHistory,
            ],
        ];
    }

    public function closeRegister( Register $register, $amount, $description, ?array $accountBalances = null )
    {
        if ( $register->status !== Register::STATUS_OPENED ) {
            throw new NotAllowedException(
                sprintf(
                    __( 'Unable to open "%s" *, as it\'s not opened.' ),
                    $register->name
                )
            );
        }

        $balances = [];

        foreach ( (array) $accountBalances as $accountId => $value ) {
            $value = round( (float) $value, 5 );

            if ( $accountId && $value >= 0 ) {
                $balances[ (int) $accountId ] = $value;
            }
        }

        $hasAccountBalances = $balances !== [];
        $closingAmount = $hasAccountBalances ? array_sum( $balances ) : (float) $amount;
        $bookBalances = $hasAccountBalances
            ? collect( $this->getSessionAccountBalances( $register ) )->keyBy( 'id' )
            : collect();

        if ( ns()->currency->getRaw( $register->balance ) === ns()->currency->getRaw( $closingAmount ) ) {
            $diffType = 'unchanged';
        } else {
            $diffType = ns()->currency->getRaw( $register->balance ) < ns()->currency->getRaw( $closingAmount ) ? 'positive' : 'negative';
        }

        $registerHistory = new RegisterHistory;
        $registerHistory->register_id = $register->id;
        $registerHistory->store_id = $register->store_id;
        $registerHistory->action = RegisterHistory::ACTION_CLOSING;
        $registerHistory->transaction_type = $diffType;
        $registerHistory->balance_after = ns()->currency->define( $register->balance )->subtractBy( $closingAmount )->toFloat();
        $registerHistory->value = ns()->currency->define( $closingAmount )->toFloat();
        $registerHistory->balance_before = $register->balance;
        $registerHistory->author_id = Auth::id();
        $registerHistory->description = $description;
        $registerHistory->account_balances = $hasAccountBalances
            ? json_encode( $this->formatAccountBalances( $balances ) )
            : null;
        $registerHistory->save();

        if ( $hasAccountBalances ) {
            $journalService = app( AccountingJournalService::class );

            foreach ( $balances as $accountId => $counted ) {
                $account = TransactionAccount::find( $accountId );

                if ( ! $account instanceof TransactionAccount ) {
                    continue;
                }

                $book = (float) ( $bookBalances[ $accountId ][ 'balance' ] ?? 0 );
                $difference = round( $counted - $book, 5 );

                if ( abs( $difference ) < 0.00001 ) {
                    continue;
                }

                $journalService->postRegisterAccountMovement(
                    event: self::EVENT_CLOSING_BALANCE,
                    sourceType: RegisterHistory::class,
                    sourceId: $registerHistory->id . ':' . $account->id,
                    name: sprintf( __( 'Closing Balance: %s' ), $register->name ),
                    account: $account,
                    amount: abs( $difference ),
                    effect: $difference > 0 ? 'increase' : 'decrease',
                    authorId: Auth::id(),
                    triggerDate: $registerHistory->created_at,
                    sourceColumns: [ 'register_history_id' => $registerHistory->id ],
                );
            }
        }

        $register->status = Register::STATUS_CLOSED;
        $register->used_by = null;
        $register->balance = 0;
        $register->save();

        return [
            'status' => 'success',
            'message' => __( 'The register has been successfully closed' ),
            'data' => [
                'register' => $register,
                'history' => $registerHistory,
            ],
        ];
    }

    private function formatAccountBalances( array $balances ): array
    {
        $accounts = $this->getOpeningAccounts()->keyBy( 'id' );
        $result = [];

        foreach ( $accounts as $accountId => $account ) {
            if ( array_key_exists( (int) $accountId, $balances ) ) {
                $result[] = [
                    'id' => (int) $accountId,
                    'name' => $account->name,
                    'balance' => round( (float) $balances[ (int) $accountId ], 2 ),
                ];
            }
        }

        foreach ( $balances as $accountId => $value ) {
            if ( ! $accounts->has( (int) $accountId ) ) {
                $account = TransactionAccount::find( $accountId );

                $result[] = [
                    'id' => (int) $accountId,
                    'name' => $account?->name ?? "#{$accountId}",
                    'balance' => round( (float) $value, 2 ),
                ];
            }
        }

        return $result;
    }

    /**
     * Full handover detail for every past closing of the register.
     *
     * Everything is derived from existing RegisterHistory / Order / User records,
     * so no extra table or column is required.
     */
    public function getHandoverAccountBalances( Register $register ): array
    {
        $allHistory = RegisterHistory::where( 'register_id', $register->id )
            ->orderBy( 'id' )
            ->get();

        $closings = $allHistory
            ->where( 'action', RegisterHistory::ACTION_CLOSING )
            ->whereNotNull( 'account_balances' )
            ->sortByDesc( 'id' )
            ->take( 20 )
            ->values();

        if ( $closings->isEmpty() ) {
            return [];
        }

        $paymentTypes = PaymentType::query()->get()->keyBy( 'id' );
        $accounts = TransactionAccount::query()->get()->keyBy( 'id' );
        $defaultCashAccountId = (int) ( PaymentType::where( 'identifier', OrderPayment::PAYMENT_CASH )
            ->first()?->accounting_account_id ?? 0 );

        $authors = User::query()
            ->whereIn( 'id', $allHistory->pluck( 'author_id' )->filter()->unique()->all() )
            ->pluck( 'username', 'id' );

        $orders = Order::query()
            ->where( 'register_id', $register->id )
            ->whereNotNull( 'created_at' )
            ->get( [ 'id', 'created_at', 'total', 'payment_status' ] );

        return $closings
            ->map( function ( RegisterHistory $closing ) use (
                $register, $allHistory, $paymentTypes, $accounts, $defaultCashAccountId, $authors, $orders
            ): array {
                $opening = $allHistory
                    ->where( 'action', RegisterHistory::ACTION_OPENING )
                    ->where( 'id', '<', $closing->id )
                    ->sortByDesc( 'id' )
                    ->first();

                $sessionOrders = $orders->filter( fn( $order ) => $opening instanceof RegisterHistory
                    && $order->created_at >= $opening->created_at
                    && $order->created_at <= $closing->created_at );
                $sessionOrderIds = $sessionOrders->pluck( 'id' )->all();

                /**
                 * Order payment/change rows are written by the queue worker and can
                 * therefore receive an id after the closing row. Match them by the
                 * order's created_at so late-posted movements still belong to the
                 * correct handover session.
                 */
                $sessionRows = $allHistory
                    ->filter( fn( $row ) => ! in_array( $row->action, [ RegisterHistory::ACTION_OPENING, RegisterHistory::ACTION_CLOSING ], true )
                        && (
                            ( $row->id >= ( $opening?->id ?? 0 ) && $row->id <= $closing->id )
                            || ( $row->action !== RegisterHistory::ACTION_REFUND
                                && $row->order_id && in_array( (int) $row->order_id, $sessionOrderIds, true ) )
                        ) )
                    ->values();

                $openingBalances = collect( json_decode( $opening?->account_balances ?: '[]', true ) ?: [] )
                    ->keyBy( 'id' );
                $countedBalances = collect( json_decode( $closing->account_balances ?: '[]', true ) ?: [] )
                    ->keyBy( 'id' );

                /**
                 * Resolve the account for every movement using the same mapping as
                 * getSessionHistory(): explicit account_id, then payment type's
                 * accounting account, then the default cash account for cash
                 * in/out/refund. This covers all payment methods, not only cash.
                 */
                $rowAccounts = [];

                foreach ( $sessionRows as $row ) {
                    $accountId = (int) $row->account_id;

                    if ( ! $accountId && $row->payment_type_id ) {
                        $accountId = (int) ( $paymentTypes->get( (int) $row->payment_type_id )?->accounting_account_id ?? 0 );
                    }

                    if ( ! $accountId && in_array( $row->action, [
                        RegisterHistory::ACTION_CASHING,
                        RegisterHistory::ACTION_CASHOUT,
                        RegisterHistory::ACTION_REFUND,
                    ], true ) ) {
                        $accountId = $defaultCashAccountId;
                    }

                    $rowAccounts[ (int) $row->id ] = $accountId;
                }

                $accountIds = array_values( array_unique( array_map( 'intval', array_merge(
                    $openingBalances->keys()->all(),
                    $countedBalances->keys()->all(),
                    array_values( $rowAccounts )
                ) ) ) );

                $accountSummary = [];
                $expectedTotal = 0;
                $countedTotal = 0;

                foreach ( $accountIds as $accountId ) {
                    $openingBalance = (float) ( $openingBalances->get( $accountId )[ 'balance' ] ?? 0 );
                    $received = (float) $sessionRows->where( 'action', RegisterHistory::ACTION_ORDER_PAYMENT )
                        ->filter( fn( $row ) => ( $rowAccounts[ (int) $row->id ] ?? 0 ) === $accountId )
                        ->sum( 'value' );
                    $change = (float) $sessionRows->where( 'action', RegisterHistory::ACTION_ORDER_CHANGE )
                        ->filter( fn( $row ) => ( $rowAccounts[ (int) $row->id ] ?? 0 ) === $accountId )
                        ->sum( 'value' );
                    $cashIn = (float) $sessionRows->where( 'action', RegisterHistory::ACTION_CASHING )
                        ->filter( fn( $row ) => ( $rowAccounts[ (int) $row->id ] ?? 0 ) === $accountId )
                        ->sum( 'value' );
                    $cashOut = (float) $sessionRows->where( 'action', RegisterHistory::ACTION_CASHOUT )
                        ->filter( fn( $row ) => ( $rowAccounts[ (int) $row->id ] ?? 0 ) === $accountId )
                        ->sum( 'value' );
                    $refund = (float) $sessionRows->where( 'action', RegisterHistory::ACTION_REFUND )
                        ->filter( fn( $row ) => ( $rowAccounts[ (int) $row->id ] ?? 0 ) === $accountId )
                        ->sum( 'value' );

                    /**
                     * Difference口径: expected = opening + received - change + cashIn - cashOut - refund;
                     * difference = counted - expected (positive = surplus, negative = shortage).
                     */
                    $expected = round( $openingBalance + $received - $change + $cashIn - $cashOut - $refund, 2 );
                    $counted = round( (float) ( $countedBalances->get( $accountId )[ 'balance' ] ?? 0 ), 2 );
                    $difference = round( $counted - $expected, 2 );

                    $expectedTotal += $expected;
                    $countedTotal += $counted;

                    $accountSummary[] = [
                        'id' => $accountId,
                        'name' => $accounts->get( $accountId )?->name
                            ?? ( $countedBalances->get( $accountId )[ 'name' ] ?? "#{$accountId}" ),
                        'opening_balance' => round( $openingBalance, 2 ),
                        'received' => round( $received, 2 ),
                        'change' => round( $change, 2 ),
                        'cash_in' => round( $cashIn, 2 ),
                        'cash_out' => round( $cashOut, 2 ),
                        'refund' => round( $refund, 2 ),
                        'expected' => $expected,
                        'counted' => $counted,
                        'difference' => $difference,
                    ];
                }

                $countedAccounts = $countedBalances->values()->all();
                $openingAccounts = $openingBalances->values()->all();

                return [
                    'id' => $closing->id,
                    'register_name' => $register->name,
                    'created_at' => $closing->created_at,
                    'author_id' => $closing->author_id,
                    'author_name' => $authors[ $closing->author_id ] ?? null,
                    'description' => $closing->description,
                    'value' => (float) $closing->value,
                    'accounts' => $countedAccounts,
                    'opening' => [
                        'id' => $opening?->id,
                        'created_at' => $opening?->created_at,
                        'author_id' => $opening?->author_id,
                        'author_name' => $opening ? ( $authors[ $opening->author_id ] ?? null ) : null,
                        'description' => $opening?->description,
                        'value' => (float) ( $opening?->value ?? 0 ),
                        'accounts' => $openingAccounts,
                    ],
                    'closing' => [
                        'id' => $closing->id,
                        'created_at' => $closing->created_at,
                        'author_id' => $closing->author_id,
                        'author_name' => $authors[ $closing->author_id ] ?? null,
                        'description' => $closing->description,
                        'value' => (float) $closing->value,
                        'accounts' => $countedAccounts,
                    ],
                    'order_count' => $sessionOrders->count(),
                    'sales_amount' => round( (float) $sessionOrders->where( 'payment_status', Order::PAYMENT_PAID )->sum( 'total' ), 2 ),
                    'expected_total' => round( $expectedTotal, 2 ),
                    'counted_total' => round( $countedTotal, 2 ),
                    'difference_total' => round( $countedTotal - $expectedTotal, 2 ),
                    'account_summary' => $accountSummary,
                ];
            } )
            ->all();
    }

    public function cashIng( Register $register, float $amount, ?string $description, ?int $accountId = null ): array
    {
        if ( $register->status !== Register::STATUS_OPENED ) {
            throw new NotAllowedException(
                sprintf(
                    __( 'Unable to cashing on "%s" *, as it\'s not opened.' ),
                    $register->name
                )
            );
        }

        if ( $amount <= 0 ) {
            throw new NotAllowedException( __( 'The provided amount is not allowed. The amount should be greater than "0". ' ) );
        }

        $account = $this->resolveRegisterAccount( $accountId );

        $registerHistory = new RegisterHistory;
        $registerHistory->register_id = $register->id;
        $registerHistory->store_id = $register->store_id;
        $registerHistory->action = RegisterHistory::ACTION_CASHING;
        $registerHistory->author_id = Auth::id();
        $registerHistory->description = $description;
        $registerHistory->account_id = $account?->id;
        $registerHistory->balance_before = $register->balance;
        $registerHistory->value = ns()->currency->define( $amount )->toFloat();
        $registerHistory->balance_after = ns()->currency->define( $register->balance )->additionateBy( $amount )->toFloat();
        $registerHistory->save();

        if ( $account instanceof TransactionAccount ) {
            app( AccountingJournalService::class )->postRegisterAccountMovement(
                event: self::EVENT_CASH_IN,
                sourceType: RegisterHistory::class,
                sourceId: $registerHistory->id,
                name: sprintf( __( 'Cash In: %s' ), $register->name ),
                account: $account,
                amount: (float) $registerHistory->value,
                effect: 'increase',
                authorId: Auth::id(),
                triggerDate: $registerHistory->created_at,
                sourceColumns: [ 'register_history_id' => $registerHistory->id ],
            );
        }

        return [
            'status' => 'success',
            'message' => __( 'The cash has successfully been stored' ),
            'data' => [
                'register' => $register,
                'history' => $registerHistory,
            ],
        ];
    }

    public function saveOrderPayment( OrderPayment $orderPayment )
    {
        $register = Register::find( $orderPayment->order->register_id );

        if ( ! $register instanceof Register ) {
            return [
                'status' => 'info',
                'message' => __( 'We can\'t attach a payment to a register as it\'s reference is not provided.' ),
            ];
        }

        $cashRegisterHistory = RegisterHistory::where( 'payment_id', $orderPayment->id )->first();

        /**
         * if the cash register history doesn't exists
         * then we'll create it for the payment.
         */
        if ( ! $cashRegisterHistory instanceof RegisterHistory ) {
            $cashRegisterHistory = new RegisterHistory;
            $cashRegisterHistory->register_id = $orderPayment->order->register_id;
            $cashRegisterHistory->store_id = $orderPayment->order->store_id ?? $register->store_id;
            $cashRegisterHistory->payment_id = $orderPayment->id;
            $cashRegisterHistory->payment_type_id = $orderPayment->type->id;
            $cashRegisterHistory->account_id = $orderPayment->type->accounting_account_id;
            $cashRegisterHistory->order_id = $orderPayment->order_id;
            $cashRegisterHistory->action = RegisterHistory::ACTION_ORDER_PAYMENT;
            $cashRegisterHistory->author_id = $orderPayment->order->author_id;
            $cashRegisterHistory->balance_before = $register->balance;
            $cashRegisterHistory->value = ns()->currency->define( $orderPayment->value )->toFloat();
            $cashRegisterHistory->balance_after = ns()->currency->define( $register->balance )->additionateBy( $orderPayment->value )->toFloat();
            $cashRegisterHistory->save();

            return [
                'status' => 'success',
                'message' => __( 'The cash register history has been successfully updated' ),
                'data' => [
                    'register' => $register,
                    'history' => $cashRegisterHistory,
                ],
            ];
        }

        return [
            'status' => 'success',
            'message' => __( 'The cash register history has already been recorded' ),
            'data' => [
                'register' => $register,
                'history' => $cashRegisterHistory,
            ],
        ];
    }

    public function deleteRegisterHistoryUsingOrder( $order )
    {
        $deletedRecord = RegisterHistory::where( 'order_id', $order->id )->delete();

        /**
         * The order that is being deleted might have not been created
         * within a cash register. Therefore, there is no need to dispatch CashRegisterHistoryAfterAllDeletedEvent as
         * the delete transaction failed above.
         */
        if ( $deletedRecord ) {
            CashRegisterHistoryAfterAllDeletedEvent::dispatch( Register::find( $order->register_id ) );
        }

        return [
            'status' => 'success',
            'message' => __( 'The register history has been successfully deleted' ),
            'data' => [
                'order' => $order,
            ],
        ];
    }

    public function cashOut( Register $register, float $amount, ?string $description, ?int $accountId = null ): array
    {
        if ( $register->status !== Register::STATUS_OPENED ) {
            throw new NotAllowedException(
                sprintf(
                    __( 'Unable to cashout on "%s", as it\'s not opened.' ),
                    $register->name
                )
            );
        }

        if ( $register->balance - $amount < 0 ) {
            throw new NotAllowedException(
                sprintf(
                    __( 'Not enough fund to cash out.' ),
                    $register->name
                )
            );
        }

        if ( $amount <= 0 ) {
            throw new NotAllowedException( __( 'The provided amount is not allowed. The amount should be greater than "0". ' ) );
        }

        $account = $this->resolveRegisterAccount( $accountId );

        $registerHistory = new RegisterHistory;
        $registerHistory->register_id = $register->id;
        $registerHistory->store_id = $register->store_id;
        $registerHistory->action = RegisterHistory::ACTION_CASHOUT;
        $registerHistory->author_id = Auth::id();
        $registerHistory->description = $description;
        $registerHistory->account_id = $account?->id;
        $registerHistory->balance_before = ns()->currency->define( $register->balance )->toFloat();
        $registerHistory->value = ns()->currency->define( $amount )->toFloat();
        $registerHistory->balance_after = ns()->currency->define( $register->balance )->subtractBy( $amount )->toFloat();
        $registerHistory->save();

        if ( $account instanceof TransactionAccount ) {
            app( AccountingJournalService::class )->postRegisterAccountMovement(
                event: self::EVENT_CASH_OUT,
                sourceType: RegisterHistory::class,
                sourceId: $registerHistory->id,
                name: sprintf( __( 'Cash Out: %s' ), $register->name ),
                account: $account,
                amount: (float) $registerHistory->value,
                effect: 'decrease',
                authorId: Auth::id(),
                triggerDate: $registerHistory->created_at,
                sourceColumns: [ 'register_history_id' => $registerHistory->id ],
            );
        }

        return [
            'status' => 'success',
            'message' => __( 'The cash has successfully been disbursed.' ),
            'data' => [
                'register' => $register,
                'history' => $registerHistory,
            ],
        ];
    }

    /**
     * Will update the cash register balance using the
     * register history model.
     */
    public function updateRegisterBalance( RegisterHistory $registerHistory )
    {
        $register = Register::find( $registerHistory->register_id );

        if ( $register instanceof Register && $register->status === Register::STATUS_OPENED ) {
            if ( in_array( $registerHistory->action, RegisterHistory::IN_ACTIONS ) ) {
                $register->balance += $registerHistory->value;
            } elseif ( in_array( $registerHistory->action, RegisterHistory::OUT_ACTIONS ) ) {
                $register->balance -= $registerHistory->value;
            }

            $register->save();
        }
    }

    /**
     * This will refresh the cash register
     * using all the in actions and out actions
     * that has been created after the last opening action.
     */
    public function refreshCashRegister( Register $cashRegister )
    {
        /**
         * if the cash register is closed then we'll
         * skip the process.
         */
        if ( $cashRegister->status === Register::STATUS_CLOSED ) {
            return [
                'status' => 'failed',
                'message' => __( 'Unable to refresh a cash register if it\'s not opened.' ),
            ];
        }

        /**
         * We need to pull the last opening action
         * as it's using the creation date we'll pull total in and out actions
         */
        $lastOpeningAction = RegisterHistory::where( 'register_id', $cashRegister->id )
            ->where( 'action', RegisterHistory::ACTION_OPENING )
            ->orderBy( 'id', 'desc' )
            ->first();

        $totalInActions = RegisterHistory::whereIn(
            'action', RegisterHistory::IN_ACTIONS
        )
            ->where( 'created_at', '>=', $lastOpeningAction->created_at )
            ->where( 'register_id', $cashRegister->id )->sum( 'value' );

        $totalOutActions = RegisterHistory::whereIn(
            'action', RegisterHistory::OUT_ACTIONS
        )
            ->where( 'created_at', '>=', $lastOpeningAction->created_at )
            ->where( 'register_id', $cashRegister->id )->sum( 'value' );

        $cashRegister->balance = ns()->currency->define( $totalInActions )->subtractBy( $totalOutActions )->toFloat();

        $cashRegister->save();

        return [
            'status' => 'success',
            'message' => __( 'The register has been successfully refreshed.' ),
        ];
    }

    /**
     * Record the order change using the cashier's selected change method
     * (cash, WeChat or Alipay), falling back to the configured default.
     */
    public function saveOrderChange( Order $order )
    {
        // If we might assume only paid orders are passed here,
        // we'll still need make sure to check the payment status
        if ( $order->payment_status == Order::PAYMENT_PAID && $order->change > 0 ) {
            $register = Register::find( $order->register_id );

            if ( $register instanceof Register ) {
                $changePaymentType = $this->resolveChangePaymentType( $order );
                $journalService = app( AccountingJournalService::class );
                [ $account, $incomingEffect ] = $journalService->paymentMapping( $changePaymentType?->identifier ?? OrderPayment::PAYMENT_CASH );
                $changeEffect = $journalService->invertEffect( $incomingEffect );
                $registerHistory = RegisterHistory::where( 'order_id', $order->id )
                    ->where( 'action', RegisterHistory::ACTION_ORDER_CHANGE )
                    ->firstOrNew();

                $registerHistory->payment_type_id = $changePaymentType->id;
                $registerHistory->account_id = $account->id;
                $registerHistory->register_id = $register->id;
                $registerHistory->store_id = $order->store_id ?? $register->store_id;
                $registerHistory->order_id = $order->id;
                $registerHistory->action = RegisterHistory::ACTION_ORDER_CHANGE;
                $registerHistory->author_id = $order->author_id;
                $registerHistory->description = __( 'Change' ) . ': ' . ( $changePaymentType->label ?? __( 'Cash' ) );
                $registerHistory->balance_before = $register->balance;
                $registerHistory->value = ns()->currency->define( $order->change )->toFloat();
                $registerHistory->balance_after = ns()->currency->define( $register->balance )->subtractBy( $order->change )->toFloat();
                $registerHistory->save();

                $journalService->postRegisterAccountMovement(
                    event: self::EVENT_ORDER_CHANGE,
                    sourceType: RegisterHistory::class,
                    sourceId: $registerHistory->id,
                    name: $registerHistory->description,
                    account: $account,
                    amount: (float) $registerHistory->value,
                    effect: $changeEffect,
                    authorId: $order->author_id,
                    triggerDate: $registerHistory->created_at,
                    sourceColumns: [
                        'register_history_id' => $registerHistory->id,
                        'order_id' => $order->id,
                    ],
                );

                /**
                 * The general ledger caps each posted payment to the order total to
                 * keep accounts receivable balanced. Cash collected above that total
                 * and handed back as change still passed through the till of the
                 * payment method that collected it, so post the excess against that
                 * account (balanced with the clearing account).
                 */
                $overpayment = round( (float) $order->tendered - (float) $order->total, 5 );
                $lastPayment = $order->payments->sortByDesc( 'id' )->first();

                if ( $overpayment > 0 && $lastPayment instanceof OrderPayment ) {
                    [ $paymentAccount, $paymentIncomingEffect ] = $journalService->paymentMapping( $lastPayment->identifier );

                    $journalService->postRegisterAccountMovement(
                        event: self::EVENT_ORDER_OVERPAYMENT,
                        sourceType: RegisterHistory::class,
                        sourceId: $registerHistory->id . ':overpayment',
                        name: __( 'Overpayment' ) . ': ' . ( $lastPayment->type?->label ?? $paymentAccount->name ),
                        account: $paymentAccount,
                        amount: $overpayment,
                        effect: $paymentIncomingEffect,
                        authorId: $order->author_id,
                        triggerDate: $registerHistory->created_at,
                        sourceColumns: [
                            'order_id' => $order->id,
                        ],
                    );
                }
            }
        }
    }

    /**
     * Ensure the three default register accounts (Cash, WeChat, Alipay)
     * exist and are linked to their matching payment types.
     */
    public function ensureDefaultRegisterAccounts(): void
    {
        $defaults = [
            'cash' => [ '现金', '1004', 'cash-payment' ],
            'wechat' => [ '微信', '1008', 'wechat-payment' ],
            'alipay' => [ '支付宝', '1009', 'alipay-payment' ],
        ];
        $accounts = [];

        foreach ( $defaults as $identifier => [ $name, $accountNumber, $paymentIdentifier ] ) {
            $account = TransactionAccount::where( 'system_identifier', $identifier )->first();

            if ( ! $account instanceof TransactionAccount ) {
                $account = new TransactionAccount;
                $account->name = $name;
                $account->account = $accountNumber;
                $account->category_identifier = 'assets';
                $account->system_identifier = $identifier;
                $account->author_id = Auth::id() ?: 1;
                $account->active = true;
                $account->save();
            }

            $accounts[ $identifier ] = $account;

            $paymentType = PaymentType::where( 'identifier', $paymentIdentifier )->first();

            if ( ! $paymentType instanceof PaymentType ) {
                $paymentType = new PaymentType;
                $paymentType->identifier = $paymentIdentifier;
                $paymentType->label = $name;
                $paymentType->active = true;
                $paymentType->author_id = Auth::id() ?: 1;
            }

            if ( (int) $paymentType->accounting_account_id !== (int) $account->id ) {
                $paymentType->accounting_account_id = $account->id;
                $paymentType->accounting_incoming_effect = 'increase';
                $paymentType->save();
            }
        }

        if ( ns()->option->get( 'ns_pos_registers_cash_accounts' ) === null ) {
            ns()->option->set( 'ns_pos_registers_cash_accounts', array_values( array_map(
                fn( TransactionAccount $account ): int => (int) $account->id,
                $accounts
            ) ) );
        }
    }

    /**
     * Active accounts that accept opening balances and are linked to an active payment type.
     */
    public function getOpeningAccounts()
    {
        $this->ensureDefaultRegisterAccounts();

        $configured = ns()->option->get( 'ns_pos_registers_cash_accounts', [] );

        if ( is_string( $configured ) ) {
            $configured = json_decode( $configured, true ) ?: [];
        }

        $query = TransactionAccount::query()->where( 'active', true );

        if ( ! empty( $configured ) ) {
            $query->whereIn( 'id', $configured );
        } else {
            $query->whereIn( 'system_identifier', [ 'cash', 'wechat', 'alipay' ] );
        }

        $linkedIds = PaymentType::query()
            ->where( 'active', true )
            ->whereNotNull( 'accounting_account_id' )
            ->pluck( 'accounting_account_id' )
            ->all();

        $accounts = $query->whereIn( 'id', $linkedIds )->orderBy( 'id' )->get();

        if ( $accounts->isEmpty() && empty( $configured ) ) {
            return TransactionAccount::query()
                ->where( 'active', true )
                ->whereIn( 'system_identifier', [ 'cash', 'bank' ] )
                ->orderBy( 'id' )
                ->get();
        }

        return $accounts;
    }

    /**
     * Accounts that can be selected for register cash in / cash out.
     * Configured from POS settings > Cash Registers > Cash Accounts.
     */
    public function getSelectableAccounts()
    {
        $accounts = $this->getOpeningAccounts();

        return $accounts->isNotEmpty()
            ? $accounts
            : TransactionAccount::query()->where( 'active', true )->where( 'category_identifier', 'assets' )->orderBy( 'id' )->get();
    }

    private function resolveRegisterAccount( ?int $accountId ): ?TransactionAccount
    {
        if ( $accountId ) {
            return TransactionAccount::where( 'active', true )->find( $accountId );
        }

        return $this->getSelectableAccounts()->first()
            ?? TransactionAccount::query()->where( 'system_identifier', 'cash' )->first();
    }

    private function resolveChangePaymentType( Order $order ): ?PaymentType
    {
        $allowed = [ 'cash-payment', 'wechat-payment', 'alipay-payment' ];
        $selectedId = $order->change_payment_type ?? ns()->option->get( 'ns_pos_registers_default_change_payment_type' );
        $paymentType = $selectedId ? PaymentType::find( $selectedId ) : null;

        if ( $paymentType instanceof PaymentType && in_array( $paymentType->identifier, $allowed ) ) {
            return $paymentType;
        }

        return PaymentType::where( 'identifier', 'cash-payment' )->first();
    }

    /**
     * returns human readable labels
     * for all register actions.
     *
     * @todo we should add a custom action label besed
     * on the order payment type.
     */
    public function getActionLabel( string $label ): string
    {
        switch ( $label ) {
            case RegisterHistory::ACTION_CASHING:
                return __( 'Cash In' );
                break;
            case RegisterHistory::ACTION_CASHOUT:
                return __( 'Cash Out' );
                break;
            case RegisterHistory::ACTION_ORDER_CHANGE:
                return __( 'Change On Cash' );
                break;
            case RegisterHistory::ACTION_ACCOUNT_CHANGE:
                return __( 'Change On Customer Account' );
                break;
            case RegisterHistory::ACTION_CLOSING:
                return __( 'Closing' );
                break;
            case RegisterHistory::ACTION_OPENING:
                return __( 'Opening' );
                break;
            case RegisterHistory::ACTION_REFUND:
                return __( 'Refund' );
                break;
            case RegisterHistory::ACTION_ORDER_PAYMENT:
                return __( 'Cash Payment' );
                break;
            default:
                return $label;
                break;
        }
    }

    /**
     * Returns the register status for human
     */
    public function getRegisterStatusLabel( string $label ): string
    {
        switch ( $label ) {
            case Register::STATUS_CLOSED:
                return __( 'Closed' );
                break;
            case Register::STATUS_DISABLED:
                return __( 'Disabled' );
                break;
            case Register::STATUS_INUSE:
                return __( 'In Use' );
                break;
            case Register::STATUS_OPENED:
                return __( 'Opened' );
                break;
            default:
                return $label;
                break;
        }
    }

    /**
     * Ledger-based balances of the register accounts for the current shift.
     *
     * @return array<int, array{id: int, name: string, balance: float}>
     */
    public function getSessionAccountBalances( Register $register ): array
    {
        $accounts = $this->getOpeningAccounts();

        if ( $accounts->isEmpty() ) {
            return [];
        }

        $lastOpening = RegisterHistory::where( 'register_id', $register->id )
            ->where( 'action', RegisterHistory::ACTION_OPENING )
            ->orderBy( 'id', 'desc' )
            ->first();

        if ( ! $lastOpening instanceof RegisterHistory ) {
            return $accounts->map( fn( TransactionAccount $account ): array => [
                'id' => $account->id,
                'name' => $account->name,
                'balance' => 0.0,
            ] )->all();
        }

        $histories = RegisterHistory::where( 'register_id', $register->id )
            ->where( 'id', '>=', $lastOpening->id )
            ->get();

        $historyIds = $histories->pluck( 'id' )->all();
        $orderIds = $histories->whereNotNull( 'order_id' )->pluck( 'order_id' )->all();

        $lines = TransactionHistory::query()
            ->where( 'status', TransactionHistory::STATUS_ACTIVE )
            ->whereIn( 'transaction_account_id', $accounts->pluck( 'id' )->all() )
            ->where( function ( $query ) use ( $historyIds, $orderIds ) {
                $query->whereIn( 'register_history_id', $historyIds )
                    ->orWhereIn( 'order_id', $orderIds );
            } )
            ->get();

        $totals = [];

        foreach ( $lines as $line ) {
            $accountId = (int) $line->transaction_account_id;
            $amount = (float) $line->value * ( $line->operation === TransactionHistory::OPERATION_DEBIT ? 1 : -1 );
            $totals[ $accountId ] = ( $totals[ $accountId ] ?? 0 ) + $amount;
        }

        return $accounts->map( function ( TransactionAccount $account ) use ( $totals ): array {
            return [
                'id' => $account->id,
                'name' => $account->name,
                'balance' => round( $totals[ $account->id ] ?? 0, 2 ),
            ];
        } )->all();
    }

    /**
     * Update the register with various details.
     */
    public function getRegisterDetails( Register $register ): Register
    {
        $register->status_label = $this->getRegisterStatusLabel( $register->status );
        $register->opening_balance = 0;
        $register->total_sale_amount = 0;
        $register->account_balances = $this->getSessionAccountBalances( $register );

        if ( $register->status === Register::STATUS_OPENED ) {
            $history = $register->history()
                ->where( 'action', RegisterHistory::ACTION_OPENING )
                ->orderBy( 'id', 'desc' )->first();

            $register->opening_balance = $history->value;

            $register->total_sale_amount = Order::paid()
                ->where( 'register_id', $register->id )
                ->where( 'created_at', '>=', $history->created_at )
                ->sum( 'total' );
        }

        return $register;
    }

    private function diffInTime( $start, $end )
    {
        $startTime = Carbon::parse( $start );
        $endTime = Carbon::parse( $end );

        // Calculate the difference in total minutes
        $totalMinutes = $endTime->diffInMinutes( $startTime );

        // Calculate hours and minutes
        $hours = intdiv( $totalMinutes, 60 );
        $minutes = $totalMinutes % 60;

        // Format the result
        $formattedTime = sprintf( '%d:%02d', $hours, $minutes );

        return $formattedTime;
    }

    public function getZReport( Register $register )
    {
        $opening = RegisterHistory::where( 'register_id', $register->id )
            ->where( 'action', RegisterHistory::ACTION_OPENING )
            ->orderBy( 'id', 'desc' )
            ->first();

        $closing = RegisterHistory::where( 'register_id', $register->id )
            ->where( 'action', RegisterHistory::ACTION_CLOSING )
            ->where( 'id', '>', $opening->id )
            ->orderBy( 'id', 'desc' )
            ->first();

        $histories = RegisterHistory::where( 'register_id', $register->id )
            ->where( 'created_at', '>=', $opening->created_at )
            ->orderBy( 'id', 'desc' )
            ->get();

        $orders = Order::paid()
            ->with( 'products' )
            ->where( 'register_id', $register->id )
            ->whereBetween( 'created_at', [ $opening->created_at, $closing->created_at ?? now()->toDateTimeString() ] )
            ->get();

        $payments = OrderPayment::whereIn( 'order_id', $orders->pluck( 'id' ) )
            ->select( 'nexopos_payments_types.identifier', DB::raw( 'SUM(value) as total_amount' ), 'label' )
            ->groupBy( [ 'identifier', 'label' ] )
            ->join( 'nexopos_payments_types', 'nexopos_payments_types.identifier', '=', 'nexopos_orders_payments.identifier' )
            ->get();

        $totalCashPayment = OrderPayment::whereIn( 'order_id', $orders->pluck( 'id' ) )
            ->where( 'identifier', OrderPayment::PAYMENT_CASH )
            ->sum( 'value' );

        $totalChange = $orders->sum( 'change' );
        $cashOnHand = ns()->currency->define( $opening->value )
            ->additionateBy( $totalCashPayment )
            ->subtractBy( $totalChange )
            ->toFloat();

        $openedOn = ns()->date->getFormatted( $opening->created_at );
        $closedOn = $closing ? ns()->date->getFormatted( $closing->created_at ) : __( 'Session Ongoing' );

        $openingBalance = ns()->currency->define( $opening->value );
        $closingBalance = ns()->currency->define( $closing->value ?? 0 );

        $rawTotalSales = $orders->sum( 'total' );
        $rawTotalShippings = $orders->sum( 'shipping' );
        $rawTotalDiscounts = $orders->sum( 'discount' );
        $rawTotalGrossSales = $orders->sum( 'subtotal' );
        $rawTotalTaxes = $orders->sum( 'tax_value' );

        $totalDiscounts = ns()->currency->define( $rawTotalDiscounts );
        $totalSales = ns()->currency->define( $rawTotalSales );
        $totalGrossSales = ns()->currency->define( $rawTotalGrossSales );
        $totalShippings = ns()->currency->define( $rawTotalShippings );
        $totalTaxes = ns()->currency->define( $rawTotalTaxes );

        $sessionDuration = $this->diffInTime(
            $closing->created_at ?? now()->toDateTimeString(),
            $opening->created_at,
        );

        $difference = ns()->currency->define( $closing->value ?? 0 )
            ->subtractBy(
                ns()->currency
                    ->define( $opening->value )
                    ->additionateBy( $rawTotalSales )
                    ->additionateBy( $rawTotalShippings )
                    ->subtractBy( $rawTotalDiscounts )
                    ->toFloat()
            )
            ->toFloat();

        $categories = [];
        $products = [];

        $orders->each( function ( $order ) use ( &$categories, &$products ) {
            return $order->products->each( function ( $item ) use ( &$categories, &$products ) {
                if ( ! isset( $categories[ $item->product->category->name ] ) ) {
                    $categories[ $item->product->category->id ] = [
                        'name' => $item->product->category->name,
                        'quantity' => 0,
                    ];
                }

                $categories[ $item->product->category->id ][ 'quantity' ] += $item->quantity;

                $productId = $item->product->id;

                if ( ! isset( $products[$productId] ) ) {
                    $products[$productId] = [
                        'name' => $item->product->name,
                        'total_price' => 0,
                        'quantity' => 0,
                        'tax_value' => 0,
                        'discount' => 0,
                    ];
                }

                $products[$productId]['total_price'] += $item->total_price;
                $products[$productId]['quantity'] += $item->quantity;
                $products[$productId]['tax_value'] += $item->tax_value;
                $products[$productId]['discount'] += $item->discount;
            } );
        } );

        $user = User::find( $opening->author_id );
        $cashier = $user->first_name . ' ' . $user->last_name . '(' . $user->username . ')';

        return (object) compact(
            'register',
            'opening',
            'closing',
            'openedOn',
            'closedOn',
            'histories',
            'orders',
            'openingBalance',
            'closingBalance',
            'difference',
            'totalGrossSales',
            'totalDiscounts',
            'totalShippings',
            'totalTaxes',
            'totalSales',
            'categories',
            'cashier',
            'sessionDuration',
            'payments',
            'cashOnHand',
            'products',
            'user'
        );
    }
}
