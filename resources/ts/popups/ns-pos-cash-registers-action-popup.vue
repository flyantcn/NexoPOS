<template>
    <div>
        <div class="shadow-lg w-[95vw] md:w-[60vw] ns-box" v-if="loaded && ( ! isOpening || openingLoaded )">
            <div class="border-b ns-box-header p-2 text-fontcolor flex justify-between items-center">
                <h3 class="font-semibold">{{ title }}</h3>
                <div><ns-close-button @click="close()"></ns-close-button></div>
            </div>
            <div class="p-2">
                <div>
                    <div v-if="register !== null && ! isOpening" class="mb-2 p-3 elevation-surface font-bold border text-right flex justify-between">
                        <span>{{ __( 'Balance' ) }} </span>
                        <span><ns-pos-amount :value="register.balance" /></span>
                    </div>
                    <div v-if="isOpening" id="opening-total-display" class="mb-2 p-3 elevation-surface font-bold border text-right flex justify-between">
                        <span>{{ __( 'Total Opening Balance' ) }}</span>
                        <span><ns-pos-amount :value="openingTotal" /></span>
                    </div>
                    <div id="register-amount-input" class="mb-2 p-3 bg-success-primary font-bold text-right flex justify-between">
                        <span>{{ isOpening ? ( selectedOpeningAccount?.name || __( 'Input' ) ) : __( 'Input' ) }}</span>
                        <span><ns-pos-amount :value="displayedAmount" :raw="amount" /></span>
                    </div>
                </div>
                <div v-if="isOpening" id="opening-account-balances" class="mb-2 border">
                    <div
                        v-for="account of openingAccounts" :key="account.id"
                        :id="`opening-account-${account.id}`"
                        @click="selectOpeningAccount( account.id )"
                        class="p-2 flex justify-between items-center cursor-pointer border-b last:border-b-0"
                        :class="account.id === selectedOpeningAccountId ? 'bg-info-primary text-white' : ''">
                        <span>{{ account.name }}</span>
                        <span><ns-pos-amount :value="parseBalance( openingBalances[ account.id ] )" :raw="String( openingBalances[ account.id ] || '0' )" compact /></span>
                    </div>
                    <div v-if="openingAccounts.length === 0" class="p-2 text-center">
                        {{ __( 'No active accounts available. Please enable accounts and payment methods in the backend.' ) }}
                    </div>
                </div>
                <div class="flex flex-col md:flex-row md:-mx-2">
                    <div class="md:px-2 md:w-1/2 w-full">
                        <div id="register-amount-numpad" class="grid grid-cols-3 border-t border-l border-numpad-edge select-none">
                            <div
                                v-for="key of numpadKeys" :key="key.identifier"
                                @click="inputValue( key )"
                                class="ns-numpad-key h-20 flex items-center justify-center cursor-pointer border-r border-b border-numpad-edge font-bold text-xl"
                                :class="key.identifier === 'next' ? 'col-span-3 bg-success-primary' : ''">
                                <i v-if="key.icon" class="las" :class="key.icon"></i>
                                <span v-else>{{ key.label }}</span>
                            </div>
                        </div>
                    </div>
                    <div class="md:px-2 md:w-1/2 w-full">
                        <ns-field v-for="(field,index) of fields" :field="field" :key="index"></ns-field>
                    </div>
                </div>
            </div>
        </div>
        <div class="h-full w-full flex items-center justify-center" v-if="! loaded || ( isOpening && ! openingLoaded )">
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
        decimalSeparator() {
            return ( typeof ns !== 'undefined' ? ns.currency?.ns_currency_decimal_separator : '.' ) || '.';
        },
        displayedAmount() {
            return this.parseBalance( this.amount );
        },
        selectedOpeningAccount() {
            return this.openingAccounts.find( account => account.id === this.selectedOpeningAccountId ) || null;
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
        if ( this.isOpening ) {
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

        loadOpeningAccounts() {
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
            if ( this.isOpening && this.selectedOpeningAccountId !== null ) {
                this.openingBalances[ this.selectedOpeningAccountId ]   =   this.amount;
            }
        },

        selectOpeningAccount( id ) {
            if ( ! this.isOpening || this.selectedOpeningAccountId === id ) {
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
            fields.amount   =   this.isOpening ? this.openingTotal : this.displayedAmount;

            if ( this.isOpening ) {
                const balances  =   {};

                for ( const account of this.openingAccounts ) {
                    const value =   this.parseBalance( this.openingBalances[ account.id ] );

                    if ( value > 0 ) {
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
