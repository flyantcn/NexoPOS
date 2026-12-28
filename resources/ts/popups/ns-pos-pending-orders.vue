<template>
    <div class="flex flex-auto flex-col overflow-hidden">
        <div class="p-1">
            <div class="flex rounded border-2 input-group info">
                <input @keyup.enter="searchOrder()" v-model="searchField" type="text" class="p-2 outline-hidden flex-auto">
                <button @click="searchOrder()" class="w-16 md:w-24">
                    <i class="las la-search"></i>
                    <span class="mr-1 hidden md:visible">{{ __( 'Search' ) }}</span>
                </button>
            </div>
        </div>
        <div class="overflow-y-auto flex flex-auto">
            <div class="flex p-2 flex-auto flex-col overflow-y-auto">
                <div :data-order-id="order.id" :class="selectedOrderId === order.id ? 'elevation-surface info' : ''" class="border-b ns-box-body w-full py-2 ns-order-line cursor-pointer" v-for="order of orders" :key="order.id" @click="selectOrder( order )">
                    <div v-if="editingId === order.id && editingField === 'title'" class="flex gap-1 mb-1" @click.stop>
                        <input v-model="editValue" @keyup.enter="submitDetail( order, 'title' )" type="text" class="p-1 border outline-hidden flex-auto" :placeholder="__( 'Order title' )">
                        <button @click="submitDetail( order, 'title' )" class="info outline-hidden px-2 py-1" :disabled="savingDetail">{{ __( 'Save' ) }}</button>
                        <button @click="cancelEdit()" class="outline-hidden px-2 py-1">{{ __( 'Cancel' ) }}</button>
                    </div>
                    <h3 v-else class="text-fontcolor">{{ order.title || __( 'Untitled Order' ) }}</h3>

                    <template v-if="editingId === order.id && editingField === 'note'">
                        <div class="mt-1" @click.stop>
                            <textarea v-model="editValue" rows="2" class="p-1 border outline-hidden w-full" :placeholder="__( 'Order note' )"></textarea>
                            <div class="flex justify-end gap-1 mt-1">
                                <button @click="submitDetail( order, 'note' )" class="info outline-hidden px-2 py-1" :disabled="savingDetail">{{ __( 'Save' ) }}</button>
                                <button @click="cancelEdit()" class="outline-hidden px-2 py-1">{{ __( 'Cancel' ) }}</button>
                            </div>
                        </div>
                    </template>
                    <p v-else-if="order.note" class="text-xs text-font truncate" :title="order.note">{{ order.note }}</p>

                    <div class="px-2" v-if="editingId !== order.id">
                        <div class="flex flex-wrap -mx-4">
                            <div class="w-full md:w-1/2 px-2">
                                <p v-for="(line,key) of columns.leftColumn" :key="key" class="text-sm text-font"><strong>{{ line.label }}</strong> : {{ line.value( order ) }}</p>
                            </div>
                            <div class="w-full md:w-1/2 px-2">
                                <p v-for="(line,key) of columns.rightColumn" :key="key" class="text-sm text-font"><strong>{{ line.label }}</strong> : {{ line.value( order ) }}</p>
                            </div>
                        </div>
                    </div>
                    <div class="flex justify-end w-full mt-2" v-if="editingId !== order.id" @click.stop>
                        <div class="flex flex-wrap rounded-lg overflow-hidden ns-buttons">
                            <template v-if="! readonly">
                                <button @click="startEdit( order, 'title' )" class="info outline-hidden px-2 py-1"><i class="las la-pen"></i> {{ __( 'Rename' ) }}</button>
                                <button @click="startEdit( order, 'note' )" class="info outline-hidden px-2 py-1"><i class="las la-sticky-note"></i> {{ __( 'Note' ) }}</button>
                                <button @click="proceedOpenOrder( order )" class="success outline-hidden px-2 py-1"><i class="las la-lock-open"></i> {{ __( 'Open' ) }}</button>
                            </template>
                            <button @click="printOrder( order )" class="warning outline-hidden px-2 py-1"><i class="las la-print"></i> {{ __( 'Print' ) }}</button>
                        </div>
                    </div>
                </div>
                <div v-if="orders.length === 0" class="h-full v-full items-center justify-center flex">
                    <h3 class="text-semibold text-font">{{ __( 'Nothing to display...' ) }}</h3>
                </div>
            </div>
        </div>
    </div>
</template>
<script lang="ts">
import { __ } from '~/libraries/lang';
import popupCloser from '~/libraries/popup-closer';
import { nsCurrency } from "~/filters/currency";

declare const nsHooks;

export default {
    props: [ 'orders', 'selectedOrderId', 'saveDetail', 'readonly' ],
    data() {
        return {
            searchField: '',
            editingId: null,
            editingField: null,
            editValue: '',
            savingDetail: false,
            columns: {
                rightColumn: [],
                leftColumn: []
            }
        }
    },
    watch: {
        orders() {
            this.$nextTick(() => {
                nsHooks.doAction( 'ns-pos-pending-orders-refreshed', this.orders.map( order => {
                    return {
                    order,
                    dom: document.querySelector( `[data-order-id="${order.id}"]` )
                    }
                }));
            });
        }
    },
    
    mounted() {

        this.columns.leftColumn    =   nsHooks.applyFilters( 'ns-pending-orders-left-column', [
            {
                label: __( 'Code' ),
                value: ( order ) => order.code
            }, {
                label: __( 'Cashier' ),
                value: ( order ) => order.user_username
            }, {
                label: __( 'Total' ),
                value: ( order ) => this.formatOrderAmount( order.total )
            }, {
                label: __( 'Tendered' ),
                value: ( order ) => this.formatOrderAmount( order.tendered )
            },
        ]);

        this.columns.rightColumn    =   nsHooks.applyFilters( 'ns-pending-orders-right-column', [
            {
                label: __( 'Customer' ),
                value: ( order ) => `${order.customer_first_name} ${order.customer_last_name}`
            }, {
                label: __( 'Date' ),
                value: ( order ) => order.created_at
            }, {
                label: __( 'Type' ),
                value: ( order ) => order.type
            }, 
        ]);

        this.popupCloser();
    },
    name: "ns-pos-pending-order",
    methods: {
        __,
        popupCloser,

        formatOrderAmount( value ) {
            if ( value === null || value === undefined ) {
                return nsCurrency( 0 );
            }

            let text = String( value ).trim();

            if ( /[A-Za-z]/.test( text ) ) {
                const numeric = text.replace( /[^\d.,-]/g, '' );
                const lastComma = numeric.lastIndexOf( ',' );
                const lastDot = numeric.lastIndexOf( '.' );

                text = lastComma > lastDot
                    ? numeric.replace( /\./g, '' ).replace( ',', '.' )
                    : numeric.replace( /,/g, '' );
            } else if ( /,\d{1,2}$/.test( text ) ) {
                text = text.replace( /\./g, '' ).replace( ',', '.' );
            } else {
                text = text.replace( /,/g, '' );
            }

            const parsed = Number( text );
            return nsCurrency( Number.isFinite( parsed ) ? parsed : 0 );
        },

        selectOrder( order ) {
            this.$emit( 'selectOrder', order );
        },
        startEdit( order, field ) {
            if ( this.readonly || this.savingDetail ) {
                return;
            }

            this.editingId      =   order.id;
            this.editingField   =   field;
            this.editValue      =   order[ field ] || '';
        },
        cancelEdit() {
            this.editingId      =   null;
            this.editingField   =   null;
            this.editValue      =   '';
        },
        async submitDetail( order, field ) {
            if ( this.savingDetail ) {
                return;
            }

            this.savingDetail   =   true;

            try {
                const saved = await this.saveDetail( order, field, this.editValue );

                if ( saved ) {
                    this.cancelEdit();
                }
            } finally {
                this.savingDetail = false;
            }
        },
        proceedOpenOrder( order ) {
            this.$emit( 'proceedOpenOrder', order );
        },
        searchOrder() {
            this.$emit( 'searchOrder', this.searchField );
        },
        printOrder( order ) {
            this.$emit( 'printOrder', order );
        }
    }
}
</script>
