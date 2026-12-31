<template>
    <div
        @click="clearCart()"
        id="void-button"
        :class="isEmpty() ? 'opacity-50 cursor-not-allowed' : ''"
        class="flex-shrink-0 w-1/4 flex items-center font-bold cursor-pointer justify-center text-white border-box-edge hover:bg-red-600 flex-auto">
        <i class="mr-2 text-2xl lg:text-xl las la-trash"></i>
        <span class="text-lg hidden md:inline lg:text-2xl">{{ __( 'Clear Cart' ) }}</span>
    </div>
</template>
<script>
import { Popup } from '~/libraries/popup';
import nsPosConfirmPopupVue from '~/popups/ns-pos-confirm-popup.vue';

export default {
    props: [ 'order', 'settings' ],
    data() {
        return {
            cartCount: 0,
            productSubscriber: null,
        };
    },
    methods: {
        __,

        isEmpty() {
            if ( typeof POS !== 'undefined' && POS.products && typeof POS.products.subscribe === 'function' ) {
                return this.cartCount === 0;
            }

            const products = typeof POS !== 'undefined' && POS.products && typeof POS.products.getValue === 'function'
                ? POS.products.getValue()
                : ( this.order?.products || [] );

            return ! products || products.length === 0;
        },

        clearCart() {
            if ( this.isEmpty() ) {
                return;
            }

            Popup.show( nsPosConfirmPopupVue, {
                title: __( 'Clear Cart' ),
                message: __( 'Would you like to clear the current cart?' ),
                onAction: ( action ) => {
                    if ( action ) {
                        POS.resetCurrentCart();
                    }
                }
            });
        }
    },
    mounted() {
        if ( typeof POS !== 'undefined' && POS.products && typeof POS.products.subscribe === 'function' ) {
            this.productSubscriber = POS.products.subscribe( products => {
                this.cartCount = ( products || [] ).length;
            });
        }
    },
    unmounted() {
        this.productSubscriber?.unsubscribe();
    }
}
</script>
