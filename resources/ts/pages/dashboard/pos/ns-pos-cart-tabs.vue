<template>
    <div
        id="pos-cart-tabs"
        class="w-9 h-full flex flex-col items-center gap-1 px-0.5 py-1 border-r border-box-edge shrink-0 overflow-y-auto overflow-x-hidden">
        <div
            v-for="( tab, index ) of state.tabs"
            :key="tab.id"
            :id="'pos-cart-tab-' + ( index + 1 )"
            @click="selectTab( tab.id )"
            :class="tab.id === state.activeTabId ? 'bg-input-button border-primary' : 'bg-input border-box-edge'"
            class="pos-cart-tab-item w-full flex flex-col items-center gap-1 px-0.5 py-1 rounded border cursor-pointer shrink-0 text-[11px] text-fontcolor">
            <span
                v-if="editingId !== tab.id"
                @click.stop="startRename( tab )"
                class="pos-cart-tab-label"
                :title="__( 'Click to rename' ) + ': ' + tabDisplayName( tab )">{{ tabDisplayName( tab ) }}</span>
            <input
                v-else
                v-model="editName"
                @click.stop
                @keyup.enter.prevent="saveRename( tab.id )"
                @keyup.esc.prevent="cancelRename()"
                @blur="saveRename( tab.id )"
                class="w-full min-w-0 px-0.5 text-[11px] text-center rounded border border-box-edge bg-input-button text-fontcolor outline-hidden" />
            <span class="opacity-80">{{ tabItemCount( tab ) }}</span>
            <ns-pos-amount :value="tabTotal( tab )" compact />
            <button
                type="button"
                @click.stop="closeTab( tab.id )"
                :disabled="state.tabs.length <= 1"
                :title="__( 'Close Cart Tab' )"
                class="shrink-0 px-0.5 hover:text-error-secondary disabled:opacity-30">
                <i class="las la-times"></i>
            </button>
        </div>
        <button
            id="pos-cart-tab-add"
            type="button"
            @click="createTab()"
            :disabled="! canCreateTab"
            :title="__( 'New Cart Tab' )"
            class="shrink-0 w-full h-7 flex items-center justify-center rounded border border-box-edge bg-input hover:bg-input-button disabled:opacity-40">
            <i class="las la-plus"></i>
        </button>
    </div>
</template>

<style scoped>
.pos-cart-tab-label {
    writing-mode: vertical-rl;
    text-orientation: upright;
    font-size: 10px;
    line-height: 1.1;
    max-height: 3.5rem;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.pos-cart-tab-item :deep(.ns-pos-amount) {
    flex-direction: column;
    gap: 0;
    font-size: 10px;
    line-height: 1.15;
    text-align: center;
}
</style>

<script lang="ts">
import { __ } from '~/libraries/lang';

declare const POS, nsHotPress;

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
        tabItemCount( tab ) {
            return POS.cartTabs.tabItemCount( tab );
        },
        tabTotal( tab ) {
            return POS.cartTabs.tabTotal( tab );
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
