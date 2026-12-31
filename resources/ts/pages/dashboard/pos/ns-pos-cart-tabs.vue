<template>
    <div
        id="pos-cart-tabs"
        class="w-14 h-full flex flex-col items-center gap-1.5 px-1 py-2 border-r border-box-edge bg-input/40 shrink-0 overflow-y-auto overflow-x-hidden">
        <div
            v-for="( tab, index ) of state.tabs"
            :key="tab.id"
            :id="'pos-cart-tab-' + ( index + 1 )"
            @click="selectTab( tab.id )"
            :class="tab.id === state.activeTabId ? 'bg-input-button border-primary shadow-sm' : 'bg-input border-box-edge hover:bg-input-button/60'"
            class="pos-cart-tab-item w-full flex flex-col items-center gap-1.5 px-1 py-2 rounded-md border cursor-pointer shrink-0 text-fontcolor transition-colors">
            <span
                v-if="editingId !== tab.id"
                @click.stop="startRename( tab )"
                class="pos-cart-tab-label font-semibold tracking-wide"
                :title="__( 'Click to rename' ) + ': ' + tabDisplayName( tab )">{{ tab.name }}</span>
            <input
                v-else
                v-model="editName"
                @click.stop
                @keyup.enter.prevent="saveRename( tab.id )"
                @keyup.esc.prevent="cancelRename()"
                @blur="saveRename( tab.id )"
                class="w-full min-w-0 px-1 text-[11px] text-center rounded border border-box-edge bg-input-button text-fontcolor outline-hidden" />
            <span
                class="pos-cart-tab-count px-1.5 py-0.5 rounded-full bg-primary/10 text-[10px] font-semibold leading-none"
                :title="__( 'Items' )">{{ tabKinds( tab ) }}-{{ tabItemCount( tab ) }}</span>
            <span
                class="pos-cart-tab-amount text-[10px] font-semibold whitespace-nowrap"
                :title="__( 'Total' )">{{ formatAmount( tabTotal( tab ) ) }}</span>
            <button
                type="button"
                @click.stop="closeTab( tab.id )"
                :disabled="state.tabs.length <= 1"
                :title="__( 'Close Cart Tab' )"
                class="shrink-0 w-4 h-4 flex items-center justify-center rounded opacity-50 hover:opacity-100 hover:bg-error-primary/10 hover:text-error-secondary disabled:opacity-20">
                <i class="las la-times"></i>
            </button>
        </div>
        <button
            id="pos-cart-tab-add"
            type="button"
            @click="createTab()"
            :disabled="! canCreateTab"
            :title="__( 'New Cart Tab' )"
            class="shrink-0 w-full h-8 flex items-center justify-center rounded-md border border-dashed border-box-edge bg-input hover:bg-input-button hover:border-primary disabled:opacity-40 transition-colors">
            <i class="las la-plus"></i>
        </button>
    </div>
</template>

<style scoped>
.pos-cart-tabs-rail,
#pos-cart-tabs {
    scrollbar-width: thin;
}

.pos-cart-tab-label {
    writing-mode: vertical-rl;
    text-orientation: upright;
    font-size: 11px;
    line-height: 1.2;
    max-height: 3.75rem;
    overflow: hidden;
    white-space: nowrap;
}

.pos-cart-tab-amount {
    color: var(--success-primary, inherit);
}
</style>

<script lang="ts">
import { __ } from '~/libraries/lang';

declare const POS, nsHotPress, ns;

export default {
    name: 'ns-pos-cart-tabs',
    data() {
        return {
            state: { tabs: [], activeTabId: null },
            editingId: null,
            editName: '',
            tabsSubscriber: null,
        };
    },
    computed: {
        canCreateTab() {
            return this.state.tabs.length < 9;
        },
    },
    methods: {
        __,
        selectTab( id ) {
            return POS.cartTabs.switchTo( id );
        },
        createTab() {
            this.cancelRename();
            return POS.cartTabs.createTab();
        },
        closeTab( id ) {
            this.cancelRename();
            return POS.cartTabs.closeTab( id );
        },
        startRename( tab ) {
            if ( tab.id !== this.state.activeTabId ) {
                this.selectTab( tab.id );
                return;
            }
            this.editingId = tab.id;
            this.editName = tab.name;
        },
        saveRename( id ) {
            if ( this.editingId === id ) {
                POS.cartTabs.renameTab( id, this.editName );
                this.editingId = null;
            }
        },
        cancelRename() {
            this.editingId = null;
        },
        tabDisplayName( tab ) {
            return POS.cartTabs.tabDisplayName( tab );
        },
        tabKinds( tab ) {
            return POS.cartTabs.tabKinds( tab );
        },
        tabItemCount( tab ) {
            return POS.cartTabs.tabItemCount( tab );
        },
        tabTotal( tab ) {
            return POS.cartTabs.tabTotal( tab );
        },
        formatAmount( value ) {
            const amount = Number( value ) || 0;
            const decimal = ( typeof ns !== 'undefined' ? ns.currency?.ns_currency_decimal_separator : '.' ) || '.';
            const [ integer, fraction ] = amount.toFixed( 2 ).split( '.' );
            const cleanFraction = fraction.replace( /0+$/, '' );
            const grouped = integer.replace( /\B(?=(\d{3})+(?!\d))/g, ',' );
            return `${ grouped }${ cleanFraction ? decimal + cleanFraction : '' }元`;
        },
    },
    mounted() {
        this.tabsSubscriber = POS.cartTabs.state.subscribe( state => this.state = state );

        for ( let index = 1; index <= 9; index++ ) {
            nsHotPress
                .create( `ns_pos_cart_tab_${ index }` )
                .whenNotVisible( [ '.is-popup' ] )
                .whenPressed( `alt+${ index }`, ( event ) => {
                    event.preventDefault();
                    const tab = POS.cartTabs.tabs[ index - 1 ];
                    if ( tab ) {
                        POS.cartTabs.switchTo( tab.id );
                    }
                } );
        }
    },
    unmounted() {
        this.tabsSubscriber?.unsubscribe();

        for ( let index = 1; index <= 9; index++ ) {
            nsHotPress.destroy( `ns_pos_cart_tab_${ index }` );
        }
    },
};
</script>
