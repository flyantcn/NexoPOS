<template>
    <a :href="importUrl" class="flex justify-center items-center rounded-full text-sm h-10 px-3 ns-crud-button border outline-hidden">
        <i class="las la-file-import mr-1"></i> {{ __( 'Import Products' ) }}
    </a>
</template>
<script>
import { __ } from '~/libraries/lang';

export default {
    name: 'nsProductImportButton',
    props: [ 'config' ],
    computed: {
        importUrl() {
            return this.config?.productImportUrl || '#';
        },
    },
    methods: {
        __
    }
}
</script>
