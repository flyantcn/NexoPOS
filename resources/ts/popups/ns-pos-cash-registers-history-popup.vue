<template>
    <div class="ns-box shadow-lg w-95vw md:w-[66.67vw] lg:w-half max-h-[92vh] flex flex-col overflow-hidden">
        <div id="header" class="p-2 flex justify-between items-center ns-box-header shrink-0">
            <h3 class="font-bold flex items-center gap-2">
                <span>{{ __( 'Register History' ) }}</span>
                <span v-if="isReadOnly" class="text-xs font-semibold rounded-full border border-pos-button-edge px-2 py-0.5 text-font">{{ __( 'Read Only' ) }}</span>
            </h3>
            <div>
                <ns-close-button @click="closePopup"></ns-close-button>
            </div>
        </div>
        <div class="flex-1 min-h-0 overflow-y-auto">
        <div id="session-metrics" class="grid grid-cols-1 sm:grid-cols-3 w-full ns-box-body">
            <div class="bg-success-secondary text-white font-bold p-3">
                <div class="text-xs font-semibold uppercase opacity-90">{{ __( 'Session Income' ) }}<span v-if="sessionOrderCount > 0" class="ml-1 opacity-90">({{ sessionOrderCount }})</span></div>
                <div class="text-2xl"><ns-pos-amount :value="salesAmount" compact /></div>
            </div>
            <div class="bg-info-secondary text-white font-bold p-3">
                <div class="text-xs font-semibold uppercase opacity-90">{{ __( 'Session Account Total Balance' ) }}</div>
                <div class="text-2xl"><ns-pos-amount :value="totalOnHand" compact /></div>
            </div>
            <div class="bg-error-secondary text-white font-bold p-3">
                <div class="text-xs font-semibold uppercase opacity-90">{{ __( 'Session Expense' ) }}</div>
                <div class="text-2xl"><ns-pos-amount :value="totalOut" compact /></div>
            </div>
        </div>
        <div id="current-account-balances" v-if="currentAccountBalances.length > 0" class="border-b border-box-edge px-3 py-2 elevation-surface">
            <div class="text-sm font-bold mb-2 flex items-center gap-1.5">
                <i class="las la-wallet"></i>
                <span>{{ isReadOnly ? __( 'Final Account Balances' ) : __( 'Current Account Balances' ) }}</span>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                <div v-for="account of currentAccountBalances" :key="account.id" class="rounded-lg border border-pos-button-edge px-3 py-2 flex justify-between items-center gap-2">
                    <span class="font-semibold">{{ account.name }}</span>
                    <span class="font-bold"><ns-pos-amount :value="account.balance" compact /></span>
                </div>
            </div>
        </div>
        <div id="history-details" class="flex flex-col overflow-y-auto h-72">
            <div v-for="history of historyRows" :key="history.id"
                :id="'history-row-' + history.action"
                class="flex border-b elevation-surface px-2 py-1.5 gap-2 items-start"
                :class="historyClass( history )">
                <div class="flex-auto min-w-0">
                    <div class="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-sm">
                        <span class="font-bold">{{ history.action_label }}</span>
                        <span v-if="history.account_name" class="text-xs rounded border border-pos-button-edge px-1.5 py-0.5">{{ history.account_name }}</span>
                        <span v-if="history.order_code" class="text-xs text-font">{{ __( 'Order' ) }} {{ history.order_code }}</span>
                    </div>
                    <div class="text-xs text-font truncate">{{ history.label }}</div>
                    <div v-if="history.description" class="text-xs text-font truncate">{{ history.description }}</div>
                    <div v-if="history.account_balances && history.account_balances.length" class="flex flex-wrap gap-1 mt-1">
                        <span v-for="account of history.account_balances" :key="account.id" class="text-xs rounded border border-pos-button-edge px-1.5 py-0.5">
                            {{ account.name }}: <ns-pos-amount :value="account.balance" compact />
                        </span>
                    </div>
                </div>
                <div class="text-right flex flex-col items-end shrink-0">
                    <div class="font-bold"><ns-pos-amount :value="history.value" /></div>
                    <div class="text-xs text-font">{{ formatTime( history.created_at ) }}</div>
                </div>
            </div>
        </div>
        <div id="account-summary" class="summary border-t border-box-edge">
            <div class="px-3 py-1.5 text-sm font-bold border-b border-box-edge flex items-center gap-1.5">
                <i class="las la-chart-bar"></i>
                <span>{{ __( 'Account Summary' ) }}</span>
            </div>
            <div class="px-3 py-1.5 grid gap-1.5 max-h-44 overflow-y-auto">
                <div v-for="entry of accountSummary" :key="entry.id" class="rounded-lg border border-pos-button-edge elevation-surface px-2.5 py-1.5">
                    <div class="flex justify-between items-center text-sm font-bold">
                        <span>{{ entry.name }}</span>
                        <span>{{ __( 'On Hand' ) }}: <ns-pos-amount :value="entry.on_hand" compact /></span>
                    </div>
                    <div class="flex flex-wrap gap-x-2 gap-y-0.5 text-xs text-font mt-0.5">
                        <span>{{ __( 'Opening Balance' ) }}: <ns-pos-amount :value="entry.opening_balance" compact /></span>
                        <span>{{ __( 'Received Total' ) }}: <ns-pos-amount :value="entry.received" compact /></span>
                        <span>{{ __( 'Change Total' ) }}: <ns-pos-amount :value="entry.change" compact /></span>
                        <span>{{ __( 'Cash In Total' ) }}: <ns-pos-amount :value="entry.cash_in" compact /></span>
                        <span>{{ __( 'Cash Out Total' ) }}: <ns-pos-amount :value="entry.cash_out" compact /></span>
                        <span v-if="entry.refund > 0">{{ __( 'Refund Total' ) }}: <ns-pos-amount :value="entry.refund" compact /></span>
                    </div>
                </div>
            </div>
            <div class="flex justify-between items-center px-3 py-2 bg-success-primary success font-bold text-lg border-t border-box-edge">
                <span>{{ __( 'Total On Hand' ) }}</span>
                <span><ns-pos-amount :value="totalOnHand" compact /></span>
            </div>
        </div>
        <div v-if="handovers.length > 0" id="handover-account-history" class="border-t border-box-edge px-3 py-2">
            <div class="text-sm font-bold mb-2 flex items-center gap-1.5">
                <i class="las la-wallet"></i>
                <span>{{ __( 'Handover Account Balances' ) }}</span>
            </div>
            <div class="grid gap-2 max-h-[28rem] overflow-y-auto">
                <div v-for="handover of handovers" :key="handover.id"
                    :id="'handover-row-' + handover.id"
                    class="rounded-lg border border-pos-button-edge elevation-surface overflow-hidden">
                    <div @click="toggleHandover( handover.id )"
                        class="flex justify-between items-center text-xs text-font p-2 cursor-pointer hoverable">
                        <div class="flex items-center gap-2">
                            <i class="las" :class="expandedHandoverId === handover.id ? 'la-chevron-down' : 'la-chevron-right'"></i>
                            <span>{{ __( 'Handover' ) }} #{{ handover.id }} · {{ formatTime( handover.created_at ) }}</span>
                        </div>
                        <div class="flex items-center gap-2">
                            <span class="font-bold text-sm"><ns-pos-amount :value="handover.value" compact /></span>
                            <span class="underline">{{ expandedHandoverId === handover.id ? __( 'Close' ) : __( 'Details' ) }}</span>
                        </div>
                    </div>
                    <div v-if="expandedHandoverId === handover.id"
                        :id="'handover-details-' + handover.id"
                        class="border-t border-box-edge px-2 py-2 text-xs">
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-2 mb-2">
                            <div class="rounded border border-pos-button-edge elevation-surface p-2">
                                <div class="font-bold mb-1 flex justify-between gap-2">
                                    <span>{{ __( 'Shift' ) }} #{{ handover.id }}</span>
                                    <span>{{ handover.register_name || register?.name }}</span>
                                </div>
                                <div class="text-font flex flex-wrap gap-x-2">
                                    <span>{{ __( 'Opened At' ) }}: {{ formatTime( handover.opening?.created_at ) }}</span>
                                    <span>{{ __( 'Opened By' ) }}: {{ handover.opening?.author_name || ( handover.opening?.author_id ? '#' + handover.opening.author_id : '—' ) }}</span>
                                </div>
                                <div class="flex flex-wrap gap-1 mt-1">
                                    <span v-for="account of handover.opening?.accounts || []" :key="account.id"
                                        class="rounded border border-pos-button-edge px-1.5 py-0.5">
                                        {{ account.name }}: <ns-pos-amount :value="account.balance" compact />
                                    </span>
                                </div>
                                <div class="font-bold mt-1">{{ __( 'Opening Total' ) }}: <ns-pos-amount :value="handover.opening?.value || 0" compact /></div>
                            </div>
                            <div class="rounded border border-pos-button-edge elevation-surface p-2">
                                <div class="font-bold mb-1">{{ __( 'Closed At' ) }}: {{ formatTime( handover.closing?.created_at || handover.created_at ) }}</div>
                                <div class="text-font">{{ __( 'Closed By' ) }}: {{ handover.closing?.author_name || handover.author_name || ( handover.author_id ? '#' + handover.author_id : '—' ) }}</div>
                                <div class="flex flex-wrap gap-1 mt-1">
                                    <span v-for="account of handover.closing?.accounts || handover.accounts || []" :key="account.id"
                                        class="rounded border border-pos-button-edge px-1.5 py-0.5">
                                        {{ account.name }}: <ns-pos-amount :value="account.balance" compact />
                                    </span>
                                </div>
                                <div class="font-bold mt-1">{{ __( 'Closing Total' ) }}: <ns-pos-amount :value="handover.closing?.value ?? handover.value" compact /></div>
                            </div>
                        </div>
                        <div class="flex flex-wrap gap-x-3 gap-y-0.5 text-font mb-2">
                            <span>{{ __( 'Description' ) }}: {{ handover.description || '—' }}</span>
                            <span>{{ __( 'Orders Count' ) }}: {{ handover.order_count ?? 0 }}</span>
                            <span>{{ __( 'Sales Amount' ) }}: <ns-pos-amount :value="handover.sales_amount || 0" compact /></span>
                        </div>
                        <div class="rounded border px-2 py-1.5 mb-2 flex flex-wrap justify-between gap-2 font-bold"
                            :class="differenceClass( handover.difference_total )">
                            <span>{{ __( 'Difference Total' ) }} ({{ __( 'Counted Total' ) }} <ns-pos-amount :value="handover.counted_total ?? handover.value" compact /> − {{ __( 'Expected Total' ) }} <ns-pos-amount :value="handover.expected_total ?? 0" compact />)</span>
                            <span><ns-pos-amount :value="handover.difference_total ?? 0" compact /> · {{ differenceLabel( handover.difference_total ) }}</span>
                        </div>
                        <div class="font-bold mb-1 flex items-center gap-1.5">
                            <i class="las la-chart-bar"></i>
                            <span>{{ __( 'Per Account Details' ) }}</span>
                        </div>
                        <div class="grid gap-1">
                            <div v-for="entry of handover.account_summary || []" :key="entry.id"
                                class="rounded border border-pos-button-edge elevation-surface px-2 py-1.5">
                                <div class="flex justify-between items-center font-bold">
                                    <span>{{ entry.name }}</span>
                                    <span :class="differenceClass( entry.difference )">{{ __( 'Difference' ) }}: <ns-pos-amount :value="entry.difference" compact /></span>
                                </div>
                                <div class="flex flex-wrap gap-x-2 gap-y-0.5 text-font mt-0.5">
                                    <span>{{ __( 'Opening Balance' ) }}: <ns-pos-amount :value="entry.opening_balance" compact /></span>
                                    <span>+ {{ __( 'Received Total' ) }}: <ns-pos-amount :value="entry.received" compact /></span>
                                    <span>− {{ __( 'Change Total' ) }}: <ns-pos-amount :value="entry.change" compact /></span>
                                    <span>+ {{ __( 'Cash In Total' ) }}: <ns-pos-amount :value="entry.cash_in" compact /></span>
                                    <span>− {{ __( 'Cash Out Total' ) }}: <ns-pos-amount :value="entry.cash_out" compact /></span>
                                    <span>− {{ __( 'Refund Total' ) }}: <ns-pos-amount :value="entry.refund" compact /></span>
                                    <span>= {{ __( 'Expected' ) }}: <ns-pos-amount :value="entry.expected" compact /></span>
                                    <span>{{ __( 'Counted' ) }}: <ns-pos-amount :value="entry.counted" compact /></span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        </div>
        <div class="flex justify-between p-2 shrink-0">
            <div></div>
            <div>
                <ns-button @click="printZReport( )" type="info">{{ __( 'Print Z-Report' ) }}</ns-button>
            </div>
        </div>
    </div>
</template>
<script>
import popupResolver from '~/libraries/popup-resolver';
import { nsHttpClient } from '~/bootstrap';
import { __ } from '~/libraries/lang';
import { nsCurrency } from '~/filters/currency';

export default {
    props: [ 'popup', 'register' ],
    data() {
        return {
            totalIn: 0,
            totalOut: 0,
            salesAmount: 0,
            sessionOrderCount: 0,
            totalOnHand: 0,
            settings: null,
            settingsSubscription: null,
            cashRegisterReport: {},
            accountSummary: [],
            currentAccountBalances: [],
            handovers: [],
            expandedHandoverId: null,
        }
    },
    computed: {
        historyRows() {
            return Array.isArray( this.cashRegisterReport?.history ) ? this.cashRegisterReport.history : [];
        },
        isReadOnly() {
            return this.cashRegisterReport?.is_read_only === true
                || ( this.register && this.register.status !== 'opened' );
        },
    },
    mounted() {
        this.settingsSubscription   =   POS.settings.subscribe( settings => {
            this.settings   =   settings;
        });

        this.getHistory();
    },
    unmounted() {
        this.settingsSubscription.unsubscribe();
    },
    methods: {
        __,
        nsCurrency,
        popupResolver,

        closePopup() {
            this.popupResolver({
                status: 'success'
            });
        },

        printZReport() {
            POS.print.process( this.settings.register.id, 'z-report' );
        },

        historyClass( history ) {
            switch ( history.action ) {
                case 'register-order-payment':
                    return 'success';
                case 'register-order-change':
                    return 'warning';
                case 'register-order-overpayment':
                case 'register-close':
                case 'register-closing':
                    return 'info';
                case 'register-refund':
                case 'register-cash-out':
                    return 'error';
                default:
                    return '';
            }
        },

        formatTime( value ) {
            return String( value || '' ).replace( 'T', ' ' ).replace( /\.\d+Z$/, '' ).slice( 0, 19 );
        },

        toggleHandover( id ) {
            this.expandedHandoverId = this.expandedHandoverId === id ? null : id;
        },

        /**
         * Difference = counted - expected: zero is balanced (green),
         * negative is a shortage (red), positive is a surplus (orange).
         */
        differenceClass( value ) {
            const difference = Number( value ) || 0;

            if ( Math.abs( difference ) < 0.005 ) {
                return 'text-success-secondary border-success-secondary bg-success-primary/20';
            }

            if ( difference < 0 ) {
                return 'text-error-secondary border-error-secondary bg-error-primary/20';
            }

            return 'text-warning-tertiary border-warning-secondary bg-warning-primary/20';
        },

        differenceLabel( value ) {
            const difference = Number( value ) || 0;

            if ( Math.abs( difference ) < 0.005 ) {
                return __( 'Balanced' );
            }

            return difference < 0 ? __( 'Shortage' ) : __( 'Surplus' );
        },

        getHistory() {
            nsHttpClient.get( `/api/cash-registers/session-history/${this.settings.register.id}` )
                .subscribe({
                    next: cashRegisterReport  =>  {
                        this.cashRegisterReport      =   cashRegisterReport || {};
                        this.accountSummary          =   Array.isArray( this.cashRegisterReport.account_summary )
                            ? this.cashRegisterReport.account_summary : [];
                        this.currentAccountBalances  =   Array.isArray( this.cashRegisterReport.current_account_balances )
                            ? this.cashRegisterReport.current_account_balances : [];
                        this.totalIn        =   this.cashRegisterReport.total_in !== undefined
                            ? Number( this.cashRegisterReport.total_in )
                            : this.historyRows
                                .filter( history => [ 'register-opening', 'register-order-payment', 'register-cash-in' ].includes( history.action ) )
                                .map( history => parseFloat( history.value ) )
                                .reduce( ( before, after ) => before + after, 0 );
                        this.salesAmount     =   Number( this.cashRegisterReport.sales_amount ?? 0 );
                        this.sessionOrderCount = Number( this.cashRegisterReport.order_count ?? 0 );
                        this.totalOut        =   this.cashRegisterReport.total_out !== undefined
                            ? Number( this.cashRegisterReport.total_out )
                            : this.historyRows
                                .filter( history => [ 'register-order-change', 'register-refund', 'register-cash-out' ].includes( history.action ) )
                                .map( history => parseFloat( history.value ) )
                                .reduce( ( before, after ) => before + after, 0 );
                        this.totalOnHand     =   this.accountSummary.reduce( ( total, entry ) => total + ( Number( entry.on_hand ) || 0 ), 0 );
                    },
                    error: error => {
                        nsSnackBar.error( error?.message || __( 'An unexpected error occurred.' ) );
                    }
                });

            nsHttpClient.get( `/api/cash-registers/account-handovers/${this.settings.register.id}` )
                .subscribe({
                    next: handovers => {
                        this.handovers  =   Array.isArray( handovers ) ? handovers : [];
                    },
                    error: () => {}
                });
        }
    }
}
</script>
