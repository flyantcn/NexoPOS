<template>
    <a href="#" @click.prevent="openPopup" class="flex justify-center items-center rounded-full text-sm h-10 px-3 ns-crud-button border outline-hidden cursor-pointer">
        <i class="las la-broom mr-1"></i> {{ __( 'Category Cleanup' ) }}
    </a>
</template>
<script>
import { Popup } from '~/libraries/popup';
import nsCategoryCleanupPopup from '~/popups/ns-category-cleanup-popup.vue';
import { __ } from '~/libraries/lang';

export default {
    name: 'nsCategoryCleanupButton',
    props: [ 'config' ],
    methods: {
        __,
        openPopup() {
            Popup.show( nsCategoryCleanupPopup, {
                cleanupUrl: this.config?.categoryCleanupUrl || '/api/products/categories/cleanup',
                canDelete: Boolean( this.config?.canDeleteCategories ),
                onRefresh: () => this.$emit( 'refresh' )
            });
        }
    }
}
</script>
