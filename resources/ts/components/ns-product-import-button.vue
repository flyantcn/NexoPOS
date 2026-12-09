<template>
    <a :href="importUrl" class="flex justify-center items-center rounded-full text-sm h-10 px-3 ns-crud-button border outline-hidden">
        <i class="las la-file-import mr-1"></i> {{ __( 'Import Products' ) }}
    </a>
</template>
<script>
import { __ } from '~/libraries/lang';

export default {
    name: 'nsProductImportButton',
    computed: {
        importUrl() {
            const base = window.ns && window.ns.base_url ? window.ns.base_url.replace( /\/$/, '' ) : '';

            return base + '/dashboard/products/import';
        },
    },
    methods: {
        __
    }
}
</script>
