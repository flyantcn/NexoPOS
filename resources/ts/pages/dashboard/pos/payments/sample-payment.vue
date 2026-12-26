<template>
    <div class="h-full w-full py-2">
        <div class="px-2 pb-2" v-if="order">
            <div class="grid grid-cols-2 gap-2">
                <div id="details" class="h-16 flex justify-between items-center border elevation-surface info text-xl md:text-3xl p-2">
                    <span>{{ __( 'Total' ) }} : </span>
                    <span><ns-pos-amount :value="order.total" /></span>
                </div>
                <div id="discount" @click="toggleDiscount()" class="cursor-pointer h-16 flex justify-between items-center border elevation-surface error text-xl md:text-3xl p-2">
                    <span>{{ __( 'Discount' ) }} : </span>
                    <span><ns-pos-amount :value="order.discount" /></span>
                </div>
                <div id="paid" class="h-16 flex justify-between items-center border elevation-surface success text-xl md:text-3xl p-2">
                    <span>{{ __( 'Paid' ) }} : </span>
                    <span><ns-pos-amount :value="order.tendered" /></span>
                </div>
                <div id="change" class="h-16 flex justify-between items-center border elevation-surface warning text-xl md:text-3xl p-2">
                    <span>{{ __( 'Change' ) }} : </span>
                    <span><ns-pos-amount :value="order.change" /></span>
                </div>
                <div id="change" class="col-span-2 h-16 flex justify-between items-center elevation-surface border text-xl md:text-3xl p-2">
                    <span>{{ __( 'Screen' ) }} : </span>
                    <span><ns-pos-amount :value="backValue / number" /></span>
                </div>
            </div>
        </div>
        <div class="px-2 pb-2">
            <div class="-mx-2 flex flex-wrap">
                <div class="pl-2 pr-1 flex-auto">
                    <div id="numpad" class="grid grid-flow-row grid-cols-3 gap-2 grid-rows-3" style="padding: 1px">
                        <div
                            @click="inputValue( key )"
                            :key="index"
                            v-for="(key,index) of keys"
                            style="margin:-1px;"
                            class="ns-numpad-key text-2xl border h-16 flex items-center justify-center cursor-pointer">
                            <span v-if="key.value !== undefined">{{ key.value }}</span>
                            <i v-if="key.icon" class="las" :class="key.icon"></i>
                        </div>
                        <div
                            @click="makeFullPayment()"
                            :class="isPaying ? 'opacity-50 pointer-events-none' : ''"
                            class="hover:bg-green-500 col-span-3 bg-success-secondary border-success-tertiary text-2xl text-white border h-16 flex items-center justify-center cursor-pointer">
                            {{ __( 'Full Payment' ) }}</div>
                    </div>
                </div>
                <div class="w-1/2 md:w-72 pr-2 pl-1">
                    <div class="grid grid-flow-row grid-rows-1 gap-2">
                        <div
                            v-for="(amount, index) of amountShortcuts" :key="index"
                            @click="increaseBy({ value : amount })"
                            class="ns-numpad-key text-2xl border h-16 flex items-center justify-center cursor-pointer">
                            <span><ns-pos-amount :value="amount" /></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
<script>
import { Popup } from '~/libraries/popup';
import nsPosDiscountPopupVue from '~/popups/ns-pos-discount-popup.vue';
import { __ } from '~/libraries/lang';
import { nsSnackBar } from '~/bootstrap';
import { nsCurrency } from '~/filters/currency';

export default {
    name: 'sample-payment',
    props: [ 'label', 'identifier' ],
    data() {
        return {
            backValue: '0',
            number: parseInt(
                1 + ( new Array( parseInt( ns.currency.ns_currency_precision ) ) )
                .fill('')
                .map( _ => 0 )
                .join('')
            ),
            order: null,
            settings: {},
            settingsSubscription: null,
            cursor: parseInt( ns.currency.ns_currency_precision ),
            orderSubscription: null,
            allSelected: true,
            isPaying: false,
            keys: [
                ...([7,8,9].map( key => ({ identifier: key, value: key }))),
                ...([4,5,6].map( key => ({ identifier: key, value: key }))),
                ...([1,2,3].map( key => ({ identifier: key, value: key }))),
                ...[{ identifier: 'backspace', icon : 'la-backspace' },{ identifier: 0, value: 0 }, { identifier: 'next', icon: 'la-share' }],
            ]
        }
    },
    computed: {
        amountShortcuts() {
            if ( nsShortcuts.ns_pos_amount_shortcut !== null ) {
                return nsShortcuts.ns_pos_amount_shortcut.split( '|' );
            }
            return [];
        }
    },
    mounted() {
        this.orderSubscription  =   POS.order.subscribe( order => {
            this.order  =   order;
        });

        this.settingsSubscription   =   POS.settings.subscribe( settings => {
            this.settings   =   settings;
        })

        /**
         * will bind keyboard event listening
         */
        const numbers   =   ( new Array(10) ).fill('').map( ( v,i ) => i );

        nsHotPress
            .create( 'numpad-keys' )
            .whenVisible([ '.is-popup' ])
            .whenPressed( numbers, ( event, value ) => { this.inputValue({ value: value }); })

        nsHotPress
            .create( 'numpad-backspace' )
            .whenVisible([ '.is-popup' ])
            .whenPressed( 'backspace', () => this.inputValue({ identifier: 'backspace' }))

        nsHotPress
            .create( 'numpad-save' )
            .whenVisible([ '.is-popup' ])
            .whenPressed( 'enter', () => {
                /**
                 * if the actual amount on the screen is "0",
                 * and the key "enter" is pressed (we assume twice), we'll 
                 * emit the event "submit" to speed up the process.
                 */
                if ( this.backValue === '' ) {
                    this.$emit( 'submit' );
                    this.backValue  =   0;
                } else {
                    this.inputValue({ identifier: 'next' });
                }
            })

        nsHooks.addAction( 'ns-pos-payment-submit-settled', 'sample-payment-submit-guard', () => {
            this.isPaying  =   false;
        });
    },
    unmounted() {
        nsHotPress.destroy( 'numpad-keys' );
        nsHotPress.destroy( 'numpad-backspace' );
        nsHotPress.destroy( 'numpad-save' );
        nsHooks.removeAction( 'ns-pos-payment-submit-settled', 'sample-payment-submit-guard' );
        this.orderSubscription.unsubscribe();
        this.settingsSubscription.unsubscribe();
    },
    methods: {
        __,
        nsCurrency,
        toggleDiscount() {
            if ( this.settings.cart_discount !== undefined && this.settings.cart_discount === true ) {
                Popup.show( nsPosDiscountPopupVue, {
                    reference : this.order,
                    type : 'cart',
                    onSubmit : async ( response ) => {
                        await POS.updateCart( this.order, response );
                        POS.computePaid();
                    }
                });
            } else {
                return nsSnackBar.error( __( `You're not allowed to add a discount on the cart.` ) );
            }
        },
        makeFullPayment() {
            if ( this.isPaying ) {
                return;
            }

            const order     =   POS.order.getValue();

            /**
             * Prevent double submission: the first click sets the guard
             * before adding a payment and submitting the order. The second
             * click exits immediately, avoiding a doubled payment.
             */
            this.isPaying   =   true;
            let submitted   =   false;

            try {
                /**
                 * Should the order already be fully tendered, we only submit.
                 */
                if ( order.tendered < order.total ) {
                    POS.addPayment({
                        value: order.total - order.tendered,
                        identifier: this.identifier,
                        selected: false,
                        label: this.label,
                        readonly: false,
                    });
                }

                this.$emit( 'submit' );
                submitted       =   true;
                this.backValue  =   '0';
            } catch ( exception ) {
                nsSnackBar.error( exception?.message || __( 'Unable to process the payment.' ) );
            } finally {
                /**
                 * The submit hook clears isPaying once the request settles.
                 * If anything fails before submit starts, release the guard
                 * here so the cashier can retry instead of being stuck.
                 */
                if ( ! submitted ) {
                    this.isPaying   =   false;
                }
            }
        },
        increaseBy( key ) {
            let number    =   parseInt(
                1 + ( new Array( this.cursor ) )
                .fill('')
                .map( _ => 0 )
                .join('')
            );

            this.backValue      =   (( parseFloat( key.value ) * number ) + ( parseFloat( this.backValue ) || 0 ) ).toString();
            this.allSelected    =   false;
        },

        inputValue( key ) {
            if ( key.identifier === 'next' ) {
                POS.addPayment({
                    value: parseFloat( this.backValue / this.number ),
                    identifier: this.identifier,
                    selected: false,
                    label: this.label,
                    readonly: false,
                });
                this.backValue     =   '0';
            } else if ( key.identifier === 'backspace' ) {
                if ( this.allSelected ) {
                    this.backValue      =   '0';
                    this.allSelected    =   false;
                } else {
                    this.backValue      =   this.backValue.slice(0, -1);
                }
            } else if ( key.value.toString().match( /^\d+$/ ) ) {
                if ( this.allSelected ) {
                    this.backValue      =   key.value.toString();
                    this.allSelected    =   false;
                } else {
                    this.backValue      +=  key.value.toString();

                    if ( this.mode === 'percentage' ) {
                        this.backValue = this.backValue > 100 ? 100 : this.backValue;
                    }
                }
            }

            if ( ( this.backValue ) === "0" ) {
                this.backValue      =   '';
            }
        }
    }
}
</script>