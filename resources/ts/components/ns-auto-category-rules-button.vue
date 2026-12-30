<template>
    <a href="#" @click.prevent="openPopup" class="flex justify-center items-center rounded-full text-sm h-10 px-3 ns-crud-button border outline-hidden cursor-pointer">
        <i class="las la-random mr-1"></i> {{ __( 'Auto Category Rules' ) }}
    </a>
</template>
<script>
import { Popup } from '~/libraries/popup';
import nsAutoCategoryRulesPopup from '~/popups/ns-auto-category-rules-popup.vue';
import { __ } from '~/libraries/lang';

export default {
    name: 'nsAutoCategoryRulesButton',
    props: [ 'config' ],
    methods: {
        __,
        openPopup() {
            Popup.show( nsAutoCategoryRulesPopup, {
                rulesUrl: this.config?.autoCategoryRulesUrl || '/api/products/category-auto-rules',
                onRefresh: () => this.$emit( 'refresh' )
            });
        }
    }
}
</script>
