<script>
import { Popup } from '~/libraries/popup';
import nsPosPendingOrdersPopup from '~/popups/ns-pos-pending-orders-popup.vue';
import { __ } from '~/libraries/lang';

export default {
    name: 'ns-pos-pending-orders-button',
    methods: {
        __,

        openPendingOrdersPopup() {
            Popup.show( nsPosPendingOrdersPopup );
        }
    },
}
</script>
<template>
    <div @click="openPendingOrdersPopup()" id="orders-button" class="flex-shrink-0 w-1/4 flex items-center font-bold cursor-pointer justify-center text-white border-r border-pos-button-edge bg-warning-secondary hover:bg-warning-tertiary flex-auto">
        <i class="mr-2 text-2xl lg:text-xl las la-list-alt"></i>
        <span class="text-lg hidden md:inline lg:text-2xl">{{ __( 'Orders' ) }}</span>
    </div>
</template>