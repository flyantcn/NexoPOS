<template>
    <div class="flex items-center px-2 py-1 text-sm">
        <label for="pos-product-sort-dropdown" class="mr-2 shrink-0">{{ __( 'Sort' ) }}</label>
        <select
            id="pos-product-sort-dropdown"
            v-model="sortBy"
            @change="applySort"
            class="border rounded px-2 py-1 text-sm flex-auto"
        >
            <option value="default">{{ __( 'Default' ) }}</option>
            <option value="price_asc">{{ __( 'Price: Low to High' ) }}</option>
            <option value="sales_volume_desc">{{ __( '销量从高到低' ) }}</option>
            <option value="sales_amount_desc">{{ __( '销售额从高到低' ) }}</option>
        </select>
    </div>
</template>
<script lang="ts">
import { __ } from '~/libraries/lang';

declare const POS, nsEvent;

export default {
    name: 'ns-pos-grid-sort-control',
    data() {
        return {
            sortBy: ( POS && POS.gridSortBy ) || 'default',
        };
    },
    methods: {
        __,
        applySort() {
            nsEvent.emit({ identifier: 'ns.pos.grid-sort-changed', value: this.sortBy });
        },
    },
}
</script>
