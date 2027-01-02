<template>
    <div id="category-cleanup-popup" class="shadow-xl ns-box w-[92vw] md:w-[80vw] lg:w-[64vw] max-h-[90vh] overflow-hidden flex flex-col">
        <div class="border-b border-box-edge p-2 flex items-center justify-between ns-box-header">
            <h3 class="font-semibold text-fontcolor">{{ __( 'Category Cleanup' ) }}</h3>
            <ns-close-button @click="close()"></ns-close-button>
        </div>

        <div class="flex-auto min-h-0 overflow-y-auto p-3 text-sm text-fontcolor ns-box-body">
            <div id="cleanup-mode-note" class="mb-3 p-2 rounded border border-box-edge bg-input text-xs">
                {{ __( 'By default, cleanup only disables categories: they are hidden from the POS category list but can be re-enabled later. Deletion is only available for empty store-owned categories with no references and cannot be undone.' ) }}
            </div>

            <div v-if="error" id="cleanup-error" class="mb-2 p-2 rounded text-xs bg-red-100 text-red-700">{{ error }}</div>

            <div id="cleanup-summary" class="grid grid-cols-2 md:grid-cols-4 gap-2 text-xs mb-3" v-if="summary.total !== undefined">
                <div class="p-2 rounded bg-input border border-box-edge">{{ __( 'Total Categories' ) }}: <b>{{ summary.total }}</b></div>
                <div class="p-2 rounded bg-input border border-box-edge">{{ __( 'Cleanable' ) }}: <b>{{ summary.cleanable }}</b> ({{ __( 'Empty' ) }} {{ summary.empty }} / {{ __( 'Noise Empty' ) }} {{ summary.noise_empty }})</div>
                <div class="p-2 rounded bg-input border border-box-edge">{{ __( 'Noise With Products' ) }}: <b>{{ summary.noise_has_products }}</b> / {{ __( 'Possible Duplicates' ) }}: <b>{{ summary.duplicate }}</b></div>
                <div class="p-2 rounded bg-input border border-box-edge">{{ __( 'In Use' ) }}: <b>{{ summary.in_use }}</b> / {{ __( 'Platform Locked' ) }}: <b>{{ summary.platform }}</b></div>
            </div>

            <div class="flex items-center gap-2 mb-2">
                <input id="cleanup-search" v-model="search" type="text" :placeholder="__( 'Search categories' )" class="flex-1 px-2 py-1 text-xs rounded border border-box-edge bg-input text-fontcolor outline-hidden" />
                <select id="cleanup-kind-filter" v-model="kindFilter" class="px-2 py-1 text-xs rounded border border-box-edge bg-input text-fontcolor outline-hidden">
                    <option value="all">{{ __( 'All Types' ) }}</option>
                    <option v-for="kind of kinds" :key="kind" :value="kind">{{ kindLabel( kind ) }}</option>
                </select>
                <span id="cleanup-selected-count" class="text-xs whitespace-nowrap">{{ __( 'Selected' ) }}: {{ selectedIds.length }}</span>
            </div>

            <div id="cleanup-list" class="overflow-y-auto max-h-[32vh] border border-box-edge rounded bg-input">
                <table class="w-full text-xs">
                    <thead class="sticky top-0 bg-input-button">
                        <tr>
                            <th class="w-8 px-2 py-1"></th>
                            <th class="text-left px-2 py-1">{{ __( 'Category' ) }}</th>
                            <th class="text-right px-2 py-1">{{ __( 'Products' ) }}</th>
                            <th class="text-left px-2 py-1">{{ __( 'Type' ) }}</th>
                            <th class="text-left px-2 py-1">{{ __( 'Suggested Action' ) }}</th>
                            <th class="text-left px-2 py-1">{{ __( 'Reason' ) }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="item of filteredItems" :key="'cleanup-' + item.id" :id="'cleanup-row-' + item.id" class="border-t border-box-edge">
                            <td class="px-2 py-1 text-center">
                                <input type="checkbox" class="cleanup-check" :value="item.id" v-model="selectedIds" :disabled="! item.can_disable" />
                            </td>
                            <td class="px-2 py-1">{{ item.name }} <span class="opacity-60">#{{ item.id }}</span></td>
                            <td class="px-2 py-1 text-right">{{ item.products_count }}</td>
                            <td class="px-2 py-1"><span class="px-1.5 py-0.5 rounded" :class="kindClass( item.analysis_kind )">{{ kindLabel( item.analysis_kind ) }}</span></td>
                            <td class="px-2 py-1">{{ actionLabel( item.recommended_action ) }}</td>
                            <td class="px-2 py-1 opacity-80">{{ item.reason }}</td>
                        </tr>
                        <tr v-if="isLoading && filteredItems.length === 0">
                            <td colspan="6" class="px-2 py-3 text-center opacity-60">{{ __( 'Loading...' ) }}</td>
                        </tr>
                        <tr v-if="! isLoading && filteredItems.length === 0">
                            <td colspan="6" class="px-2 py-3 text-center opacity-60">{{ __( 'No matching categories.' ) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="border-t border-box-edge p-3 ns-box-footer">
            <div class="flex flex-wrap items-center gap-3 text-xs mb-2">
                <label class="flex items-center gap-1 cursor-pointer">
                    <input id="cleanup-action-disable" type="radio" value="disable" v-model="action" />
                    <span>{{ __( 'Disable' ) }} ({{ __( 'hide from POS, reversible' ) }})</span>
                </label>
                <label class="flex items-center gap-1" :class="deleteAllowed ? 'cursor-pointer' : 'opacity-60 cursor-not-allowed'">
                    <input id="cleanup-action-delete" type="radio" value="delete" :checked="action === 'delete'" :disabled="! deleteAllowed" @change="chooseAction( 'delete' )" />
                    <span>{{ __( 'Delete' ) }} ({{ __( 'permanent, unrecoverable' ) }})</span>
                </label>
                <span v-if="! deleteAllowed" id="cleanup-delete-hint" class="text-red-600">{{ deleteDisabledReason }}</span>
            </div>
            <p v-if="action === 'disable' && selectedHasProducts" id="cleanup-disable-warning" class="text-xs text-amber-700 mb-2">{{ __( 'Products in disabled categories will not appear under POS category filters, but remain findable via search or barcode.' ) }}</p>

            <div v-if="result" id="cleanup-result" class="mb-2 p-2 rounded text-xs bg-input border border-box-edge">
                <div id="cleanup-result-summary" class="font-semibold">
                    <template v-if="result.action === 'delete'">
                        {{ __( 'Deleted' ) }}: {{ result.success }} {{ __( 'categories' ) }} ({{ __( 'permanently deleted, unrecoverable' ) }})
                    </template>
                    <template v-else>
                        {{ __( 'Disabled' ) }}: {{ result.success }} {{ __( 'categories' ) }} ({{ __( 'hidden from POS category list, can be re-enabled' ) }})
                    </template>
                </div>
                <div id="cleanup-result-failed" class="mt-0.5">{{ __( 'Failed' ) }}: {{ result.failed }}</div>
                <ul v-if="failedDetails.length" class="mt-1 list-disc pl-4 text-red-600">
                    <li v-for="detail of failedDetails" :key="'fail-' + detail.id">#{{ detail.id }} {{ detail.name || '' }}: {{ detail.reason }}</li>
                </ul>
            </div>

            <div v-if="confirmOpen" id="cleanup-confirm" class="mb-2 p-2 rounded border border-box-edge bg-input-button text-xs">
                <div class="font-semibold mb-1">{{ confirmTitle }}</div>
                <div id="cleanup-confirm-names" class="mb-1 max-h-16 overflow-y-auto">{{ confirmNames }}</div>
                <div v-if="action === 'delete'" id="cleanup-confirm-warning" class="text-red-600 font-semibold mb-1">{{ __( 'Deletion is irreversible and requires no products and no order, coupon, child or scale-range references.' ) }}</div>
                <div v-else id="cleanup-confirm-note" class="mb-1">{{ __( 'Disable keeps the categories and products; they are only hidden from POS category filters and can be re-enabled.' ) }}</div>
                <div class="flex justify-end gap-2">
                    <ns-button @click="confirmOpen = false" type="default">{{ __( 'Cancel' ) }}</ns-button>
                    <ns-button @click="confirmExecute()" :type="action === 'delete' ? 'error' : 'info'" :disabled="isExecuting">{{ action === 'delete' ? __( 'Confirm Delete' ) : __( 'Confirm Disable' ) }}</ns-button>
                </div>
            </div>

            <div class="flex items-center justify-between gap-2">
                <div class="text-xs opacity-70">{{ __( 'Selected' ) }}: {{ selectedIds.length }}</div>
                <div class="flex justify-end gap-2">
                    <ns-button @click="close()" type="default">{{ __( 'Close' ) }}</ns-button>
                    <ns-button id="cleanup-execute" @click="openConfirm()" :type="action === 'delete' ? 'error' : 'info'" :disabled="isLoading || isExecuting || selectedIds.length === 0">{{ executeLabel }}</ns-button>
                </div>
            </div>
        </div>
    </div>
</template>
<script>
import { __ } from '~/libraries/lang';
import popupCloser from '~/libraries/popup-closer';
import popupResolver from '~/libraries/popup-resolver';

export default {
    name: 'nsCategoryCleanupPopup',
    props: [ 'popup', 'cleanupUrl', 'canDelete', 'onRefresh' ],
    data() {
        return {
            items: [],
            summary: {},
            selectedIds: [],
            search: '',
            kindFilter: 'all',
            action: 'disable',
            isLoading: false,
            isExecuting: false,
            error: '',
            confirmOpen: false,
            result: null,
            kinds: [ 'noise-empty', 'empty', 'noise-has-products', 'duplicate', 'in-use', 'platform' ],
        };
    },
    computed: {
        filteredItems() {
            const term = String( this.search || '' ).trim().toLowerCase();

            return ( this.items || [] ).filter( item => {
                if ( this.kindFilter !== 'all' && item.analysis_kind !== this.kindFilter ) {
                    return false;
                }

                return ! term || String( item.name || '' ).toLowerCase().includes( term );
            });
        },
        selectedItems() {
            return ( this.items || [] ).filter( item => this.selectedIds.includes( item.id ) );
        },
        selectedHasProducts() {
            return this.selectedItems.some( item => Number( item.products_count ) > 0 );
        },
        deleteAllowed() {
            return Boolean( this.canDelete )
                && this.selectedItems.length > 0
                && this.selectedItems.every( item =>
                    ( item.analysis_kind === 'empty' || item.analysis_kind === 'noise-empty' )
                    && item.can_delete
                );
        },
        deleteDisabledReason() {
            if ( ! this.canDelete ) {
                return __( 'You do not have permission to delete categories.' );
            }

            return __( 'Selection contains categories with products, platform categories or referenced categories; only disabling is available.' );
        },
        failedDetails() {
            return ( this.result?.details || [] ).filter( detail => detail.status === 'failed' );
        },
        confirmNames() {
            return this.selectedItems.map( item => item.name ).join( '、' );
        },
        confirmTitle() {
            if ( this.action === 'delete' ) {
                return __( 'Confirm Delete' ) + ' (' + this.selectedIds.length + ')';
            }

            return __( 'Confirm Disable' ) + ' (' + this.selectedIds.length + ')';
        },
        executeLabel() {
            if ( this.action === 'delete' ) {
                return __( 'Delete Selected' ) + ' (' + this.selectedIds.length + ')';
            }

            return __( 'Disable Selected' ) + ' (' + this.selectedIds.length + ')';
        },
    },
    watch: {
        action( value ) {
            if ( value === 'delete' && ! this.deleteAllowed ) {
                this.action = 'disable';
            }
        },
        selectedIds() {
            if ( this.action === 'delete' && ! this.deleteAllowed ) {
                this.action = 'disable';
            }
        },
    },
    mounted() {
        if ( this.popup ) {
            this.popupCloser();
        }

        this.loadAnalysis();
    },
    methods: {
        __,
        popupCloser,
        popupResolver,
        url( suffix ) {
            return ( this.cleanupUrl || '/api/products/categories/cleanup' ) + suffix;
        },
        loadAnalysis( preserveResult = false ) {
            this.isLoading = true;
            this.error = '';

            nsHttpClient.post( this.url( '/analyze' ), {} ).subscribe( {
                next: response => {
                    this.isLoading = false;

                    if ( response?.status === 'error' ) {
                        this.error = response.message || __( 'Unable to analyze categories.' );
                        return;
                    }

                    this.items = response?.data?.items || [];
                    this.summary = response?.data?.summary || {};
                    this.selectedIds = this.items
                        .filter( item => item.can_disable && ( item.analysis_kind === 'empty' || item.analysis_kind === 'noise-empty' ) )
                        .map( item => item.id );
                    this.action = 'disable';
                    if ( ! preserveResult ) {
                        this.result = null;
                    }
                    this.confirmOpen = false;
                },
                error: () => {
                    this.isLoading = false;
                    this.error = __( 'Unable to analyze categories.' );
                },
            });
        },
        kindLabel( kind ) {
            const labels = {
                'noise-empty': __( 'Noise Empty' ),
                'noise-has-products': __( 'Noise With Products' ),
                'empty': __( 'Empty' ),
                'duplicate': __( 'Possible Duplicates' ),
                'in-use': __( 'In Use' ),
                'platform': __( 'Platform Locked' ),
            };

            return labels[ kind ] || kind;
        },
        kindClass( kind ) {
            const classes = {
                'noise-empty': 'bg-red-100 text-red-700',
                'noise-has-products': 'bg-orange-100 text-orange-700',
                'empty': 'bg-blue-100 text-blue-700',
                'duplicate': 'bg-yellow-100 text-yellow-700',
                'in-use': 'bg-green-100 text-green-700',
                'platform': 'bg-gray-200 text-gray-600',
            };

            return classes[ kind ] || '';
        },
        actionLabel( action ) {
            const labels = {
                disable: __( 'Disable' ),
                delete: __( 'Delete' ),
                none: '-',
                keep: __( 'Keep' ),
            };

            return labels[ action ] || action;
        },
        chooseAction( value ) {
            if ( value === 'delete' && ! this.deleteAllowed ) {
                return;
            }

            this.action = value;
        },
        openConfirm() {
            if ( this.selectedIds.length === 0 ) {
                return;
            }

            if ( this.action === 'delete' && ! this.deleteAllowed ) {
                this.action = 'disable';
            }

            this.error = '';
            this.confirmOpen = true;
        },
        confirmExecute() {
            this.isExecuting = true;
            this.error = '';

            nsHttpClient.post( this.url( '/execute' ), {
                ids: this.selectedIds,
                action: this.action,
            } ).subscribe( {
                next: response => {
                    this.isExecuting = false;

                    if ( response?.status === 'error' ) {
                        this.error = response.message || __( 'Cleanup failed.' );
                        return;
                    }

                    this.result = response?.data || null;
                    this.confirmOpen = false;

                    if ( typeof this.onRefresh === 'function' ) {
                        this.onRefresh();
                    }

                    this.loadAnalysis( true );
                },
                error: () => {
                    this.isExecuting = false;
                    this.error = __( 'Cleanup failed.' );
                },
            });
        },
        close() {
            if ( this.popup ) {
                this.popup.close();
            }
        },
    },
};
</script>
