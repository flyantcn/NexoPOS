<template>
    <div id="discount-popup" class="ns-box shadow w-[85.71vw] md:w-[60vw] lg:w-[60vw] xl:w-[40vw] relative">
        <div class="flex-shrink-0 flex justify-between items-center p-2 border-b ns-box-header">
            <div>
                <h1 class="text-xl font-bold text-fontcolor text-center" v-if="type === 'product'">{{ __( 'Product Discount' ) }}</h1>
                <h1 class="text-xl font-bold text-fontcolor text-center" v-if="type === 'cart'">{{ __( 'Cart Discount' ) }}</h1>
            </div>
            <div>
                <ns-close-button @click="closePopup()"></ns-close-button>
            </div>
        </div>
        <div id="screen" class="ns-box-body px-4 py-3">
            <div class="flex flex-col gap-1.5 elevation-surface border border-box-edge rounded p-3">
                <div class="flex items-center justify-between text-sm text-font">
                    <span>{{ __( 'Original Amount' ) }}</span>
                    <ns-pos-amount :value="baseAmount" />
                </div>
                <div class="flex items-center justify-between text-sm text-font">
                    <span>{{ __( 'Applied Discount' ) }}</span>
                    <div class="flex items-center gap-2">
                        <span v-if="mode === 'percentage'" class="text-xs text-font">{{ finalValue }}%</span>
                        <span class="font-semibold text-error-secondary"><ns-pos-amount :value="appliedDiscount" /></span>
                    </div>
                </div>
                <div class="flex items-center justify-between pt-1.5 border-t border-box-edge">
                    <strong class="text-fontcolor">{{ __( 'After Discount' ) }}</strong>
                    <strong class="text-xl font-bold text-success-secondary"><ns-pos-amount :value="afterDiscountAmount" /></strong>
                </div>
            </div>
        </div>
        <div id="switch-mode" class="flex">
            <button v-if="! popup.params.reference.disable_flat" @click="setPercentageType('flat')" :class="mode === 'flat' ? 'bg-tab-active brightness-75 font-bold text-fontcolor' : 'bg-tab-inactive text-fontcolor-soft'" class="outline-hidden w-1/2 py-2 flex items-center justify-center">{{ __( 'Flat' ) }}</button>
            <hr v-if="! popup.params.reference.disable_flat" class="border-r border-box-edge">
            <button v-if="! popup.params.reference.disable_percentage" @click="setPercentageType('percentage')" :class="( mode === 'percentage' ? 'bg-tab-active brightness-75 font-bold text-fontcolor' : 'bg-tab-inactive text-fontcolor-soft' ) + ' ' + ( ! popup.params.reference.disable_flat ? 'w-1/2' : 'w-full' )" class="outline-hidden py-2 flex items-center justify-center">{{ __( 'Percentage' ) }}</button>
        </div>
        <div v-if="canRoundOff" id="round-off" class="flex px-3 py-2 border-b border-box-edge">
            <button @click="roundOff()" :disabled="! hasFraction" :class="roundOffApplied ? 'bg-info-secondary text-white' : 'bg-input-button hover:bg-input-button-hover text-fontcolor'" class="outline-hidden w-full py-1.5 rounded border border-solid border-info-secondary font-semibold disabled:opacity-50 flex items-center justify-center gap-1.5">
                <i v-if="! roundOffApplied" class="las la-coins text-primary"></i><i v-else class="las la-undo-alt"></i><span v-if="! roundOffApplied">{{ __( 'Round Off' ) }}</span><span v-else>{{ __( 'Cancel Round Off' ) }}</span>
                <span v-if="hasFraction" class="text-sm" :class="roundOffApplied ? 'text-white' : 'text-font'">-<ns-pos-amount :value="roundOffAmount" compact /></span>
            </button>
        </div>
        <ns-numpad :key="mode" :floating="false" :decimal="true" @next="submitValue()" @changed="inputValue( $event )" :value="finalValue" :limit="100"></ns-numpad>
    </div>
</template>
<script lang="ts">
import { nsCurrency } from '~/filters/currency';
import { __ } from '~/libraries/lang';
import popupCloser from '~/libraries/popup-closer';
import popupResolver from '~/libraries/popup-resolver';

export default {
    name: 'ns-pos-discount-popup',
    props: [ 'popup' ],
    data() {
        return {
            finalValue: 0,
            virtualStock: null,
            popupSubscription: null,
            mode: '',
            type: '',
            roundOffApplied: false,
            roundOffPreviousMode: '',
            roundOffPreviousValue: 0,
            allSelected: true,
            isLoading: false,
            keys: [
                ...([7,8,9].map( key => ({ identifier: key, value: key }))),
                ...([4,5,6].map( key => ({ identifier: key, value: key }))),
                ...([1,2,3].map( key => ({ identifier: key, value: key }))),
                ...[{ identifier: 'backspace', icon : 'la-backspace' },{ identifier: 0, value: 0 }, { identifier: 'next', icon: 'la-share' }],
            ]
        }
    },
    mounted() {
        const reference = this.popup.params.reference || {};
        const disableFlat = !! reference.disable_flat;
        const disablePercentage = !! reference.disable_percentage;

        let mode = reference.discount_type === 'percentage' || reference.discount_type === 'flat'
            ? reference.discount_type
            : 'flat';

        if ( disableFlat ) {
            mode = 'percentage';
        } else if ( disablePercentage ) {
            mode = 'flat';
        }

        this.mode = mode;
        this.type = this.popup.params.type;
        this.finalValue = this.mode === 'percentage'
            ? Math.min( 100, Math.max( 0, parseFloat( reference.discount_percentage || 0 ) || 0 ) )
            : Math.max( 0, parseFloat( reference.discount || 0 ) || 0 );

        this.popupCloser();
    },
    computed: {
        reference() {
            return this.popup.params.reference || {};
        },
        baseAmount() {
            const reference = this.reference;

            if ( this.type === 'product' ) {
                return Math.max( 0, ( Number( reference.total_price ) || 0 ) + ( Number( reference.discount ) || 0 ) );
            }

            return Math.max( 0, ( Number( reference.total ) || 0 ) + ( Number( reference.discount ) || 0 ) );
        },
        appliedDiscount() {
            const value = parseFloat( this.finalValue ) || 0;
            const discount = this.mode === 'percentage'
                ? ( this.baseAmount * Math.min( 100, Math.max( 0, value ) ) ) / 100
                : Math.max( 0, value );

            return Math.min( this.baseAmount, Math.max( 0, discount ) );
        },
        afterDiscountAmount() {
            return Math.max( 0, this.baseAmount - this.appliedDiscount );
        },
        roundOffAmount() {
            const total = Number( this.reference.total ) || 0;
            return total > 0 ? Math.max( 0, total - Math.floor( total ) ) : 0;
        },
        canRoundOff() {
            return this.type === 'cart' && ! this.reference.disable_flat && Number( this.reference.total ) > 0;
        },
        hasFraction() {
            return this.roundOffAmount > 0.000001;
        }
    },
    methods: {
        __,
        nsCurrency,
        popupResolver,
        popupCloser,

        roundOff() {
            if ( ! this.canRoundOff || ! this.hasFraction ) {
                return;
            }

            if ( this.roundOffApplied ) {
                this.roundOffApplied = false;
                this.mode = this.roundOffPreviousMode;
                this.finalValue = this.roundOffPreviousValue;
                return;
            }

            const existingDiscount = Number( this.reference.discount ) || 0;

            this.roundOffPreviousMode    =   this.mode;
            this.roundOffPreviousValue   =   this.finalValue;
            this.roundOffApplied         =   true;
            this.mode                    =   'flat';
            this.finalValue              =   Math.max( 0, existingDiscount + this.roundOffAmount );
        },

        submitValue() {
            const value = parseFloat( this.finalValue ) || 0;

            this.popup.params.onSubmit({
                discount_type           :   this.mode,
                discount_percentage     :   this.mode === 'percentage' ? Math.min( 100, Math.max( 0, value ) ) : undefined,
                discount                :   this.mode === 'flat' ? Math.max( 0, value ) : undefined
            });

            this.popup.close();
        },
        
        setPercentageType( mode ) {
            if ( this.mode === mode ) {
                return;
            }

            this.roundOffApplied = false;
            this.mode = mode;
            this.finalValue = 0;
        },
        closePopup() {
            this.popup.close();
        },

        inputValue( key ) {
            let value = key;

            this.roundOffApplied = false;

            if ( this.mode === 'percentage' ) {
                value = parseFloat( value );

                if ( isNaN( value ) ) {
                    value = 0;
                }

                value = Math.min( 100, Math.max( 0, value ) );
            }

            this.finalValue = value;
        }
    }
}
</script>