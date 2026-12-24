<template>
    <button
        type="button"
        @click="refreshCategories"
        class="w-full flex items-center px-2 py-2 text-sm text-left"
        :title="__( 'Refresh categories' )"
    >
        <i class="las la-sync mr-2"></i>
        <span>{{ __( 'Refresh categories' ) }}</span>
    </button>
</template>
<script lang="ts">
import { __ } from '~/libraries/lang';

declare const nsEvent;

export default {
    name: 'ns-pos-grid-refresh-button',
    methods: {
        __,
        refreshCategories() {
            nsEvent.emit({ identifier: 'ns.pos.grid-refresh', value: true });
        },
    },
}
</script>
