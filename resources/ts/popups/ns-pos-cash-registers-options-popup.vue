<script>
import popupCloser from '~/libraries/popup-closer';
import nsPosCashRegistersActionPopupVue from './ns-pos-cash-registers-action-popup.vue';
import nsPosCashRegistersHistoryVue from './ns-pos-cash-registers-history-popup.vue';
import popupResolver from '~/libraries/popup-resolver';
import { __ } from '~/libraries/lang';
import { nsCurrency } from '~/filters/currency';
import { nsSnackBar } from '~/bootstrap';

export default {
    props: [ 'popup' ],
    mounted() {
        this.settingsSubscriber     =   POS.settings.subscribe( settings => {
            this.settings   =   settings;
        });

        this.popupCloser();

        this.loadRegisterSummary();
    },
    beforeDestroy() {
        this.settingsSubscriber.unsubscribe();
    },
    data() {
        return {
            settings: null,
            settingsSubscriber: null,
            register: {}
        }
    },
    computed: {
        isRegisterOpened() {
            return this.register.status === 'opened';
        },
        shiftStatusLabel() {
            if ( this.register.status === 'opened' ) {
                return __( 'Shift Opened' );
            }

            if ( this.register.status === 'disabled' ) {
                return __( 'Disabled' );
            }

            return __( 'Not Opened' );
        }
    },
    methods: {
        __,
        nsCurrency,
        popupResolver,
        popupCloser,

        hasUnsavedCart() {
            return typeof POS !== 'undefined' && POS.products && typeof POS.products.getValue === 'function'
                ? ( POS.products.getValue() || [] ).length > 0
                : false;
        },

        switchRegister() {
            if ( this.isRegisterOpened ) {
                return nsSnackBar.error( __( 'Please close the register before switching.' ) );
            }

            this.popupResolver({
                button: 'switch_register'
            });
        },

        logoutCashier() {
            if ( this.hasUnsavedCart() ) {
                return nsSnackBar.error( __( 'Please clear the cart before exiting the cashier.' ) );
            }

            if ( this.isRegisterOpened ) {
                return nsSnackBar.error( __( 'Please close the register before exiting the cashier.' ) );
            }

            document.location = '/sign-out';
        },

        loadRegisterSummary() {
            if ( this.settings.register === undefined ) {
                setTimeout( () => {
                    this.popup.close();
                }, 500 );
                
                return nsSnackBar.error( __( 'The register is not yet loaded.' ) );
            }

            nsHttpClient.get( `/api/cash-registers/${this.settings.register.id}` )
                .subscribe({
                    next: result => {
                        this.register   =   result;
                    },
                    error: error => {
                        nsSnackBar.error( error?.message || __( 'An unexpected error occurred.' ) );
                    }
                })
        },

        closePopup() {
            this.popupResolver({
                status: 'error',
                button: 'close_popup'
            });
        },

        async closeCashRegister( register ) {
            try {
                const response  =   await new Promise( ( resolve, reject ) => {
                    Popup.show( nsPosCashRegistersActionPopupVue, {
                        title: __( 'Close Register' ),
                        action: 'close',
                        identifier: 'ns.cash-registers-closing',
                        register,
                        resolve, 
                        reject
                    })
                });

                /**
                 * if the register has been successfully
                 * closed, we need to delete the registe reference
                 */
                POS.unset( 'register' );
                
                this.popupResolver({
                    button: 'close_register',
                    ...response
                });
            } catch( exception ) {
                throw exception;
            }
        },

        async cashIn( register ) {
            try {
                const response  =   await new Promise( ( resolve, reject ) => {
                    Popup.show( nsPosCashRegistersActionPopupVue, {
                        title: __( 'Cash In' ),
                        action: 'register-cash-in',
                        register,
                        identifier: 'ns.cash-registers-cashing',
                        resolve, 
                        reject
                    })
                });

                /**
                 * if the register has been successfully
                 * closed, we need to delete the registe reference
                 */
                this.popupResolver({
                    button: 'close_register',
                    ...response
                });
            } catch( exception ) {
                console.log({exception});
            }
        },

        async cashOut( register ) {
            try {
                const response  =   await new Promise( ( resolve, reject ) => {
                    Popup.show( nsPosCashRegistersActionPopupVue, {
                        title: __( 'Cash Out' ),
                        action: 'register-cash-out',
                        register,
                        identifier: 'ns.cash-registers-cashout',
                        resolve, 
                        reject
                    })
                });

                /**
                 * if the register has been successfully
                 * closed, we need to delete the registe reference
                 */
                this.popupResolver({
                    button: 'close_register',
                    ...response
                });
            } catch( exception ) {
                throw exception;
            }
        },

        async historyPopup( register ) {
            try {
                const response  =   await new Promise( ( resolve, reject ) => {
                    Popup.show( nsPosCashRegistersHistoryVue, { resolve, reject, register: this.register });
                });
            } catch( exception ) {
                throw exception;
            }
        }
    }
}
</script>
<template>
    <div class="shadow-lg w-95vw md:w-[60vw] lg:w-half ns-box">
        <div class="p-2 border-b ns-box-header flex items-center justify-between">
            <h3>{{ __( 'Register Options' ) }}</h3>
            <div>
                <ns-close-button @click="closePopup()"></ns-close-button>
            </div>
        </div>
        <div id="shift-register-summary" class="px-3 py-2 border-b border-box-edge flex flex-wrap items-center justify-between gap-2 text-sm">
            <div class="flex flex-wrap items-center gap-2">
                <strong class="text-base">{{ register.name || __( 'Cash Register' ) }}</strong>
                <span class="rounded-full border border-pos-button-edge px-2 py-0.5" :class="isRegisterOpened ? 'text-success-secondary' : 'text-font'">{{ shiftStatusLabel }}</span>
                <span v-if="register.used_by" class="text-font">{{ __( 'Cashier' ) }}: {{ register.cashier?.username || '#' + register.used_by }}</span>
            </div>
            <div class="text-font" v-if="isRegisterOpened && register.opening_balance !== undefined">
                {{ __( 'Opening Balance' ) }}: <ns-pos-amount :value="register.opening_balance" />
            </div>
            <div class="text-font cursor-pointer hover:underline" v-else @click="switchRegister()">{{ __( 'Session not opened. Click to open a register.' ) }}</div>
        </div>
        <div v-if="register.total_sale_amount !== undefined && register.balance !== undefined">
            <div class="h-16 text-3xl bg-info-primary info flex items-center justify-between px-3">
                <span class="">{{ __( 'Sales' ) }}</span>
                <span class="font-bold"><ns-pos-amount :value="register.total_sale_amount" /></span>
            </div>
            <div class="h-16 text-3xl bg-success-primary success flex items-center justify-between px-3">
                <span class="">{{ __( 'Total Balance' ) }}</span>
                <span class="font-bold"><ns-pos-amount :value="register.balance" /></span>
            </div>
        </div>
        <div v-if="isRegisterOpened && register.account_balances && register.account_balances.length > 0"
            id="shift-account-balances" class="px-3 py-2 border-b border-box-edge elevation-surface">
            <div class="text-xs font-semibold uppercase tracking-wide mb-2 flex items-center gap-1.5">
                <i class="las la-wallet"></i>
                <span>{{ __( 'Account Balances' ) }}</span>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                <div v-for="account of register.account_balances" :key="account.id"
                    class="rounded-lg border border-pos-button-edge px-3 py-2 flex justify-between items-center gap-2">
                    <span class="font-semibold flex items-center gap-1.5">
                        <i class="las la-coins"></i>
                        {{ account.name }}
                    </span>
                    <span class="font-bold"><ns-pos-amount :value="account.balance" compact /></span>
                </div>
            </div>
        </div>
        <div class="h-32 ns-box-body border-b py-1 flex items-center justify-center" v-if="register.total_sale_amount === undefined && register.balance === undefined">
            <div>
                <ns-spinner border="4" size="16"></ns-spinner>
            </div>
        </div>
        <div class="grid grid-cols-2 text-font">
            <div @click="closeCashRegister( register )" :class="isRegisterOpened ? '' : 'opacity-50 pointer-events-none'" class="border-r border-b py-4 ns-numpad-key info cursor-pointer px-2 flex items-center justify-center flex-col">
                <i class="las la-sign-out-alt text-6xl"></i>
                <h3 class="text-xl font-bold">{{ __( 'Shift Handover (Close Register)' ) }}</h3>
            </div>
            <div @click="cashIn( register )" :class="isRegisterOpened ? '' : 'opacity-50 pointer-events-none'" class="ns-numpad-key success border-r border-b py-4 cursor-pointer px-2 flex items-center justify-center flex-col">
                <i class="las la-plus-circle text-6xl"></i>
                <h3 class="text-xl font-bold">{{ __( 'Cash In' ) }}</h3>
            </div>
            <div @click="cashOut( register )" :class="isRegisterOpened ? '' : 'opacity-50 pointer-events-none'" class="ns-numpad-key error border-r border-b py-4 cursor-pointer px-2 flex items-center justify-center flex-col">
                <i class="las la-minus-circle text-6xl"></i>
                <h3 class="text-xl font-bold">{{ __( 'Cash Out' ) }}</h3>
            </div>
            <div @click="historyPopup( register )" class="ns-numpad-key info border-r border-b py-4 cursor-pointer px-2 flex items-center justify-center flex-col">
                <i class="las la-history text-6xl"></i>
                <h3 class="text-xl font-bold">{{ __( 'History' ) }}</h3>
            </div>
        </div>
        <div class="grid grid-cols-2 text-font">
            <div @click="switchRegister()" class="border-r ns-numpad-key warning cursor-pointer py-3 px-2 flex items-center justify-center flex-col">
                <i class="las la-random text-4xl"></i>
                <h3 class="text-lg font-bold">{{ __( 'Switch Register' ) }}</h3>
            </div>
            <div @click="logoutCashier()" class="ns-numpad-key error cursor-pointer py-3 px-2 flex items-center justify-center flex-col">
                <i class="las la-power-off text-4xl"></i>
                <h3 class="text-lg font-bold">{{ __( 'Exit Cashier' ) }}</h3>
            </div>
        </div>
    </div>
</template>