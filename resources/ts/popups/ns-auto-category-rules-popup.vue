<template>
    <div id="auto-category-rules-popup" class="shadow-xl ns-box w-[85.71vw] md:w-[57.14vw] lg:w-[48vw] max-h-[90vh] overflow-hidden flex flex-col">
        <div class="p-2 flex justify-between border-b items-center ns-box-header">
            <span class="font-semibold text-fontcolor">{{ __( 'Auto Category Rules' ) }}</span>
            <div>
                <ns-close-button @click="close()"></ns-close-button>
            </div>
        </div>

        <div class="flex-auto overflow-y-auto p-3 text-sm text-fontcolor">
            <div class="mb-3">
                <label class="block font-semibold mb-1">{{ __( 'Mode' ) }}</label>
                <div id="rules-mode" class="flex border border-box-edge rounded overflow-hidden">
                    <button @click="mode = 'include'" :class="mode === 'include' ? 'bg-tab-active brightness-75 font-bold' : 'bg-tab-inactive'" class="outline-hidden w-1/2 py-1.5">{{ __( 'Include' ) }}</button>
                    <button @click="mode = 'exclude'" :class="mode === 'exclude' ? 'bg-tab-active brightness-75 font-bold' : 'bg-tab-inactive'" class="outline-hidden w-1/2 py-1.5 border-l border-box-edge">{{ __( 'Exclude' ) }}</button>
                </div>
            </div>

            <div class="mb-3">
                <div class="flex items-center justify-between mb-1">
                    <label class="font-semibold">{{ __( 'Source Categories' ) }}</label>
                    <label class="flex items-center gap-1 cursor-pointer">
                        <input id="include-children" type="checkbox" v-model="includeChildren" />
                        <span>{{ __( 'Include Subcategories' ) }}</span>
                    </label>
                </div>
                <input id="source-category-search" v-model="search" type="text" :placeholder="__( 'Search Categories' )" class="w-full px-2 py-1 mb-1 rounded border border-box-edge bg-input text-fontcolor outline-hidden" />
                <div id="source-category-tree" class="max-h-40 overflow-y-auto border border-box-edge rounded p-1">
                    <div v-for="category of visibleTree" :key="'src-' + category.id" class="flex items-center py-0.5" :style="{ paddingLeft: category.level * 12 + 'px' }">
                        <label class="flex items-center gap-1.5 cursor-pointer">
                            <input type="checkbox" :value="category.id" v-model="sourceIds" />
                            <span>{{ category.name }}</span>
                        </label>
                    </div>
                    <div v-if="visibleTree.length === 0" class="p-2 text-center">{{ __( 'No categories available.' ) }}</div>
                </div>
            </div>

            <div class="mb-3">
                <label class="block font-semibold mb-1">{{ __( 'Target Category' ) }}</label>
                <div id="target-category-tree" class="max-h-40 overflow-y-auto border border-box-edge rounded p-1">
                    <div v-for="category of orderedCategories" :key="'tgt-' + category.id" class="flex items-center py-0.5" :style="{ paddingLeft: category.level * 12 + 'px' }">
                        <label class="flex items-center gap-1.5 cursor-pointer">
                            <input type="radio" name="auto-category-target" :value="category.id" v-model="targetId" />
                            <span>{{ category.name }}</span>
                        </label>
                    </div>
                </div>
            </div>

            <div id="rules-error" v-if="error" class="mb-3 p-2 rounded border border-error-secondary text-error-secondary">
                {{ error }}
            </div>

            <div id="rules-preview" v-if="preview !== null" class="mb-3">
                <div class="flex items-center justify-between font-semibold mb-1">
                    <span>{{ __( 'Affected Products' ) }}: {{ preview.total }}</span>
                    <span v-if="preview.total > 0" class="text-xs">
                        {{ preview.page }} / {{ Math.ceil( preview.total / preview.per_page ) }}
                    </span>
                </div>
                <div v-if="preview.items.length === 0" class="p-2 border border-box-edge rounded text-center">
                    {{ __( 'No affected products.' ) }}
                </div>
                <div v-else class="border border-box-edge rounded overflow-hidden max-h-40 overflow-y-auto">
                    <table class="w-full text-left">
                        <thead>
                            <tr class="bg-input-button">
                                <th class="p-1.5">{{ __( 'Product' ) }}</th>
                                <th class="p-1.5">{{ __( 'Barcode' ) }}</th>
                                <th class="p-1.5">{{ __( 'Current Category' ) }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="item of preview.items" :key="'p-' + item.id" class="border-t border-box-edge">
                                <td class="p-1.5">{{ item.name }}</td>
                                <td class="p-1.5">{{ item.barcode }}</td>
                                <td class="p-1.5">{{ item.category_name }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div v-if="preview.total > preview.per_page" class="flex justify-end gap-2 mt-1">
                    <ns-button @click="doPreview( preview.page - 1 )" :disabled="preview.page <= 1 || isPreviewing">{{ __( 'Previous' ) }}</ns-button>
                    <ns-button @click="doPreview( preview.page + 1 )" :disabled="preview.page >= Math.ceil( preview.total / preview.per_page ) || isPreviewing">{{ __( 'Next' ) }}</ns-button>
                </div>
            </div>

            <div id="rules-result" v-if="result !== null" class="mb-3 p-2 rounded border border-info-secondary bg-input-button">
                {{ __( 'Success' ) }}: {{ result.success }} &nbsp; {{ __( 'Failed' ) }}: {{ result.failed }}
            </div>
        </div>

        <div class="p-2 border-t border-box-edge flex flex-wrap items-center justify-end gap-2">
            <ns-button @click="saveRule()" :disabled="isLoading || isPreviewing || isExecuting">{{ __( 'Save Rule' ) }}</ns-button>
            <ns-button @click="doPreview( 1 )" :disabled="! canPreview || isPreviewing || isExecuting">{{ __( 'Preview' ) }}</ns-button>
            <ns-button @click="execute()" type="info" :disabled="! canExecute || isExecuting">{{ __( 'Execute Reclassification' ) }}</ns-button>
            <ns-button @click="close()">{{ __( 'Close' ) }}</ns-button>
        </div>
    </div>
</template>
<script>
import { nsHttpClient, nsSnackBar } from '~/bootstrap';
import { __ } from '~/libraries/lang';
import { Popup } from '~/libraries/popup';
import { nsConfirmPopup } from '~/components/components';
import popupCloser from '~/libraries/popup-closer';

export default {
    name: 'nsAutoCategoryRulesPopup',
    props: [ 'popup' ],
    data() {
        return {
            rulesUrl: this.popup.params.rulesUrl || '/api/products/category-auto-rules',
            categories: [],
            mode: 'include',
            sourceIds: [],
            includeChildren: true,
            targetId: null,
            search: '',
            preview: null,
            result: null,
            error: null,
            isLoading: true,
            isPreviewing: false,
            isExecuting: false,
        };
    },
    computed: {
        orderedCategories() {
            const list = ( this.categories || [] ).map( category => ( {
                id: Number( category.id ),
                name: category.name,
                parent_id: Number( category.parent_id ) || 0,
                level: 0,
            } ) );

            const byId = new Map( list.map( category => [ category.id, category ] ) );
            const depthOf = ( category, seen = new Set() ) => {
                if ( category.parent_id > 0 && byId.has( category.parent_id ) && ! seen.has( category.id ) ) {
                    seen.add( category.id );
                    return 1 + depthOf( byId.get( category.parent_id ), seen );
                }

                return 0;
            };

            list.forEach( category => category.level = depthOf( category ) );

            const rootKey = category => (
                category.parent_id > 0 && byId.has( category.parent_id ) ? category.parent_id : category.id
            );

            return list.sort( ( a, b ) => (
                rootKey( a ) - rootKey( b ) || a.level - b.level || a.id - b.id
            ) );
        },
        visibleTree() {
            const query = ( this.search || '' ).trim().toLowerCase();

            if ( ! query ) {
                return this.orderedCategories;
            }

            const byId = new Map( this.orderedCategories.map( category => [ category.id, category ] ) );
            const visibleIds = new Set();

            this.orderedCategories.forEach( category => {
                if ( ! category.name.toLowerCase().includes( query ) ) {
                    return;
                }

                let current = category;
                const seen = new Set();

                while ( current && ! seen.has( current.id ) ) {
                    seen.add( current.id );
                    visibleIds.add( current.id );
                    current = current.parent_id > 0 ? byId.get( current.parent_id ) : null;
                }
            } );

            return this.orderedCategories.filter( category => visibleIds.has( category.id ) );
        },
        targetName() {
            const category = this.orderedCategories.find( item => item.id === Number( this.targetId ) );
            return category ? category.name : '';
        },
        canPreview() {
            return this.sourceIds.length > 0 && this.targetId !== null && ! this.isLoading;
        },
        canExecute() {
            return this.preview !== null && this.preview.total > 0 && ! this.isExecuting;
        },
    },
    watch: {
        mode() {
            this.resetPreview();
        },
        sourceIds() {
            this.resetPreview();
        },
        includeChildren() {
            this.resetPreview();
        },
        targetId() {
            this.resetPreview();
        },
    },
    mounted() {
        this.popupCloser();
        this.load();
    },
    methods: {
        __,
        popupCloser,
        close() {
            this.popup.close();
        },
        resetPreview() {
            this.preview = null;
            this.result = null;
            this.error = null;
        },
        selectedCategoryIds( forceChildren = false ) {
            const selected = this.sourceIds.map( id => Number( id ) );

            if ( ! forceChildren && ! this.includeChildren ) {
                return selected;
            }

            const childrenByParent = new Map();

            this.orderedCategories.forEach( category => {
                if ( category.parent_id <= 0 ) {
                    return;
                }

                if ( ! childrenByParent.has( category.parent_id ) ) {
                    childrenByParent.set( category.parent_id, [] );
                }

                childrenByParent.get( category.parent_id ).push( category.id );
            } );

            const resolved = new Set();
            const stack = [ ...selected ];

            while ( stack.length > 0 ) {
                const id = stack.pop();

                if ( resolved.has( id ) ) {
                    continue;
                }

                resolved.add( id );
                ( childrenByParent.get( id ) || [] ).forEach( child => stack.push( child ) );
            }

            return Array.from( resolved );
        },
        validateLocal() {
            if ( this.sourceIds.length === 0 ) {
                return __( 'Please select at least one source category.' );
            }

            if ( this.targetId === null ) {
                return __( 'Please select a target category.' );
            }

            if ( this.selectedCategoryIds( true ).includes( Number( this.targetId ) ) ) {
                return __( 'The target category cannot be a source category or its descendant.' );
            }

            return null;
        },
        load() {
            this.isLoading = true;

            nsHttpClient.get( '/api/crud/ns.products-categories?per_page=1000' )
                .subscribe( {
                    next: response => {
                        this.categories = Array.isArray( response?.data ) ? response.data : ( response?.data?.data || [] );
                        this.loadSavedRule();
                    },
                    error: error => {
                        this.isLoading = false;
                        nsSnackBar.error( error?.message || __( 'Unable to load categories.' ) );
                    }
                } );
        },
        loadSavedRule() {
            nsHttpClient.get( this.rulesUrl )
                .subscribe( {
                    next: response => {
                        const rule = response?.data || null;

                        if ( rule ) {
                            this.mode = rule.mode === 'exclude' ? 'exclude' : 'include';
                            this.sourceIds = ( rule.category_ids || [] ).map( id => Number( id ) );
                            this.includeChildren = rule.include_children !== false;
                            this.targetId = rule.target_category_id !== null && rule.target_category_id !== undefined
                                ? Number( rule.target_category_id )
                                : null;
                        }

                        this.isLoading = false;
                    },
                    error: error => {
                        this.isLoading = false;
                        nsSnackBar.error( error?.message || __( 'Unable to load categories.' ) );
                    }
                } );
        },
        rulePayload() {
            return {
                mode: this.mode,
                category_ids: this.sourceIds.map( id => Number( id ) ),
                include_children: this.includeChildren,
                target_category_id: this.targetId === null ? null : Number( this.targetId ),
            };
        },
        saveRule() {
            const validationError = this.validateLocal();

            if ( validationError ) {
                this.error = validationError;
                return;
            }

            this.error = null;

            nsHttpClient.put( this.rulesUrl, this.rulePayload() )
                .subscribe( {
                    next: response => {
                        if ( response?.status === 'error' ) {
                            this.error = response.message;
                            return;
                        }

                        nsSnackBar.success( response?.message || __( 'The category rule has been saved.' ) );
                    },
                    error: error => {
                        this.error = error?.message || __( 'Unable to save the rule.' );
                    }
                } );
        },
        doPreview( page = 1 ) {
            const validationError = this.validateLocal();

            if ( validationError ) {
                this.error = validationError;
                this.preview = null;
                return;
            }

            this.error = null;
            this.isPreviewing = true;

            nsHttpClient.post( this.rulesUrl + '/preview', {
                ...this.rulePayload(),
                page,
                per_page: 15,
            } ).subscribe( {
                next: response => {
                    this.isPreviewing = false;

                    if ( response?.status === 'error' ) {
                        this.error = response.message;
                        this.preview = null;
                        return;
                    }

                    this.preview = response?.data || null;
                },
                error: error => {
                    this.isPreviewing = false;
                    this.error = error?.message || __( 'Unable to preview affected products.' );
                }
            } );
        },
        execute() {
            if ( ! this.canExecute ) {
                return;
            }

            const message = __( 'This will move {count} products to "{category}". Continue?' )
                .replace( '{count}', this.preview.total )
                .replace( '{category}', this.targetName );

            Popup.show( nsConfirmPopup, {
                title: __( 'Reclassification Confirmation' ),
                message,
                onAction: ( confirmed ) => {
                    if ( ! confirmed ) {
                        return;
                    }

                    this.performExecute();
                }
            } );
        },
        performExecute() {
            const validationError = this.validateLocal();

            if ( validationError ) {
                this.error = validationError;
                return;
            }

            this.error = null;
            this.isExecuting = true;

            nsHttpClient.post( this.rulesUrl + '/execute', this.rulePayload() )
                .subscribe( {
                    next: response => {
                        this.isExecuting = false;

                        if ( response?.status === 'error' ) {
                            this.error = response.message;
                            return;
                        }

                        this.result = response?.data || null;
                        nsSnackBar.success( response?.message || __( 'Products have been reclassified.' ) );

                        if ( typeof this.popup.params.onRefresh === 'function' ) {
                            this.popup.params.onRefresh();
                        }

                        this.doPreview( 1 );
                    },
                    error: error => {
                        this.isExecuting = false;
                        this.error = error?.message || __( 'Unable to execute reclassification.' );
                    }
                } );
        },
    }
}
</script>
