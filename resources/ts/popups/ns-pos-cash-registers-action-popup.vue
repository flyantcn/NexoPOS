<template>
    <div>
        <div class="shadow-xl rounded-lg overflow-hidden w-[95vw] md:w-[54vw] max-w-2xl ns-box" v-if="loaded && ( ! isMultiAccount || openingLoaded )">
            <div class="border-b box-edge ns-box-header p-3 text-fontcolor flex justify-between items-center">
                <h3 class="font-semibold text-lg flex items-center gap-2">
                    <i class="las la-cash-register text-info-secondary"></i>
                    <span>{{ title }}</span>
                </h3>
                <div><ns-close-button @click="close()"></ns-close-button></div>
            </div>
            <div class="p-3 md:p-4">
                <div>
                    <div v-if="register !== null && ! isMultiAccount" class="mb-3 p-3 rounded-lg elevation-surface border flex justify-between items-center">
                        <span class="font-semibold flex items-center gap-2">
                            <i class="las la-coins text-info-secondary"></i>
                            {{ __( 'Balance' ) }}
                        </span>
                        <span class="text-xl font-bold"><ns-pos-amount :value="register.balance" /></span>
                    </div>
                    <div v-if="isMultiAccount" id="opening-total-display" class="mb-3 p-4 rounded-lg bg-success-secondary text-white shadow-sm flex justify-between items-center">
                        <div class="flex items-center gap-3">
                            <i class="las la-wallet text-2xl opacity-90"></i>
                            <div class="text-sm font-semibold uppercase tracking-wider">{{ isOpening ? __( 'Total Opening Balance' ) : __( 'Total Balance' ) }}</div>
                        </div>
                        <span class="text-2xl font-bold"><ns-pos-amount :value="openingTotal" /></span>
                    </div>
                    <div v-if="! isMultiAccount" id="register-amount-input" class="mb-3 p-3 rounded-lg bg-success-primary border border-success-secondary font-bold text-right flex justify-between items-center">
                        <span class="flex items-center gap-2">
                            <i class="las la-pen"></i>
                            {{ __( 'Input' ) }}
                        </span>
                        <span class="text-xl"><ns-pos-amount :value="displayedAmount" :raw="amount" /></span>
                    </div>
                </div>
                <div v-if="isMultiAccount" id="opening-account-balances" class="mb-3 grid gap-2">
                    <div
                        v-for="account of openingAccounts" :key="account.id"
                        :id="`opening-account-${account.id}`"
                        @click="selectOpeningAccount( account.id )"
                        class="p-3 rounded-lg border flex justify-between items-center cursor-pointer transition-all select-none"
                        :class="account.id === selectedOpeningAccountId
                            ? 'bg-info-primary border-info-secondary shadow-sm'
                            : 'elevation-surface hover:border-info-secondary'">
                        <div class="flex items-center gap-2.5 text-base font-semibold">
                            <i class="las text-xl" :class="accountIcon( account )"></i>
                            <span>{{ account.name }}</span>
                            <span v-if="account.id === selectedOpeningAccountId" class="text-xs font-semibold px-2 py-0.5 rounded bg-success-secondary text-white">
                                {{ __( 'Selected' ) }}
                            </span>
                        </div>
                        <span class="text-xl font-bold tabular-nums"><ns-pos-amount :value="parseBalance( openingBalances[ account.id ] )" :raw="String( openingBalances[ account.id ] || '0' )" compact /></span>
                    </div>
                    <div v-if="openingAccounts.length === 0" class="p-4 rounded-lg elevation-surface border text-center text-sm">
                        <i class="las la-exclamation-circle mr-1"></i>
                        {{ __( 'No active accounts available. Please enable accounts and payment methods in the backend.' ) }}
                    </div>
                </div>
                <div class="flex flex-col md:flex-row md:gap-3">
                    <div class="md:w-1/2 w-full">
                        <div id="register-amount-numpad" class="grid grid-cols-3 rounded-lg overflow-hidden border border-pos-button-edge shadow-sm select-none">
                            <div
                                v-for="key of numpadKeys" :key="key.identifier"
                                @click="inputValue( key )"
                                class="ns-numpad-key h-20 flex items-center justify-center cursor-pointer border-r border-b border-pos-button-edge font-bold text-xl transition-colors hover:bg-success-primary/50 active:bg-success-primary"
                                :class="key.identifier === 'next'
                                    ? 'col-span-3 bg-success-secondary text-white hover:brightness-105 active:brightness-95 text-lg flex items-center justify-center gap-2'
                                    : 'elevation-surface'">
                                <i v-if="key.icon" class="las" :class="key.icon"></i>
                                <span v-else>{{ key.label }}</span>
                            </div>
                        </div>
                    </div>
                    <div class="md:w-1/2 w-full mt-3 md:mt-0">
                        <div class="p-3 rounded-lg elevation-surface border h-full">
                            <ns-field v-for="(field,index) of fields" :field="field" :key="index"></ns-field>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="h-full w-full flex items-center justify-center" v-if="! loaded || ( isMultiAccount && ! openingLoaded )">
            <ns-spinner></ns-spinner>
        </div>
    </div>
</template>
<script>
import FormValidation from '~/libraries/form-validation';
import popupCloser from '~/libraries/popup-closer';
import nsPosConfirmPopupVue from './ns-pos-confirm-popup.vue';
import { __ } from '~/libraries/lang';
import { nsCurrency } from "~/filters/currency";

export default {
    components: {
        // ...
    },
    props: [ 'popup' ],
    data() {
        return {
            amount: '0',
            decimalMode: false,
            allSelected: true,
            precision: parseInt( ns.currency.ns_currency_precision ) || 2,
            title: null,
            identifier: null,
            settingsSubscription: null,
            settings: null,
            action: null,
            register: null,
            loaded: false,
            openingLoaded: false,
            openingAccounts: [],
            openingBalances: {},
            selectedOpeningAccountId: null,
            register_id: null, // conditionnally provider
            validation: new FormValidation,
            fields: [],
            isSubmitting: false,
        }
    },
    computed: {
        isOpening() {
            return this.action === 'open' || this.action === 'register-opening';
        },
        isClosing() {
            return this.action === 'close' || this.action === 'register-closing';
        },
        isMultiAccount() {
            return this.isOpening || this.isClosing;
        },
        decimalSeparator() {
            return ( typeof ns !== 'undefined' ? ns.currency?.ns_currency_decimal_separator : '.' ) || '.';
        },
        displayedAmount() {
            return this.parseBalance( this.amount );
        },
        openingTotal() {
            return this.openingAccounts.reduce( ( total, account ) => {
                return total + this.parseBalance( this.openingBalances[ account.id ] );
            }, 0 );
        },
        numpadKeys() {
            return [
                ...([7,8,9].map( key => ({ identifier: key, label: key }))),
                ...([4,5,6].map( key => ({ identifier: key, label: key }))),
                ...([1,2,3].map( key => ({ identifier: key, label: key }))),
                { identifier: 'decimal', label: '.' },
                { identifier: 0, label: 0 },
                { identifier: 'backspace', icon: 'la-backspace' },
                { identifier: 'next', label: __( 'Enter' ) },
            ];
        }
    },
    mounted() {
        this.title                  =   this.popup.params.title;
        this.identifier             =   this.popup.params.identifier;
        this.register               =   this.popup.params.register;
        this.action                 =   this.popup.params.action;
        this.register_id            =   this.popup.params.register_id;
        this.settingsSubscription   =   POS.settings.subscribe( settings => {
            this.settings           =   settings;
        });
        this.loadFields();
        if ( this.isMultiAccount ) {
            this.loadOpeningAccounts();
        } else {
            this.openingLoaded      =   true;
        }
        this.bindKeyboard();
        this.popupCloser();
    },
    unmounted() {
        this.settingsSubscription.unsubscribe();
        nsHotPress.destroy( 'register-amount-numpad-keys' );
        nsHotPress.destroy( 'register-amount-numpad-decimal' );
        nsHotPress.destroy( 'register-amount-numpad-backspace' );
        nsHotPress.destroy( 'register-amount-numpad-enter' );
    },
    methods: {
        popupCloser,
        nsCurrency,
        __,

        bindKeyboard() {
            const numbers   =   [ 0, 1, 2, 3, 4, 5, 6, 7, 8, 9 ];

            nsHotPress
                .create( 'register-amount-numpad-keys' )
                .whenVisible([ '.is-popup' ])
                .whenPressed( numbers, ( event, value ) => this.inputValue({ identifier: value, value }) );

            nsHotPress
                .create( 'register-amount-numpad-decimal' )
                .whenVisible([ '.is-popup' ])
                .whenPressed( [ '.', ',' ], () => this.inputValue({ identifier: 'decimal' }) );

            nsHotPress
                .create( 'register-amount-numpad-backspace' )
                .whenVisible([ '.is-popup' ])
                .whenPressed( 'backspace', () => this.inputValue({ identifier: 'backspace' }) );

            nsHotPress
                .create( 'register-amount-numpad-enter' )
                .whenVisible([ '.is-popup' ])
                .whenPressed( 'enter', () => this.submit() );
        },

        parseBalance( value ) {
            return parseFloat( String( value ?? '0' ).replace( this.decimalSeparator, '.' ) ) || 0;
        },

        accountIcon( account ) {
            switch ( account.system_identifier ) {
                case 'cash':
                    return 'la-money-bill-wave';
                case 'wechat':
                    return 'la-comments';
                case 'alipay':
                    return 'la-wallet';
                default:
                    return 'la-credit-card';
            }
        },

        loadOpeningAccounts() {
            const closingBalances = this.isClosing && Array.isArray( this.register?.account_balances )
                ? this.register.account_balances
                : [];

            if ( closingBalances.length > 0 ) {
                const balances  =   {};
                this.openingAccounts = closingBalances.map( account => ({
                    id: account.id,
                    name: account.name,
                    system_identifier: account.system_identifier ?? null,
                }) );

                for ( const account of closingBalances ) {
                    balances[ account.id ] = String( account.balance ?? 0 ).replace( '.', this.decimalSeparator );
                }

                this.openingBalances    =   balances;
                this.selectedOpeningAccountId = this.openingAccounts[ 0 ]?.id ?? null;
                this.amount             =   String( balances[ this.selectedOpeningAccountId ] ?? '0' );
                this.decimalMode        =   this.amount.includes( this.decimalSeparator );
                this.allSelected        =   true;
                this.openingLoaded      =   true;
                return;
            }

            nsHttpClient.get( '/api/cash-registers/opening-accounts' )
                .subscribe({
                    next: result => {
                        this.openingAccounts    =   Array.isArray( result ) ? result : [];
                        const balances          =   {};

                        for ( const account of this.openingAccounts ) {
                            balances[ account.id ]  =   '0';
                        }

                        this.openingBalances    =   balances;
                        this.selectedOpeningAccountId = this.openingAccounts[ 0 ]?.id ?? null;
                        this.amount             =   '0';
                        this.allSelected        =   true;
                        this.openingLoaded      =   true;
                    },
                    error: error => {
                        this.openingLoaded      =   true;
                        return nsSnackBar.error( error.message, __( 'OKAY' ), { duration : false });
                    }
                });
        },

        syncOpeningBalance() {
            if ( this.isMultiAccount && this.selectedOpeningAccountId !== null ) {
                this.openingBalances[ this.selectedOpeningAccountId ]   =   this.amount;
            }
        },

        selectOpeningAccount( id ) {
            if ( ! this.isMultiAccount || this.selectedOpeningAccountId === id ) {
                return;
            }

            this.syncOpeningBalance();
            this.selectedOpeningAccountId   =   id;
            this.amount                     =   this.openingBalances[ id ] ?? '0';
            this.decimalMode                =   String( this.amount ).includes( this.decimalSeparator );
            this.allSelected                =   true;
        },

        definedValue( value ) {
            this.amount         =   String( value );
            this.decimalMode    =   this.amount.includes( this.decimalSeparator );
            this.allSelected    =   false;
            this.syncOpeningBalance();
        },

        inputValue( key ) {
            if ( key.identifier === 'next' ) {
                return this.submit();
            }

            if ( key.identifier === 'backspace' ) {
                this.amount         =   this.allSelected ? '0' : ( this.amount.slice( 0, -1 ) || '0' );
                this.decimalMode    =   this.amount.includes( this.decimalSeparator );
                this.allSelected    =   false;
                this.syncOpeningBalance();
                return;
            }

            if ( key.identifier === 'decimal' ) {
                if ( this.decimalMode || this.precision <= 0 ) {
                    return;
                }

                this.amount         =   this.allSelected ? `0${this.decimalSeparator}` : `${this.amount}${this.decimalSeparator}`;
                this.decimalMode    =   true;
                this.allSelected    =   false;
                this.syncOpeningBalance();
                return;
            }

            const digits    =   String( key.value ?? key.identifier );

            if ( digits.match( /^\d+$/ ) ) {
                for ( const digit of digits ) {
                    if ( this.decimalMode && ( this.amount.split( this.decimalSeparator )[ 1 ] || '' ).length >= this.precision ) {
                        break;
                    }

                    if ( this.allSelected || this.amount === '0' ) {
                        this.amount      =   digit;
                        this.allSelected =   false;
                    } else {
                        this.amount      +=  digit;
                    }
                }

                this.syncOpeningBalance();
            }
        },

        close() {
            this.popup.close();
        },
        loadFields() {
            this.loaded     =   false;
            nsHttpClient.get( `/api/fields/${this.identifier}` )
                .subscribe( result => {
                    this.loaded     =   true;
                    this.fields     =   result;
                }, ( error ) => {
                    this.loaded     =   true;
                    return nsSnackBar.error( error.message, __( 'OKAY' ), { duration : false });
                });            
        },
        submit( amount ) {
            if ( amount !== undefined ) {
                this.definedValue( amount );
            }

            Popup.show( nsPosConfirmPopupVue, {
                title: __( 'Confirm Your Action' ),
                message: this.popup.params.confirmMessage || __( 'Would you like to confirm your action.' ),
                onAction: ( action ) => {
                    if ( action ) {
                        this.triggerSubmit();
                    }
                }
            })
        },
        triggerSubmit() {
            if ( this.isSubmitting ) {
                return;
            }

            if ( this.validation.validateFields( this.fields ) === false ) {
                return nsSnackBar.error( __( 'Please fill all required fields' ));
            }

            this.isSubmitting    =   true;
            this.syncOpeningBalance();

            const fields    =   this.validation.extractFields( this.fields );
            fields.amount   =   this.isMultiAccount ? this.openingTotal : this.displayedAmount;

            if ( this.isMultiAccount ) {
                const balances  =   {};

                for ( const account of this.openingAccounts ) {
                    const value =   this.parseBalance( this.openingBalances[ account.id ] );

                    if ( value > 0 || this.isClosing ) {
                        balances[ account.id ]  =   value;
                    }
                }

                fields.account_balances =   balances;
            }

            nsHttpClient.post( `/api/cash-registers/${this.action}/${this.register_id || this.settings.register.id}`, fields )
                .subscribe({
                    next: result => {
                        this.popup.params.resolve( result );
                        this.popup.close();
                        nsSnackBar.success( result.message );
                        this.isSubmitting    =   false;
                    }, 
                    error: ( error ) => {
                        nsSnackBar.error( error.message );
                        this.isSubmitting    =   false;
                    }
                });
        },
    }
}
</script>
