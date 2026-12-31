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
                <label class="block font-semibold mb-1">{{ __( 'Target Mode' ) }}</label>
                <div id="rules-target-mode" class="flex border border-box-edge rounded overflow-hidden">
                    <button @click="targetMode = 'manual'" :class="targetMode === 'manual' ? 'bg-tab-active brightness-75 font-bold' : 'bg-tab-inactive'" class="outline-hidden w-1/2 py-1.5">{{ __( 'Manual Target' ) }}</button>
                    <button @click="targetMode = 'suggested'" :class="targetMode === 'suggested' ? 'bg-tab-active brightness-75 font-bold' : 'bg-tab-inactive'" class="outline-hidden w-1/2 py-1.5 border-l border-box-edge">{{ __( 'System Suggested' ) }}</button>
                </div>
            </div>

            <div id="rules-error" v-if="error" class="mb-3 p-2 rounded border border-error-secondary text-error-secondary">
                {{ error }}
            </div>

            <div id="rules-progress" v-if="progress !== null" class="mb-3 p-2 rounded border border-box-edge bg-input">
                <div class="flex items-center justify-between text-xs mb-1">
                    <span class="font-semibold">{{ progressStageLabel() }}</span>
                    <span>{{ progress.processed || 0 }} / {{ progress.total || 0 }} ({{ progressPercentage() }}%)</span>
                </div>
                <div class="h-2 w-full overflow-hidden rounded bg-input-background">
                    <div id="rules-progress-bar" class="h-full transition-all" :class="progress.status === 'failed' ? 'bg-red-600' : ( progress.status === 'completed' ? 'bg-green-600' : 'bg-blue-600' )" :style="{ width: progressPercentage() + '%' }"></div>
                </div>
                <div id="rules-progress-text" class="mt-1 text-xs">
                    {{ __( 'Success' ) }}: {{ progress.success || 0 }} &nbsp; {{ __( 'Failed' ) }}: {{ progress.failed || 0 }}
                    <span v-if="isSuggested && progress.unmatched !== undefined"> &nbsp; {{ __( 'Unmatched' ) }}: {{ progress.unmatched }}</span>
                </div>
                <div v-if="progressError" id="rules-progress-error" class="mt-1 text-xs text-error-secondary">
                    {{ progressError }}
                    <ns-button @click="startProgressPolling()">{{ __( 'Retry' ) }}</ns-button>
                </div>
            </div>

            <div v-if="isSuggested" class="mb-3 p-2 border border-box-edge rounded bg-input-button">
                <div class="flex flex-wrap items-center gap-2 mb-2">
                    <label class="font-semibold">{{ __( 'Target Scope' ) }}</label>
                    <select id="rules-target-scope" v-model="targetScope" class="px-2 py-1 rounded border border-box-edge bg-input text-fontcolor outline-hidden">
                        <option value="standard">{{ __( 'Standard Two-Level Tree' ) }}</option>
                        <option value="legacy">{{ __( 'Legacy Categories' ) }}</option>
                    </select>
                    <ns-button @click="createGapCategories()" :disabled="isLoading || isExecuting">{{ __( 'Fill Gap Categories' ) }}</ns-button>
                    <ns-button @click="showDictionary = ! showDictionary">{{ __( 'Edit Keywords' ) }}</ns-button>
                </div>
                <div v-if="showDictionary" id="rules-dictionary" class="max-h-40 overflow-y-auto border border-box-edge rounded p-2 bg-input">
                    <div v-for="entry of dictionaryEditsList" :key="'dict-' + entry.id" class="mb-2">
                        <label class="block font-semibold text-xs mb-0.5">{{ entry.name }}</label>
                        <textarea v-model="dictionaryEdits[ entry.id ]" rows="2" class="w-full px-2 py-1 text-xs rounded border border-box-edge bg-input-button text-fontcolor outline-hidden"></textarea>
                    </div>
                    <div class="flex justify-end gap-2">
                        <ns-button @click="saveKeywordOverrides()" :disabled="isLoading">{{ __( 'Save Keywords' ) }}</ns-button>
                        <ns-button @click="resetKeywordOverrides()" :disabled="isLoading">{{ __( 'Reset Keywords' ) }}</ns-button>
                    </div>
                </div>
            </div>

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

            <div v-if="! isSuggested" class="mb-3">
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

            <div id="rules-preview" v-if="preview !== null" class="mb-3">
                <div class="flex items-center justify-between font-semibold mb-1">
                    <span>{{ __( 'Affected Products' ) }}: {{ preview.total }}</span>
                    <span v-if="preview.total > 0" class="text-xs">
                        {{ preview.page }} / {{ Math.ceil( preview.total / preview.per_page ) }}
                    </span>
                </div>
                <div v-if="isSuggested && preview.stats" class="flex flex-wrap gap-3 text-xs mb-1">
                    <span>{{ __( 'Coverage' ) }}: {{ preview.stats.coverage }}%</span>
                    <span>{{ __( 'Unmatched' ) }}: {{ preview.stats.unmatched }}</span>
                    <span>{{ __( 'High' ) }}: {{ preview.stats.confidence.high }} / {{ __( 'Medium' ) }}: {{ preview.stats.confidence.medium }} / {{ __( 'Low' ) }}: {{ preview.stats.confidence.low }}</span>
                </div>
                <div v-if="isSuggested" class="flex items-center gap-2 mb-1">
                    <label class="text-xs">{{ __( 'Confidence' ) }}</label>
                    <select id="rules-confidence-filter" v-model="confidenceFilter" class="px-2 py-1 text-xs rounded border border-box-edge bg-input text-fontcolor outline-hidden">
                        <option value="all">{{ __( 'All' ) }}</option>
                        <option value="high">{{ __( 'High' ) }}</option>
                        <option value="medium">{{ __( 'Medium' ) }}</option>
                        <option value="low">{{ __( 'Low' ) }}</option>
                        <option value="unmatched">{{ __( 'Unmatched' ) }}</option>
                    </select>
                    <ns-button id="rules-confirm-suggestions" @click="confirmSuggestions()" :disabled="suggestionsConfirmed || isExecuting">{{ __( 'Confirm Suggestions' ) }}</ns-button>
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
                                <th v-if="isSuggested" class="p-1.5">{{ __( 'Suggested Category' ) }}</th>
                                <th v-if="isSuggested" class="p-1.5">{{ __( 'Match Keyword' ) }}</th>
                                <th v-if="isSuggested" class="p-1.5">{{ __( 'Confidence' ) }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="item of preview.items" :key="'p-' + item.id" class="border-t border-box-edge">
                                <td class="p-1.5">{{ item.name }}</td>
                                <td class="p-1.5">{{ item.barcode }}</td>
                                <td class="p-1.5">{{ item.category_name }}</td>
                                <td v-if="isSuggested" class="p-1.5">
                                    <select :id="'suggestion-' + item.id" :value="suggestionSnapshot[ item.id ] !== undefined ? suggestionSnapshot[ item.id ] : ( item.suggested_category_id || '' )" @change="updateSuggestion( item.id, $event.target.value )" class="max-w-32 px-1 py-0.5 text-xs rounded border border-box-edge bg-input text-fontcolor outline-hidden">
                                        <option value="">{{ __( 'Unmatched' ) }}</option>
                                        <option v-for="target of suggestedTargetOptions" :key="'opt-' + target.id" :value="target.id">{{ target.name }}</option>
                                    </select>
                                </td>
                                <td v-if="isSuggested" class="p-1.5 text-xs">{{ item.matched_keyword || '—' }}</td>
                                <td v-if="isSuggested" class="p-1.5 text-xs">{{ confidenceLabel( item.confidence ) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div v-if="preview.total > preview.per_page" class="flex justify-end gap-2 mt-1">
                    <ns-button @click="doPreview( preview.page - 1 )" :disabled="preview.page <= 1 || isPreviewing">{{ __( 'Previous' ) }}</ns-button>
                    <ns-button @click="doPreview( preview.page + 1 )" :disabled="preview.page >= Math.ceil( preview.total / preview.per_page ) || isPreviewing">{{ __( 'Next' ) }}</ns-button>
                </div>
            </div>

            <div v-if="isSuggested && preview !== null && preview.unmatched_items && preview.unmatched_items.length > 0" id="rules-unmatched" class="mb-3">
                <div class="font-semibold mb-1">{{ __( 'Unmatched Products' ) }}: {{ preview.unmatched_total }}</div>
                <div class="border border-box-edge rounded overflow-hidden max-h-32 overflow-y-auto">
                    <table class="w-full text-left text-xs">
                        <tbody>
                            <tr v-for="item of preview.unmatched_items" :key="'unmatched-' + item.id" class="border-t border-box-edge">
                                <td class="p-1.5">{{ item.name }}</td>
                                <td class="p-1.5">{{ item.category_name }}</td>
                                <td class="p-1.5">
                                    <select :id="'unmatched-' + item.id" :value="suggestionSnapshot[ item.id ] || ''" @change="updateSuggestion( item.id, $event.target.value )" class="max-w-32 px-1 py-0.5 rounded border border-box-edge bg-input text-fontcolor outline-hidden">
                                        <option value="">{{ __( 'Unmatched' ) }}</option>
                                        <option v-for="target of suggestedTargetOptions" :key="'uopt-' + target.id" :value="target.id">{{ target.name }}</option>
                                    </select>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <div id="rules-result" v-if="result !== null" class="mb-3 p-2 rounded border border-info-secondary bg-input-button">
                {{ __( 'Success' ) }}: {{ result.success }} &nbsp; {{ __( 'Failed' ) }}: {{ result.failed }}
                <span v-if="isSuggested && result.unmatched !== undefined"> &nbsp; {{ __( 'Unmatched' ) }}: {{ result.unmatched }}</span>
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
            targetMode: 'manual',
            targetScope: 'standard',
            suggestionConfig: null,
            keywordOverrides: {},
            suggestionSnapshot: {},
            dictionaryEdits: {},
            showDictionary: false,
            confidenceFilter: 'all',
            suggestionsConfirmed: false,
            search: '',
            preview: null,
            result: null,
            error: null,
            progressToken: null,
            progress: null,
            progressError: null,
            progressTimer: null,
            progressAttempts: 0,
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
        isSuggested() {
            return this.targetMode === 'suggested';
        },
        suggestedTargetOptions() {
            return ( this.preview && this.preview.targets ) || ( this.suggestionConfig && this.suggestionConfig.targets ) || [];
        },
        dictionaryEditsList() {
            const dictionary = ( this.suggestionConfig && this.suggestionConfig.dictionary ) || [];

            return dictionary.map( entry => ( {
                id: entry.id,
                name: entry.name,
                keywords: this.dictionaryEdits[ entry.id ] !== undefined
                    ? this.dictionaryEdits[ entry.id ]
                    : ( entry.keywords || [] ).join( ', ' ),
            } ) );
        },
        canPreview() {
            if ( this.isSuggested ) {
                return this.sourceIds.length > 0 && ! this.isLoading;
            }

            return this.sourceIds.length > 0 && this.targetId !== null && ! this.isLoading;
        },
        canExecute() {
            if ( this.isSuggested ) {
                return this.preview !== null && this.preview.total > 0 && this.suggestionsConfirmed && ! this.isExecuting;
            }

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
        targetMode( value ) {
            if ( value === 'suggested' ) {
                if ( ! this.sourceIds.length ) {
                    this.sourceIds = [ 2 ];
                }
                this.loadSuggestionConfig();
            }
            this.resetPreview();
        },
        targetScope() {
            this.resetPreview();
        },
        confidenceFilter() {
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
            this.stopProgressPolling();
            this.popup.close();
        },
        resetPreview() {
            this.preview = null;
            this.result = null;
            this.error = null;
            this.suggestionsConfirmed = false;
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

            if ( this.isSuggested ) {
                return null;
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
                            this.targetMode = rule.target_mode === 'suggested' ? 'suggested' : 'manual';
                            this.targetScope = rule.target_scope === 'legacy' ? 'legacy' : 'standard';
                            this.keywordOverrides = rule.keyword_overrides || {};
                            this.suggestionSnapshot = rule.suggestion_snapshot || {};

                            if ( this.isSuggested && ! this.sourceIds.length ) {
                                this.sourceIds = [ 2 ];
                            }
                        }

                        this.isLoading = false;
                        this.loadSuggestionConfig();
                        this.resumeProgress();
                    },
                    error: error => {
                        this.isLoading = false;
                        nsSnackBar.error( error?.message || __( 'Unable to load categories.' ) );
                        this.resumeProgress();
                    }
                } );
        },
        loadSuggestionConfig() {
            if ( ! this.isSuggested ) {
                return;
            }

            nsHttpClient.get( this.rulesUrl + '/suggestion-config' )
                .subscribe( {
                    next: response => {
                        if ( response?.status === 'error' ) {
                            return;
                        }

                        this.suggestionConfig = response?.data || null;
                        this.syncDictionaryEdits();
                    },
                    error: () => {}
                } );
        },
        createGapCategories() {
            nsHttpClient.post( this.rulesUrl + '/gap-categories', {} )
                .subscribe( {
                    next: response => {
                        if ( response?.status === 'error' ) {
                            this.error = response.message;
                            return;
                        }

                        nsSnackBar.success( response?.message || __( 'Missing categories have been created.' ) );
                        this.load();
                    },
                    error: error => {
                        this.error = error?.message || __( 'Unable to create gap categories.' );
                    }
                } );
        },
        saveKeywordOverrides() {
            const overrides = {};

            Object.entries( this.dictionaryEdits || {} ).forEach( ( [ categoryId, value ] ) => {
                const keywords = String( value || '' )
                    .split( /[,，\n]/ )
                    .map( keyword => keyword.trim() )
                    .filter( keyword => keyword !== '' );

                if ( keywords.length > 0 ) {
                    overrides[ categoryId ] = keywords;
                }
            } );

            this.keywordOverrides = overrides;
            this.showDictionary = false;
            this.suggestionsConfirmed = false;
            this.resetPreview();
            nsSnackBar.success( __( 'Keyword dictionary has been saved.' ) );
        },
        syncDictionaryEdits() {
            const edits = {};

            ( ( this.suggestionConfig && this.suggestionConfig.dictionary ) || [] ).forEach( entry => {
                edits[ entry.id ] = ( entry.keywords || [] ).join( ', ' );
            } );

            this.dictionaryEdits = edits;
        },
        resetKeywordOverrides() {
            this.keywordOverrides = {};
            this.syncDictionaryEdits();
            this.showDictionary = false;
            this.suggestionsConfirmed = false;
            this.resetPreview();
            this.loadSuggestionConfig();
            nsSnackBar.success( __( 'Keyword dictionary has been reset.' ) );
        },
        confidenceLabel( confidence ) {
            if ( confidence === 'high' ) {
                return __( 'High' );
            }
            if ( confidence === 'medium' ) {
                return __( 'Medium' );
            }
            if ( confidence === 'low' ) {
                return __( 'Low' );
            }

            return __( 'Unmatched' );
        },
        updateSuggestion( productId, value ) {
            const id = Number( productId );
            const targetId = value === '' || value === null ? null : Number( value );

            this.suggestionSnapshot = { ...this.suggestionSnapshot, [ id ]: targetId };
            this.suggestionsConfirmed = false;

            if ( this.preview ) {
                const target = this.suggestedTargetOptions.find( item => Number( item.id ) === targetId );

                this.preview.items = ( this.preview.items || [] ).map( item => {
                    if ( Number( item.id ) !== id ) {
                        return item;
                    }
                    return {
                        ...item,
                        suggested_category_id: targetId,
                        suggested_category_name: target ? target.name : null,
                        matched_keyword: target ? __( 'Manual' ) : null,
                        confidence: target ? 'high' : null,
                        unmatched: ! target,
                        manual_override: true,
                    };
                } );

                this.preview.unmatched_items = ( this.preview.unmatched_items || [] ).filter( item => Number( item.id ) !== id );
            }
        },
        confirmSuggestions() {
            this.suggestionsConfirmed = true;
            nsSnackBar.success( __( 'Suggestions confirmed.' ) );
        },
        rulePayload() {
            const payload = {
                mode: this.mode,
                category_ids: this.sourceIds.map( id => Number( id ) ),
                include_children: this.includeChildren,
                target_category_id: this.targetId === null ? null : Number( this.targetId ),
            };

            if ( this.isSuggested ) {
                payload.target_mode = 'suggested';
                payload.target_scope = this.targetScope;

                if ( Object.keys( this.keywordOverrides || {} ).length > 0 ) {
                    payload.keyword_overrides = this.keywordOverrides;
                }

                if ( Object.keys( this.suggestionSnapshot || {} ).length > 0 ) {
                    payload.suggestion_snapshot = this.suggestionSnapshot;
                }
            }

            return payload;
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
            this.suggestionsConfirmed = false;
            this.isPreviewing = true;

            nsHttpClient.post( this.rulesUrl + '/preview', {
                ...this.rulePayload(),
                page,
                per_page: 15,
                ...( this.isSuggested ? { confidence: this.confidenceFilter } : {} ),
            } ).subscribe( {
                next: response => {
                    this.isPreviewing = false;

                    if ( response?.status === 'error' ) {
                        this.error = response.message;
                        this.preview = null;
                        return;
                    }

                    this.preview = response?.data || null;
                    this.suggestionsConfirmed = false;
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

            const message = this.isSuggested
                ? __( 'This will move {count} products by suggested categories. Continue?' )
                    .replace( '{count}', this.preview.total )
                : __( 'This will move {count} products to "{category}". Continue?' )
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
            this.progressError = null;
            this.isExecuting = true;

            nsHttpClient.post( this.rulesUrl + '/execute', this.rulePayload() )
                .subscribe( {
                    next: response => {
                        if ( response?.status === 'error' ) {
                            this.isExecuting = false;
                            this.error = response.message;
                            return;
                        }

                        const data = response?.data || {};
                        this.progressToken = data.token || null;
                        this.progress = {
                            status: 'queued',
                            token: this.progressToken,
                            total: Number( data.total ) || 0,
                            processed: 0,
                            success: 0,
                            failed: 0,
                        };

                        if ( this.progressToken ) {
                            this.rememberProgressToken( this.progressToken );
                            this.scrollToProgress();
                            this.startProgressPolling();
                        } else {
                            this.isExecuting = false;
                            this.error = __( 'Reclassification failed.' );
                        }
                    },
                    error: error => {
                        this.isExecuting = false;
                        this.error = error?.message || __( 'Unable to execute reclassification.' );
                    }
                } );
        },
        progressStorageKey() {
            return 'ns_auto_category_rules_progress_token';
        },
        rememberProgressToken( token ) {
            try {
                if ( typeof window !== 'undefined' && window.localStorage ) {
                    window.localStorage.setItem( this.progressStorageKey(), token );
                }
            } catch ( error ) {}
        },
        forgotProgressToken() {
            try {
                if ( typeof window !== 'undefined' && window.localStorage ) {
                    window.localStorage.removeItem( this.progressStorageKey() );
                }
            } catch ( error ) {}
        },
        storedProgressToken() {
            try {
                if ( typeof window !== 'undefined' && window.localStorage ) {
                    return window.localStorage.getItem( this.progressStorageKey() );
                }
            } catch ( error ) {}

            return null;
        },
        resumeProgress() {
            const token = this.storedProgressToken();

            if ( ! token || this.progressToken ) {
                return;
            }

            this.progressToken = token;
            this.isExecuting = true;
            this.scrollToProgress();
            this.startProgressPolling();
        },
        scrollToProgress() {
            const scroll = () => {
                const element = typeof document !== 'undefined' ? document.querySelector( '#rules-progress' ) : null;

                if ( element && typeof element.scrollIntoView === 'function' ) {
                    element.scrollIntoView( { block: 'nearest' } );
                }
            };

            if ( this.$nextTick ) {
                this.$nextTick( scroll );
            } else {
                scroll();
            }
        },
        startProgressPolling() {
            this.stopProgressPolling();
            this.progressError = null;
            this.progressAttempts = 0;
            this.progressTimer = setInterval( () => this.pollProgress(), 700 );
            this.pollProgress();
        },
        stopProgressPolling() {
            if ( this.progressTimer ) {
                clearInterval( this.progressTimer );
                this.progressTimer = null;
            }
        },
        pollProgress() {
            if ( ! this.progressToken ) {
                return;
            }

            nsHttpClient.get( this.rulesUrl + '/progress/' + encodeURIComponent( this.progressToken ) )
                .subscribe( {
                    next: response => {
                        if ( response?.status === 'error' ) {
                            this.handleProgressNetworkError();
                            return;
                        }

                        const state = response?.data || null;

                        if ( ! state ) {
                            this.handleProgressNetworkError();
                            return;
                        }

                        this.progress = state;
                        this.progressError = null;
                        this.progressAttempts = 0;

                        if ( state.status === 'completed' ) {
                            this.finishProgress( state );
                        } else if ( state.status === 'failed' ) {
                            this.failProgress( state );
                        }
                    },
                    error: () => this.handleProgressNetworkError(),
                } );
        },
        handleProgressNetworkError() {
            this.progressAttempts = ( this.progressAttempts || 0 ) + 1;

            if ( this.progressAttempts >= 10 ) {
                this.stopProgressPolling();
                this.isExecuting = false;
                this.progressError = __( 'Unable to check reclassification progress. Please retry later.' );
            }
        },
        finishProgress( state ) {
            this.stopProgressPolling();
            this.isExecuting = false;
            this.forgotProgressToken();
            this.result = {
                success: state.success,
                failed: state.failed,
                total: state.total,
                unmatched: state.unmatched,
            };
            nsSnackBar.success( __( 'Products have been reclassified.' ) );

            if ( typeof this.popup.params.onRefresh === 'function' ) {
                this.popup.params.onRefresh();
            }

            if ( this.isSuggested ) {
                this.loadSuggestionConfig();
            }

            this.doPreview( 1 );
        },
        failProgress( state ) {
            this.stopProgressPolling();
            this.isExecuting = false;
            this.forgotProgressToken();
            this.error = state.error || __( 'Reclassification failed.' );
        },
        progressPercentage() {
            const total = Number( this.progress && this.progress.total ) || 0;
            const processed = Number( this.progress && this.progress.processed ) || 0;

            if ( total <= 0 ) {
                return this.progress && this.progress.status === 'completed' ? 100 : 0;
            }

            return Math.min( 100, Math.max( 0, Math.round( processed * 100 / total ) ) );
        },
        progressStageLabel() {
            const labels = {
                queued: __( 'Queued' ),
                running: __( 'Reclassifying' ),
                completed: __( 'Completed' ),
                failed: __( 'Failed' ),
            };

            return labels[ this.progress && this.progress.status ] || __( 'Reclassification progress' );
        },
    }
}
</script>
