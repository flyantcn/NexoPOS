<template>
    <div class="h-full w-full py-2">
        <div class="px-2 pb-2" v-if="order">
            <div class="grid grid-cols-2 gap-2">
                <div id="details" class="h-16 flex justify-between items-center text-white elevation-surface border info text-xl md:text-3xl p-2">
                    <span>{{ __( 'Total' ) }} : </span>
                    <span><ns-pos-amount :value="order.total" /></span>
                </div>
                <div id="discount" @click="toggleDiscount()" class="cursor-pointer h-16 flex justify-between items-center text-white elevation-surface error border text-xl md:text-3xl p-2">
                    <span>{{ __( 'Discount' ) }} : </span>
                    <span><ns-pos-amount :value="order.discount" /></span>
                </div>
                <div id="paid" class="h-16 flex justify-between items-center text-white elevation-surface success border text-xl md:text-3xl p-2">
                    <span>{{ __( 'Paid' ) }} : </span>
                    <span><ns-pos-amount :value="order.tendered" /></span>
                </div>
                <div id="change" class="h-16 flex justify-between items-center text-white elevation-surface warning border text-xl md:text-3xl p-2">
                    <span>{{ __( 'Change' ) }} : </span>
                    <span><ns-pos-amount :value="order.change" /></span>
                </div>
                <div id="current-balance" class="col-span-2 h-16 flex justify-between items-center text-white elevation-surface border success text-xl md:text-3xl p-2">
                    <span>{{ __( 'Current Balance' ) }} : </span>
                    <span><ns-pos-amount :value="order.customer.account_amount" /></span>
                </div>
                <div id="screen" class="col-span-2 h-16 flex justify-between items-center text-white! elevation-surface border text-xl md:text-3xl p-2">
                    <span>{{ __( 'Screen' ) }} : </span>
                    <span><ns-pos-amount :value="screenValue" /></span>
                </div>
            </div>
        </div>
        <div class="px-2 pb-2">
            <div class="-mx-2 flex flex-wrap">
                <div class="pl-2 pr-1 flex-auto">
                    <ns-numpad :floating="true" @changed="handleChange( $event )" @next="proceedAddingPayment( $event )">
                        <template v-slot:numpad-footer>
                            <div
                            @click="makeFullPayment()"
                            :class="isPaying ? 'opacity-50 pointer-events-none' : ''"
                            class="hover:bg-success-tertiary col-span-3 bg-success-secondary text-2xl text-white border border-success-secondary h-16 flex items-center justify-center cursor-pointer">
                            {{ __( 'Full Payment' ) }}</div>
                        </template>
                    </ns-numpad>
                </div>
                <div class="w-1/2 md:w-72 pr-2 pl-1">
                    <div class="grid grid-flow-row grid-rows-1 gap-2">
                        <div 
                            @click="increaseBy({ value : 100 })"
                            class="elevation-surface border hoverable text-2xl text-fontcolor h-16 flex items-center justify-center cursor-pointer">
                            <span><ns-pos-amount :value="100" /></span>
                        </div>
                        <div 
                            @click="increaseBy({ value : 500 })"
                            class="elevation-surface border hoverable text-2xl text-fontcolor h-16 flex items-center justify-center cursor-pointer">
                            <span ><ns-pos-amount :value="500" /></span>
                        </div>
                        <div 
                            @click="increaseBy({ value : 1000 })"
                            class="elevation-surface border hoverable text-2xl text-fontcolor h-16 flex items-center justify-center cursor-pointer">
                            <span ><ns-pos-amount :value="1000" /></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
<script>
import nsNumpad from "~/components/ns-numpad.vue";
import { Popup } from '~/libraries/popup';
import nsPosDiscountPopupVue from '~/popups/ns-pos-discount-popup.vue';
import { nsSnackBar } from '~/bootstrap';
import { __ } from '~/libraries/lang';
import { nsCurrency } from '~/filters/currency';

export default {
    name: "ns-account-payment",
    components: {
        nsNumpad
    },
    props: [ 'identifier', 'label' ],
    data() {
        return {
            subscription: null,
            settingsSubscription: null,
            settings: {},
            screenValue: 0,
            order: null,
            isPaying: false,
        }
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
        handleChange( event ) {
            this.screenValue    =   event;
        },
        proceedAddingPayment( event ) {
            const value    =   parseFloat( event );
            const payments  =   this.order.payments;

            if ( value <= 0 ) {
                nsSnackBar.error( __( 'Please provide a valid payment amount.' ) );
                return false;
            }

            if ( payments.filter( p => p.identifier === 'account-payment' ).length > 0 ) {
                nsSnackBar.error( __( 'The customer account can only be used once per order. Consider deleting the previously used payment.' ) );
                return false;
            }

            if ( value > this.order.customer.account_amount ) {
                nsSnackBar.error( __( 'Not enough funds to add {amount} as a payment. Available balance {balance}.' )
                    .replace( '{amount}', nsCurrency( value ) ) 
                    .replace( '{balance}', nsCurrency( this.order.customer.account_amount ) ) 
                );
                return false;
            }

            POS.addPayment({
                value,
                identifier: 'account-payment',
                selected: false,
                label: this.label,
                readonly: false,
            });

            this.order.customer.account_amount  -=  value;
            
            POS.selectCustomer( this.order.customer );

            return true;
        },
        proceedFullPayment() {
            if ( this.isPaying ) {
                return;
            }

            /**
             * Should the order already be fully tendered, we only submit.
             */
            if ( this.order.tendered >= this.order.total ) {
                this.isPaying   =   true;
                this.$emit( 'submit' );
                return;
            }

            this.isPaying   =   true;

            if ( this.proceedAddingPayment( this.order.total - this.order.tendered ) === false ) {
                this.isPaying   =   false;
                return;
            }

            this.$emit( 'submit' );
        },
        makeFullPayment() {
            this.proceedFullPayment();
        },
    },
    mounted() {
        this.subscription   =   POS.order.subscribe( order => this.order = order );
        this.settingsSubscription   =   POS.settings.subscribe( settings => this.settings = settings );

        nsHooks.addAction( 'ns-pos-payment-submit-settled', 'account-payment-submit-guard', () => {
            this.isPaying  =   false;
        });
    },
    unmounted() {
        nsHooks.removeAction( 'ns-pos-payment-submit-settled', 'account-payment-submit-guard' );
        this.subscription.unsubscribe();
        this.settingsSubscription.unsubscribe();
    }
}
</script>