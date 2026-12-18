<template>
    <div class="shadow-xl ns-box w-[85.71vw] md:w-[57.14vw] lg:w-[42.86vw] max-h-[80vh] overflow-hidden flex flex-col">
        <div class="p-2 flex justify-between border-b items-center ns-box-header">
            <span class="text-semibold text-font">{{ __( 'Import Category Templates' ) }}</span>
            <div>
                <ns-close-button @click="close()"></ns-close-button>
            </div>
        </div>

        <div class="p-2 text-sm text-fontcolor border-b">
            {{ __( 'Choose a template to add its categories to the current store. Existing categories are skipped.' ) }}
        </div>

        <div v-if="! hasLoaded" class="py-10 flex-auto overflow-y-auto flex items-center justify-center">
            <ns-spinner size="24" border="8"></ns-spinner>
        </div>

        <div v-if="hasLoaded && result === null" class="flex-auto overflow-y-auto p-2">
            <div v-if="templates.length === 0" class="p-4 text-center text-fontcolor">
                {{ __( 'No templates are available.' ) }}
            </div>
            <div v-for="template of templates" :key="template.id"
                class="border border-box-edge rounded-lg p-3 mb-2 flex items-center justify-between">
                <div class="flex flex-col">
                    <h3 class="font-semibold text-fontcolor">{{ template.name }}</h3>
                    <p class="text-sm text-fontcolor">{{ template.description }}</p>
                    <span class="text-xs text-fontcolor">{{ __( 'Categories' ) }}: {{ template.categoryCount }}</span>
                </div>
                <div>
                    <ns-button @click="apply( template )" type="info" :disabled="isApplying">
                        {{ __( 'Import' ) }}
                    </ns-button>
                </div>
            </div>
        </div>

        <div v-if="result !== null" class="flex-auto overflow-y-auto p-4">
            <h3 class="font-semibold text-fontcolor mb-2">{{ __( 'Import Result' ) }}</h3>
            <p class="text-fontcolor">{{ result.message }}</p>
            <ul class="ns-vertical-menu mt-2" v-if="result.createdCategories.length > 0">
                <li class="p-2 border-b border-box-edge text-fontcolor" v-for="category of result.createdCategories" :key="'c-' + category.id">
                    <i class="las la-plus text-success mr-1"></i> {{ category.name }}
                </li>
            </ul>
            <p class="text-sm text-fontcolor mt-2" v-if="result.skippedCount > 0">
                {{ __( 'Skipped (already exist)' ) }}: {{ result.skippedCount }}
            </p>
            <div class="flex justify-end mt-4">
                <ns-button @click="close()" type="info">{{ __( 'Close' ) }}</ns-button>
            </div>
        </div>
    </div>
</template>
<script>
import { nsHttpClient, nsSnackBar } from '~/bootstrap';
import { __ } from '~/libraries/lang';
import popupCloser from '~/libraries/popup-closer';

export default {
    name: 'nsCategoryTemplatePopup',
    props: [ 'popup' ],
    data() {
        return {
            templates: [],
            hasLoaded: false,
            isApplying: false,
            result: null,
            listUrl: this.popup.params.listUrl || '/api/products/category-templates',
            applyUrl: this.popup.params.applyUrl || '/api/products/category-templates/apply'
        }
    },
    mounted() {
        this.popupCloser();
        this.loadTemplates();
    },
    methods: {
        __,
        popupCloser,
        close() {
            this.popup.close();
        },
        loadTemplates() {
            this.hasLoaded = false;
            nsHttpClient.get( this.listUrl )
                .subscribe({
                    next: response => {
                        this.templates = response?.data || [];
                        this.hasLoaded = true;
                    },
                    error: error => {
                        this.hasLoaded = true;
                        nsSnackBar.error( error?.message || __( 'Unable to load templates.' ) );
                    }
                });
        },
        apply( template ) {
            this.isApplying = true;
            nsHttpClient.post( this.applyUrl, { templateId: template.id } )
                .subscribe({
                    next: response => {
                        this.isApplying = false;
                        this.result = {
                            message: response?.message || __( 'Template imported.' ),
                            createdCategories: response?.data?.createdCategories || [],
                            skippedCount: response?.data?.skippedCount || 0
                        };
                    },
                    error: error => {
                        this.isApplying = false;
                        nsSnackBar.error( error?.message || __( 'Unable to import the template.' ) );
                    }
                });
        }
    }
}
</script>
