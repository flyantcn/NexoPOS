<template>
    <a href="#" @click.prevent="openPopup" class="flex justify-center items-center rounded-full text-sm h-10 px-3 ns-crud-button border outline-hidden cursor-pointer">
        <i class="las la-layer-group mr-1"></i> {{ __( 'Import Category Templates' ) }}
    </a>
</template>
<script>
import { Popup } from '~/libraries/popup';
import nsCategoryTemplatePopup from '~/popups/ns-category-template-popup.vue';
import { __ } from '~/libraries/lang';

export default {
    name: 'nsCategoryTemplateButton',
    props: [ 'config' ],
    methods: {
        __,
        openPopup() {
            Popup.show( nsCategoryTemplatePopup, {
                listUrl: this.config?.categoryTemplatesUrl || '/api/products/category-templates',
                applyUrl: this.config?.categoryTemplatesApplyUrl || '/api/products/category-templates/apply'
            });
        }
    }
}
</script>
