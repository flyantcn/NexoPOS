<template>
    <span class="ns-pos-amount" :class="{ 'ns-pos-amount--compact': compact }">
        <span v-if="code" class="ns-pos-amount-code">{{ code }}</span>
        <span class="ns-pos-amount-value">{{ amount }}</span>
    </span>
</template>

<script>
import { nsCurrency } from '~/filters/currency';

export default {
    name: 'ns-pos-amount',
    props: {
        value: {
            default: 0,
        },
        compact: {
            type: Boolean,
            default: false,
        },
        raw: {
            default: null,
        },
    },
    computed: {
        currencyPosition() {
            return typeof ns !== 'undefined' ? ns.currency?.ns_currency_position : null;
        },
        formatted() {
            if ( this.raw !== null && this.raw !== undefined ) {
                const zero  =   nsCurrency( 0 );

                if ( this.currencyPosition === 'after' ) {
                    return `${this.raw}${zero.replace( /^[\d\-+.,]+/, '' )}`;
                }

                return `${zero.replace( /[\d\-+.,]+$/, '' )}${this.raw}`;
            }

            const text      =   nsCurrency( this.value );
            const decimal   =   ( typeof ns !== 'undefined' ? ns.currency?.ns_currency_decimal_separator : '.' ) || '.';
            const parts     =   text.split( decimal );

            if ( parts.length === 2 ) {
                const fraction  =   parts[ 1 ].replace( /0+$/, '' );
                return fraction.length > 0 ? `${parts[ 0 ]}${decimal}${fraction}` : parts[ 0 ];
            }

            return text;
        },
        code() {
            if ( this.currencyPosition === 'after' ) {
                const match =   this.formatted.match( /^([\s\S]*?)([^\d\-+.,]+)$/ );
                return match ? match[ 2 ] : '';
            }

            const match     =   this.formatted.match( /^([^\d\-+.,]+)([\s\S]*)$/ );
            return match ? match[ 1 ] : '';
        },
        amount() {
            if ( this.currencyPosition === 'after' && this.code ) {
                return this.formatted.slice( 0, -this.code.length );
            }

            const match     =   this.formatted.match( /^([^\d\-+.,]+)([\s\S]*)$/ );
            return match ? match[ 2 ] : this.formatted;
        },
    },
};
</script>

<style scoped>
.ns-pos-amount {
    display: inline-flex;
    align-items: baseline;
    gap: clamp(0.25em, 0.8vw, 0.75em);
    white-space: nowrap;
}
</style>
